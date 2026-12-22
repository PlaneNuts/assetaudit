<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Dropdown;
use Glpi\DBAL\QueryFunction;
use Session;

/**
 * Data of the audit page (SPEC.md §9.3): header counters and the paged item lists.
 *
 * Partial access (SPEC §3): a user sees the lines whose item belonged, when frozen, to an
 * entity of their AuditScope. "Remaining" and "in transit" are computed live (SPEC §5), drift
 * (deleted, purged, moved out of the audit) too.
 */
final class AuditView
{
    public const PAGE_SIZE = 50;

    public const VIEW_REMAINING = 'remaining';
    public const VIEW_TRANSIT   = 'transit';
    public const VIEW_COUNTED   = 'counted';
    public const VIEW_UNKNOWN   = 'unknown';
    public const VIEW_RESULTS   = 'results';

    public const DRIFT_PURGED  = 'purged';
    public const DRIFT_DELETED = 'deleted';
    public const DRIFT_MOVED   = 'moved';

    private Audit $audit;
    private int $audits_id;
    /** @var int[] */
    private array $audit_entities;
    /** @var int[] */
    private array $scope;

    /** @var int[]|null locations of the audit entities the user covers (and recursive ancestors) */
    private ?array $visible_locations = null;

    /**
     * Locations whose name the user may see in this audit: the ones they could count in.
     *
     * @return int[]
     */
    private function getVisibleLocations(): array
    {
        return $this->visible_locations ??= array_keys(CountManager::getLocationChoices($this->audit));
    }

    /**
     * Unknown codes the user may see: scanned in a location they can see (SPEC §4).
     *
     * @return array<string, mixed>
     */
    private function getUnknownCriteria(): array
    {
        $locations = $this->getVisibleLocations();
        $or        = [['locations_id' => $locations === [] ? [-1] : $locations]];
        // Scanned with "keep each item's current location" (SPEC §16): no location ties the code
        // to an entity, so only its scanner and users covering the whole audit see it.
        $no_location = ['locations_id' => 0];
        if (array_diff($this->audit_entities, $this->scope) !== []) {
            $no_location['users_id'] = (int) Session::getLoginUserID();
        }
        $or[] = $no_location;
        return [
            'plugin_assetaudit_audits_id' => $this->audits_id,
            'OR'                          => $or,
        ];
    }

    public function __construct(Audit $audit)
    {
        $this->audit          = $audit;
        $this->audits_id      = (int) $audit->getID();
        $this->audit_entities = AuditManager::getAuditEntities($this->audits_id);
        $this->scope          = AuditScope::getEntities();
    }

    /**
     * @return array<string, string>
     */
    public static function getViewChoices(): array
    {
        return [
            self::VIEW_REMAINING => __('Remaining', 'assetaudit'),
            self::VIEW_TRANSIT   => __('In transit', 'assetaudit'),
            self::VIEW_COUNTED   => __('Counted', 'assetaudit'),
            self::VIEW_UNKNOWN   => __('Unknown codes', 'assetaudit'),
            self::VIEW_RESULTS   => __('Results', 'assetaudit'),
        ];
    }

    /** Some of the audit's entities are outside the user's scope. */
    public function isPartial(): bool
    {
        return array_diff($this->audit_entities, $this->scope) !== [];
    }

    /**
     * Audit entities the user covers, by name.
     *
     * @return string[]
     */
    public function getVisibleEntityNames(): array
    {
        $names = [];
        foreach (array_intersect($this->audit_entities, $this->scope) as $id) {
            $names[] = Dropdown::getDropdownName('glpi_entities', (int) $id);
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /**
     * @return string[]
     */
    public function getItemtypeNames(): array
    {
        return AuditManager::describeItemtypes($this->audits_id);
    }

    /**
     * Lines the user may see (SPEC §3 Partial access).
     *
     * @return array<string, mixed>
     */
    private function getLineCriteria(): array
    {
        return [
            Install::TABLE_LINES . '.plugin_assetaudit_audits_id' => $this->audits_id,
            Install::TABLE_LINES . '.snap_entities_id'            => $this->scope === [] ? [-1] : $this->scope,
        ];
    }

    /**
     * @param array<mixed> $where
     * @param bool $join_transit
     */
    private function countLines(array $where, bool $join_transit = false): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $criteria = [
            'SELECT' => [QueryFunction::count(Install::TABLE_LINES . '.id', alias: 'cpt')],
            'FROM'   => Install::TABLE_LINES,
            'WHERE'  => $this->getLineCriteria() + $where,
        ];
        if ($join_transit && TransitInfo::isAvailable()) {
            $criteria['LEFT JOIN'] = TransitInfo::getLinesJoin();
        }
        return (int) ($DB->request($criteria)->current()['cpt'] ?? 0);
    }

    /**
     * Header counters (SPEC §9.3), within the user's part of the audit.
     *
     * @return array{expected: int, counted: int, remaining: int, in_transit: int, unexpected: int, unknown: int}
     */
    public function getCounters(): array
    {
        $lines = Install::TABLE_LINES;
        $open  = ["$lines.is_expected" => 1, "$lines.is_counted" => 0];

        return [
            'expected'   => $this->countLines(["$lines.is_expected" => 1]),
            'counted'    => $this->countLines(["$lines.is_expected" => 1, "$lines.is_counted" => 1]),
            'counted_all' => $this->countLines(["$lines.is_counted" => 1]),
            'remaining'  => $this->countLines($open + TransitInfo::getInTransitCriteria(false), true),
            'in_transit' => $this->countLines($open + TransitInfo::getInTransitCriteria(true), true),
            'unexpected' => $this->countLines(["$lines.is_expected" => 0]),
            'unknown'    => countElementsInTable(Install::TABLE_UNKNOWNCODES, $this->getUnknownCriteria()),
        ];
    }

    /**
     * One page of the remaining or in-transit list.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, start: int, limit: int}
     */
    public function getPage(string $view, int $start): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($view === self::VIEW_UNKNOWN) {
            return $this->getUnknownPage($start);
        }

        $lines = Install::TABLE_LINES;
        $where = $view === self::VIEW_COUNTED
            ? ["$lines.is_counted" => 1]
            : ["$lines.is_expected" => 1, "$lines.is_counted" => 0]
                + TransitInfo::getInTransitCriteria($view === self::VIEW_TRANSIT);

        $total = $this->countLines($where, $view !== self::VIEW_COUNTED);
        $start = $start >= $total ? 0 : max(0, $start);

        $criteria = [
            'SELECT' => ["$lines.*"],
            'FROM'   => $lines,
            'WHERE'  => $this->getLineCriteria() + $where,
            'ORDER'  => $view === self::VIEW_COUNTED
                ? ["$lines.date_counted DESC", "$lines.id DESC"]
                : ["$lines.itemtype", "$lines.snap_name", "$lines.items_id"],
            'START'  => $start,
            'LIMIT'  => self::PAGE_SIZE,
        ];
        if (TransitInfo::isAvailable() && $view !== self::VIEW_COUNTED) {
            $criteria['LEFT JOIN'] = TransitInfo::getLinesJoin();
        }

        $lines_rows = iterator_to_array($DB->request($criteria), false);
        return [
            'rows'  => $this->describeLines($lines_rows, $view === self::VIEW_TRANSIT),
            'total' => $total,
            'start' => $start,
            'limit' => self::PAGE_SIZE,
        ];
    }

    /**
     * Every remaining line (expected, not counted, not in transit), for the download.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllRemainingRows(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $lines    = Install::TABLE_LINES;
        $criteria = [
            'SELECT' => ["$lines.*"],
            'FROM'   => $lines,
            'WHERE'  => $this->getLineCriteria() + ["$lines.is_expected" => 1, "$lines.is_counted" => 0]
                + TransitInfo::getInTransitCriteria(false),
            'ORDER'  => ["$lines.itemtype", "$lines.snap_name", "$lines.items_id"],
        ];
        if (TransitInfo::isAvailable()) {
            $criteria['LEFT JOIN'] = TransitInfo::getLinesJoin();
        }
        $rows = [];
        foreach (array_chunk(iterator_to_array($DB->request($criteria), false), 1000) as $chunk) {
            array_push($rows, ...$this->describeLines($chunk, false));
        }
        return $rows;
    }

    /**
     * Rows for display: the item's current data when it still exists in the user's scope,
     * otherwise the snapshot (never data the user could not see when the audit was frozen).
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array<string, mixed>>
     */
    public function describeLines(array $lines, bool $with_transit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Current data, one query per item type.
        $by_type = [];
        foreach ($lines as $line) {
            $by_type[(string) $line['itemtype']][] = (int) $line['items_id'];
        }
        $current = [];
        $transit = [];
        foreach ($by_type as $itemtype => $ids) {
            if (!is_a($itemtype, CommonDBTM::class, true)) {
                continue;
            }
            $table   = $itemtype::getTable();
            $columns = ['id', 'entities_id'];
            foreach (['name', 'serial', 'otherserial', 'users_id', 'contact', 'locations_id', 'is_deleted'] as $column) {
                if ($DB->fieldExists($table, $column)) {
                    $columns[] = $column;
                }
            }
            foreach (
                $DB->request([
                    'SELECT' => $columns,
                    'FROM'   => $table,
                    'WHERE'  => ['id' => $ids],
                ]) as $row
            ) {
                $current[$itemtype][(int) $row['id']] = $row;
            }
            if ($with_transit) {
                $transit[$itemtype] = TransitInfo::getReferences($itemtype, $ids);
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            $itemtype = (string) $line['itemtype'];
            $id       = (int) $line['items_id'];
            $item     = $current[$itemtype][$id] ?? null;

            $drift = null;
            if ($item === null) {
                $drift = self::DRIFT_PURGED;
            } elseif ((int) ($item['is_deleted'] ?? 0) === 1) {
                $drift = self::DRIFT_DELETED;
            } elseif (!in_array((int) $item['entities_id'], $this->audit_entities, true)) {
                $drift = self::DRIFT_MOVED;
            }

            // Live data only when the item is still in the user's scope.
            $live = $item !== null && in_array((int) $item['entities_id'], $this->scope, true);
            $data = $live ? $item : [
                'name'         => $line['snap_name'],
                'serial'       => $line['snap_serial'],
                'otherserial'  => $line['snap_otherserial'],
                'users_id'     => $line['snap_users_id'],
                'contact'      => $line['snap_contact'],
                'locations_id' => $line['snap_locations_id'],
                'entities_id'  => $line['snap_entities_id'],
            ];

            $users_id = (int) ($data['users_id'] ?? 0);
            $rows[] = [
                'type'              => is_a($itemtype, CommonDBTM::class, true) ? $itemtype::getTypeName(1) : $itemtype,
                'id'                => $id,
                'name'              => (string) ($data['name'] ?? ''),
                'url'               => $live && $drift !== self::DRIFT_DELETED && $itemtype::canView()
                    ? $itemtype::getFormURLWithID($id)
                    : '',
                'serial'            => (string) ($data['serial'] ?? ''),
                'otherserial'       => (string) ($data['otherserial'] ?? ''),
                'user'              => $users_id > 0 ? self::getUserLabel($users_id) : (string) ($data['contact'] ?? ''),
                'expected_location' => self::getLocationName((int) $line['snap_locations_id']),
                'current_location'  => $live ? self::getLocationName((int) ($data['locations_id'] ?? 0)) : '',
                'entity'            => self::getEntityName((int) ($data['entities_id'] ?? 0)),
                'drift'             => $drift,
                'transit'           => $with_transit ? ($transit[$itemtype][$id] ?? (string) ($line['in_transit'] ?? '')) : '',
                // Count data (Counted view).
                'lines_id'          => (int) $line['id'],
                'can_uncount'       => $this->audit->fields['status'] === Audit::STATUS_OPEN
                    && CountManager::canUncountLine($line),
                'restored'          => $line['date_restored'] !== null,
                'is_expected'       => (int) $line['is_expected'] === 1,
                // Named only when the user could count there (another entity's location stays anonymous).
                'counted_location'  => self::getVisibleLocationName((int) $line['locations_id_counted']),
                'counter'           => (int) $line['users_id_counter'] > 0 ? self::getUserLabel((int) $line['users_id_counter']) : '',
                'date_counted'      => (string) ($line['date_counted'] ?? ''),
                'method'            => (string) ($line['method'] ?? ''),
                'moved_count'       => (int) $line['moved_count'],
                'relocated'         => $line['written_locations_id'] !== null,
                'location_kept'     => (int) ($line['location_kept'] ?? 0) === 1,
                'prev_location'     => self::getLocationName((int) $line['prev_locations_id']),
                'counted_in_transit' => (string) ($line['in_transit'] ?? ''),
                'warnings'          => self::decodeWarnings($line['warnings'] ?? null),
                // Results view and exports.
                'result'            => (string) ($line['result'] ?? ''),
                'result_detail'     => (string) ($line['result_detail'] ?? ''),
            ];
        }
        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public static function getDriftLabels(): array
    {
        return [
            self::DRIFT_PURGED  => __('No longer exists', 'assetaudit'),
            self::DRIFT_DELETED => __('In the trash bin', 'assetaudit'),
            self::DRIFT_MOVED   => __('Moved out of the audited entities', 'assetaudit'),
        ];
    }

    /**
     * @return string[]
     */
    private static function decodeWarnings(mixed $json): array
    {
        $warnings = json_decode((string) $json, true);
        return is_array($warnings) ? array_values(array_filter($warnings, 'is_string')) : [];
    }

    /**
     * Unknown codes (SPEC §3): not tied to an entity, shown to everyone who can see the audit.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, start: int, limit: int}
     */
    /**
     * Every unknown code, for the download.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllUnknownRows(): array
    {
        return $this->getUnknownPage(0, PHP_INT_MAX)['rows'];
    }

    private function getUnknownPage(int $start, int $limit = self::PAGE_SIZE): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = $this->getUnknownCriteria();
        $total = countElementsInTable(Install::TABLE_UNKNOWNCODES, $where);
        $start = $start >= $total ? 0 : max(0, $start);
        $rows  = [];
        foreach (
            $DB->request([
                'FROM'  => Install::TABLE_UNKNOWNCODES,
                'WHERE' => $where,
                'ORDER' => ['date_creation DESC', 'id DESC'],
                'START' => $start,
                'LIMIT' => $limit,
            ]) as $row
        ) {
            $rows[] = [
                'code'     => (string) $row['code'],
                'location' => self::getLocationName((int) $row['locations_id']),
                'user'     => getUserName((int) $row['users_id']),
                'date'     => (string) ($row['date_creation'] ?? ''),
            ];
        }
        return ['rows' => $rows, 'total' => $total, 'start' => $start, 'limit' => self::PAGE_SIZE];
    }

    /** @var array<string, array<int, string>> per-request name caches (exports describe thousands of rows) */
    private static array $names = [];

    private static function getLocationName(int $locations_id): string
    {
        if ($locations_id <= 0) {
            return '';
        }
        return self::$names['location'][$locations_id] ??= Dropdown::getDropdownName('glpi_locations', $locations_id);
    }

    private function getVisibleLocationName(int $locations_id): string
    {
        if ($locations_id <= 0) {
            return '';
        }
        return in_array($locations_id, $this->getVisibleLocations(), true)
            ? self::getLocationName($locations_id)
            : __('A location of another entity', 'assetaudit');
    }

    private static function getEntityName(int $entities_id): string
    {
        return self::$names['entity'][$entities_id] ??= Dropdown::getDropdownName('glpi_entities', $entities_id);
    }

    private static function getUserLabel(int $users_id): string
    {
        return self::$names['user'][$users_id] ??= getUserName($users_id);
    }

    /**
     * Header data (SPEC §9.3).
     *
     * @return array<string, mixed>
     */
    public function getHeader(): array
    {
        $fields = $this->audit->fields;
        return [
            'id'                  => $this->audits_id,
            'name'                => (string) $fields['name'],
            'comment'             => (string) ($fields['comment'] ?? ''),
            'status'              => (string) $fields['status'],
            'status_label'        => Audit::getStatusLabel((string) $fields['status']),
            'entity'              => Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']),
            'include_subentities' => (bool) $fields['include_subentities'],
            'entities'            => $this->getVisibleEntityNames(),
            'itemtypes'           => $this->getItemtypeNames(),
            'starter'             => getUserName((int) $fields['users_id']),
            'date_creation'       => (string) ($fields['date_creation'] ?? ''),
            'date_snapshot'       => (string) ($fields['date_snapshot'] ?? ''),
            'partial'             => $this->isPartial(),
            'date_cancelled'      => (string) ($fields['date_cancelled'] ?? ''),
            'date_completed'      => (string) ($fields['date_completed'] ?? ''),
            'completer'           => (int) $fields['users_id_completed'] > 0 ? getUserName((int) $fields['users_id_completed']) : '',
            'canceller'           => (int) $fields['users_id_cancelled'] > 0 ? getUserName((int) $fields['users_id_cancelled']) : '',
        ];
    }
}
