<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;

/**
 * Audit results and variances (SPEC.md §9.4).
 *
 * Every line gets one result:
 * - counted       expected and counted;
 * - unexpected    counted but not on the expected list;
 * - missing       expected, not counted;
 * - missing_gone  expected, not counted, and since then purged, put in the trash bin or moved out
 *                 of the audited entities (detail: the reason);
 * - in_transit    expected, not counted, in transit with transitmanager (detail: the shipment).
 * "Relocated" is a filter across counted and unexpected lines: the audit changed their location.
 *
 * Results are computed live while an audit is open (preview), and frozen into the lines when it
 * is completed or cancelled, so a closed audit's results never change afterwards.
 */
final class Results
{
    public const COUNTED      = 'counted';
    public const UNEXPECTED   = 'unexpected';
    public const MISSING      = 'missing';
    public const MISSING_GONE = 'missing_gone';
    public const IN_TRANSIT   = 'in_transit';
    /** Filter, not a result. */
    public const RELOCATED    = 'relocated';

    private const BATCH = 1000;

    private Audit $audit;
    private int $audits_id;
    /** @var int[] */
    private array $scope;

    public function __construct(Audit $audit)
    {
        $this->audit     = $audit;
        $this->audits_id = (int) $audit->getID();
        $this->scope     = AuditScope::getEntities();
    }

    /**
     * @return array<string, string> group => label, in display order
     */
    public static function getGroupLabels(): array
    {
        return [
            self::MISSING      => __('Missing', 'assetaudit'),
            self::MISSING_GONE => __('Missing, no longer in the audit', 'assetaudit'),
            self::IN_TRANSIT   => __('In transit', 'assetaudit'),
            self::UNEXPECTED   => __('Unexpected', 'assetaudit'),
            self::RELOCATED    => __('Relocated', 'assetaudit'),
            self::COUNTED      => __('Counted as expected', 'assetaudit'),
        ];
    }

    public function isFrozen(): bool
    {
        return in_array($this->audit->fields['status'], [Audit::STATUS_COMPLETED, Audit::STATUS_CANCELLED], true);
    }

    /* ------------------------------------------------------------------ */
    /* Classification                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Live result of each line.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param int[] $audit_entities
     * @return array<int, array{0: string, 1: ?string}> lines id => [result, detail]
     */
    private static function classify(array $lines, array $audit_entities): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Current state of the uncounted expected items, one query per item type.
        $open = [];
        foreach ($lines as $line) {
            if ((int) $line['is_counted'] === 0 && (int) $line['is_expected'] === 1) {
                $open[(string) $line['itemtype']][] = (int) $line['items_id'];
            }
        }
        $state   = [];
        $transit = [];
        foreach ($open as $itemtype => $ids) {
            if (!is_a($itemtype, CommonDBTM::class, true)) {
                continue;
            }
            $table   = $itemtype::getTable();
            $columns = ['id', 'entities_id'];
            if ($DB->fieldExists($table, 'is_deleted')) {
                $columns[] = 'is_deleted';
            }
            foreach ($DB->request(['SELECT' => $columns, 'FROM' => $table, 'WHERE' => ['id' => $ids]]) as $row) {
                $state[$itemtype][(int) $row['id']] = $row;
            }
            $transit[$itemtype] = TransitInfo::getReferences($itemtype, $ids);
        }

        $results = [];
        foreach ($lines as $line) {
            $id = (int) $line['id'];
            if ((int) $line['is_counted'] === 1) {
                $results[$id] = [(int) $line['is_expected'] === 1 ? self::COUNTED : self::UNEXPECTED, null];
                continue;
            }
            if ((int) $line['is_expected'] === 0) {
                continue; // an uncounted unexpected line does not exist (un-count deletes it)
            }
            $itemtype = (string) $line['itemtype'];
            $items_id = (int) $line['items_id'];
            $item     = $state[$itemtype][$items_id] ?? null;
            if ($item === null) {
                $results[$id] = [self::MISSING_GONE, AuditView::DRIFT_PURGED];
            } elseif ((int) ($item['is_deleted'] ?? 0) === 1) {
                $results[$id] = [self::MISSING_GONE, AuditView::DRIFT_DELETED];
            } elseif (!in_array((int) $item['entities_id'], $audit_entities, true)) {
                $results[$id] = [self::MISSING_GONE, AuditView::DRIFT_MOVED];
            } elseif (isset($transit[$itemtype][$items_id])) {
                $results[$id] = [self::IN_TRANSIT, $transit[$itemtype][$items_id]];
            } else {
                $results[$id] = [self::MISSING, null];
            }
        }
        return $results;
    }

    /**
     * Store every line's result (when the audit is completed or cancelled).
     */
    public static function freeze(int $audits_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entities = AuditManager::getAuditEntities($audits_id);
        $last_id  = 0;
        do {
            $lines = iterator_to_array($DB->request([
                'FROM'  => Install::TABLE_LINES,
                'WHERE' => ['plugin_assetaudit_audits_id' => $audits_id, 'id' => ['>', $last_id]],
                'ORDER' => 'id',
                'LIMIT' => self::BATCH,
            ]), false);
            // One UPDATE per distinct (result, detail) in the batch, not one per line.
            $groups = [];
            foreach (self::classify($lines, $entities) as $lines_id => [$result, $detail]) {
                $detail = $detail === null ? null : mb_substr($detail, 0, 255);
                $key    = $result . "\x00" . ($detail ?? "\x01");
                $groups[$key]['values'] = ['result' => $result, 'result_detail' => $detail];
                $groups[$key]['ids'][]  = $lines_id;
            }
            foreach ($groups as $group) {
                $DB->update(Install::TABLE_LINES, $group['values'], ['id' => $group['ids']]);
            }
            if ($lines !== []) {
                $last_id = (int) end($lines)['id'];
            }
        } while (count($lines) === self::BATCH);
    }

    /**
     * Forget the frozen results (reopen).
     */
    public static function clear(int $audits_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Install::TABLE_LINES,
            ['result' => null, 'result_detail' => null],
            ['plugin_assetaudit_audits_id' => $audits_id]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Reading, within the user's part of the audit                        */
    /* ------------------------------------------------------------------ */

    /**
     * Visible lines (SPEC §4 "Visible lines").
     *
     * @return array<string, mixed>
     */
    private function getVisibleCriteria(): array
    {
        return [
            'plugin_assetaudit_audits_id' => $this->audits_id,
            'snap_entities_id'            => $this->scope === [] ? [-1] : $this->scope,
        ];
    }

    /**
     * Visible lines with their result: stored for a closed audit, computed for an open one.
     * Each row gets `result` and `result_detail`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllLines(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // The results page asks for the summary and a group: classify once per request.
        if ($this->lines !== null) {
            return $this->lines;
        }

        $lines = iterator_to_array($DB->request([
            'FROM'  => Install::TABLE_LINES,
            'WHERE' => $this->getVisibleCriteria(),
            'ORDER' => ['itemtype', 'snap_name', 'items_id'],
        ]), false);

        if (!$this->isFrozen()) {
            $results = [];
            foreach (array_chunk($lines, self::BATCH) as $chunk) {
                $results += self::classify($chunk, AuditManager::getAuditEntities($this->audits_id));
            }
            foreach ($lines as $index => $line) {
                [$result, $detail] = $results[(int) $line['id']] ?? [null, null];
                $lines[$index]['result']        = $result;
                $lines[$index]['result_detail'] = $detail;
            }
        }
        return $this->lines = array_values(array_filter($lines, static fn(array $line) => $line['result'] !== null));
    }

    /** @var array<int, array<string, mixed>>|null */
    private ?array $lines = null;

    /**
     * @return array<string, int> group => number of visible lines
     */
    public function getSummary(): array
    {
        $summary = array_fill_keys(array_keys(self::getGroupLabels()), 0);
        foreach ($this->getAllLines() as $line) {
            $summary[(string) $line['result']]++;
            if (self::isRelocated($line)) {
                $summary[self::RELOCATED]++;
            }
        }
        return $summary;
    }

    /**
     * Visible lines of one group (all groups when null), optionally paged.
     *
     * @return array{lines: array<int, array<string, mixed>>, total: int}
     */
    public function getGroupLines(?string $group, int $start = 0, ?int $limit = null): array
    {
        $lines = $this->getAllLines();
        if ($group !== null) {
            $lines = array_values(array_filter(
                $lines,
                static fn(array $line) => $group === self::RELOCATED ? self::isRelocated($line) : $line['result'] === $group
            ));
        }
        $total = count($lines);
        if ($limit !== null) {
            $lines = array_slice($lines, max(0, $start), $limit);
        }
        return ['lines' => $lines, 'total' => $total];
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function isRelocated(array $line): bool
    {
        return (int) $line['is_counted'] === 1 && $line['written_locations_id'] !== null;
    }
}
