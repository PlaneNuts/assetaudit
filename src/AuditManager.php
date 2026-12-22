<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Dropdown;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Html;
use Session;
use Throwable;
use Toolbox;

/**
 * Audit lifecycle (SPEC.md §7): start with the snapshot of expected items, refresh.
 * Complete, cancel and reopen come with P3/P4.
 *
 * Every public method re-checks rights and scope itself: callers (front/ajax scripts) are not
 * trusted to have done it.
 */
final class AuditManager
{
    public const NAME_MAX_LENGTH = 255;

    /** Items per batch: transit references are looked up one batch at a time. */
    private const SNAPSHOT_CHUNK = 1000;

    /* ------------------------------------------------------------------ */
    /* Start form choices                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Entities an audit can be started on: the user's AuditScope, by complete name.
     *
     * @return array<int, string> entities_id => complete name
     */
    public static function getEntityChoices(): array
    {
        $choices = [];
        foreach (AuditScope::getEntities() as $id) {
            $choices[$id] = Dropdown::getDropdownName('glpi_entities', $id);
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);
        return $choices;
    }

    /**
     * Item types an audit can cover: configured, still allowed, and readable by the user.
     *
     * @return array<class-string<CommonDBTM>, string> class => label
     */
    public static function getItemtypeChoices(): array
    {
        $choices = [];
        foreach (Config::getInstance()->getItemtypes() as $itemtype) {
            if ($itemtype::canView()) {
                $choices[$itemtype] = $itemtype::getTypeName(Session::getPluralNumber());
            }
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);
        return $choices;
    }

    /**
     * Entities an audit started on $entities_id covers: the entity, plus its sub-entities when
     * asked, limited to the user's AuditScope (SPEC §4).
     *
     * @return int[]
     */
    public static function computeAuditEntities(int $entities_id, bool $include_subentities): array
    {
        if (!AuditScope::covers($entities_id)) {
            return [];
        }
        if (!$include_subentities) {
            return [$entities_id];
        }
        $entities = [];
        foreach (getSonsOf('glpi_entities', $entities_id) as $son) {
            if (AuditScope::covers((int) $son)) {
                $entities[] = (int) $son;
            }
        }
        if (!in_array($entities_id, $entities, true)) {
            $entities[] = $entities_id;
        }
        sort($entities);
        return $entities;
    }

    /* ------------------------------------------------------------------ */
    /* Expected items                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Criteria selecting the expected items of one type (SPEC §7 "Snapshot query"): in the
     * audit's entities, not deleted, not a template, status not excluded.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $entities
     * @return array<mixed>
     */
    private static function getExpectedCriteria(string $itemtype, array $entities): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = $itemtype::getTable();
        $where = ["$table.entities_id" => $entities];
        if ($DB->fieldExists($table, 'is_deleted')) {
            $where["$table.is_deleted"] = 0;
        }
        if ($DB->fieldExists($table, 'is_template')) {
            $where["$table.is_template"] = 0;
        }
        $excluded = Config::getInstance()->getExcludedStates();
        if ($excluded !== [] && $DB->fieldExists($table, 'states_id')) {
            $where[] = ['NOT' => ["$table.states_id" => $excluded]];
        }
        // Custom assets share one table: restrict to this definition.
        return $where + $itemtype::getSystemSQLCriteria($table);
    }

    /**
     * Number of items an audit would expect, for the start form preview. Validates like start()
     * but returns 0 for anything invalid instead of explaining why.
     *
     * @param string[] $itemtypes
     */
    public static function countExpected(int $entities_id, bool $include_subentities, array $itemtypes): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Audit::canStart()) {
            return 0;
        }
        $entities = self::computeAuditEntities($entities_id, $include_subentities);
        $allowed  = self::getItemtypeChoices();
        $total    = 0;
        foreach (array_unique($itemtypes) as $itemtype) {
            if ($entities === [] || !isset($allowed[$itemtype])) {
                continue;
            }
            $table  = $itemtype::getTable();
            $total += (int) ($DB->request([
                'SELECT' => [QueryFunction::count("$table.id", alias: 'cpt')],
                'FROM'   => $table,
                'WHERE'  => self::getExpectedCriteria($itemtype, $entities),
            ])->current()['cpt'] ?? 0);
        }
        return $total;
    }

    /* ------------------------------------------------------------------ */
    /* Start                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Start an audit (SPEC §7 "Start"). All or nothing: one transaction for the audit, its
     * entities, item types, active scopes (overlap guard) and the snapshot.
     *
     * @param array<string, mixed> $input raw POST: name, comment, entities_id,
     *                                    include_subentities, itemtypes[]
     * @return int the new audit's id
     * @throws AuditException with a message for the user
     */
    public static function start(array $input): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Audit::canStart()) {
            throw new AuditException(__('You are not allowed to start audits.', 'assetaudit'));
        }

        // Scope first: an entity outside it is reported like a missing one.
        $entities_id = (int) ($input['entities_id'] ?? -1);
        if ($entities_id < 0 || !AuditScope::covers($entities_id)) {
            throw new AuditException(__('Choose an entity you are working in.', 'assetaudit'));
        }
        $include_subentities = !empty($input['include_subentities']);
        $entities            = self::computeAuditEntities($entities_id, $include_subentities);

        $requested = is_array($input['itemtypes'] ?? null) ? $input['itemtypes'] : [];
        $requested = array_values(array_unique(array_filter($requested, 'is_string')));
        $allowed   = self::getItemtypeChoices();
        $itemtypes = array_values(array_filter($requested, static fn(string $type) => isset($allowed[$type])));
        if ($itemtypes === [] || count($itemtypes) !== count($requested)) {
            throw new AuditException(__('Choose at least one item type from the list.', 'assetaudit'));
        }

        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new AuditException(sprintf(
                __('The name may have at most %d characters.', 'assetaudit'),
                self::NAME_MAX_LENGTH
            ));
        }
        if ($name === '') {
            $name = sprintf(
                __('Audit of %1$s on %2$s', 'assetaudit'),
                Dropdown::getDropdownName('glpi_entities', $entities_id, false, true, false),
                Html::convDate(date('Y-m-d', strtotime($_SESSION['glpi_currenttime'] ?? 'now')))
            );
            $name = mb_substr($name, 0, self::NAME_MAX_LENGTH);
        }
        $comment = trim((string) ($input['comment'] ?? ''));

        // Friendly overlap message; the UNIQUE key below is what actually guarantees it.
        $conflict = self::findOverlap(0, $entities, $itemtypes);
        if ($conflict !== null) {
            throw new AuditException($conflict);
        }

        $DB->beginTransaction();
        try {
            $audit     = new Audit();
            $audits_id = (int) $audit->add([
                'name'                => $name,
                'comment'             => $comment,
                'entities_id'         => $entities_id,
                'include_subentities' => (int) $include_subentities,
                'status'              => Audit::STATUS_OPEN,
                'users_id'            => Session::getLoginUserID(),
                'date_snapshot'       => $_SESSION['glpi_currenttime'],
            ]);
            if ($audits_id <= 0) {
                throw new \RuntimeException('Audit could not be created.');
            }

            foreach ($entities as $id) {
                $DB->insert(Install::TABLE_ENTITIES, [
                    'plugin_assetaudit_audits_id' => $audits_id,
                    'entities_id'                 => $id,
                ]);
            }
            foreach ($itemtypes as $itemtype) {
                $DB->insert(Install::TABLE_ITEMTYPES, [
                    'plugin_assetaudit_audits_id' => $audits_id,
                    'itemtype'                    => $itemtype,
                ]);
            }
            self::insertActiveScopes($audits_id, $entities, $itemtypes);

            $counts = [];
            foreach ($itemtypes as $itemtype) {
                $counts[$itemtype] = self::snapshot($audits_id, $itemtype, $entities, 'snapshot');
            }

            EventLog::add($audits_id, EventLog::START, [
                'entities'  => $entities,
                'itemtypes' => $itemtypes,
                'expected'  => $counts,
            ]);

            $DB->commit();
        } catch (AuditException $e) {
            $DB->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            if (self::isDuplicateKey($e)) {
                // Another audit was started on the same entities and types at the same moment.
                throw new AuditException(
                    self::findOverlap(0, $entities, $itemtypes)
                        ?? __('Another open audit already covers some of these entities and item types.', 'assetaudit')
                );
            }
            Toolbox::logInFile('assetaudit', sprintf("[start] %s\n", $e->getMessage()));
            throw new AuditException(__('The audit could not be started. The error was logged.', 'assetaudit'));
        }

        return $audits_id;
    }

    /**
     * Message naming an open audit that already covers one of these (entity, item type) pairs,
     * or null. $except_audits_id lets reopen() ignore the audit itself.
     *
     * @param int[] $entities
     * @param string[] $itemtypes
     */
    public static function findOverlap(int $except_audits_id, array $entities, array $itemtypes): ?string
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities === [] || $itemtypes === []) {
            return null;
        }
        $row = $DB->request([
            'FROM'  => Install::TABLE_ACTIVESCOPES,
            'WHERE' => [
                'entities_id' => $entities,
                'itemtype'    => $itemtypes,
                'NOT'         => ['plugin_assetaudit_audits_id' => $except_audits_id],
            ],
            'LIMIT' => 1,
        ])->current();
        if (!$row) {
            return null;
        }

        $other    = new Audit();
        $itemtype = (string) $row['itemtype'];
        // The overlapping entity is one of the user's own, so the other audit is visible to
        // anyone allowed to read audits there; still, name it only if this user can see it.
        $label = $other->getFromDB((int) $row['plugin_assetaudit_audits_id']) && $other->canViewItem()
            ? sprintf('"%s"', $other->fields['name'])
            : sprintf('#%d', (int) $row['plugin_assetaudit_audits_id']);
        return sprintf(
            __('Audit %1$s is already open for %2$s in %3$s. Complete or cancel it first.', 'assetaudit'),
            $label,
            is_a($itemtype, CommonDBTM::class, true) ? $itemtype::getTypeName(Session::getPluralNumber()) : $itemtype,
            Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id'])
        );
    }

    /**
     * @param int[] $entities
     * @param string[] $itemtypes
     */
    private static function insertActiveScopes(int $audits_id, array $entities, array $itemtypes): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ($entities as $id) {
            foreach ($itemtypes as $itemtype) {
                $DB->insert(Install::TABLE_ACTIVESCOPES, [
                    'entities_id'                 => $id,
                    'itemtype'                    => $itemtype,
                    'plugin_assetaudit_audits_id' => $audits_id,
                ]);
            }
        }
    }

    /**
     * Copy the expected items of one type into the audit's lines, skipping items already there
     * (refresh). Runs inside the caller's transaction.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $entities
     * @return int number of lines added
     */
    private static function snapshot(int $audits_id, string $itemtype, array $entities, string $source): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table   = $itemtype::getTable();
        $columns = ['name', 'serial', 'otherserial', 'users_id', 'contact', 'locations_id', 'entities_id', 'states_id'];
        $select  = ["$table.id"];
        foreach ($columns as $column) {
            if ($DB->fieldExists($table, $column)) {
                $select[] = "$table.$column";
            }
        }

        $where = self::getExpectedCriteria($itemtype, $entities);
        if ($source !== 'snapshot') {
            // Refresh: only items not yet in the audit (expected or counted as unexpected).
            $where[] = ['NOT' => ["$table.id" => new QuerySubQuery([
                'SELECT' => 'items_id',
                'FROM'   => Install::TABLE_LINES,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id, 'itemtype' => $itemtype],
            ])]];
        }

        $fields = [
            'plugin_assetaudit_audits_id', 'itemtype', 'items_id', 'is_expected', 'source',
            'snap_name', 'snap_serial', 'snap_otherserial', 'snap_users_id', 'snap_contact',
            'snap_locations_id', 'snap_entities_id', 'snap_states_id', 'in_transit', 'date_mod',
        ];
        $stmt = $DB->prepare($DB->buildInsert(
            Install::TABLE_LINES,
            array_fill_keys($fields, new QueryParam())
        ));

        $now   = $_SESSION['glpi_currenttime'];
        $added = 0;
        $batch = [];
        $flush = static function (array $batch) use ($DB, $stmt, $audits_id, $itemtype, $source, $now): void {
            $transit = TransitInfo::getReferences($itemtype, array_column($batch, 'id'));
            foreach ($batch as $item) {
                $DB->executeStatement($stmt, [
                    $audits_id,
                    $itemtype,
                    (int) $item['id'],
                    1,
                    $source,
                    $item['name'] ?? null,
                    $item['serial'] ?? null,
                    $item['otherserial'] ?? null,
                    (int) ($item['users_id'] ?? 0),
                    $item['contact'] ?? null,
                    (int) ($item['locations_id'] ?? 0),
                    (int) ($item['entities_id'] ?? 0),
                    (int) ($item['states_id'] ?? 0),
                    $transit[(int) $item['id']] ?? null,
                    $now,
                ]);
            }
        };

        foreach (
            $DB->request([
                'SELECT' => $select,
                'FROM'   => $table,
                'WHERE'  => $where,
                'ORDER'  => "$table.id",
            ]) as $item
        ) {
            $batch[] = $item;
            $added++;
            if (count($batch) >= self::SNAPSHOT_CHUNK) {
                $flush($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $flush($batch);
        }
        $stmt->close();

        return $added;
    }

    /* ------------------------------------------------------------------ */
    /* Refresh                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Add items that match the audit's criteria since its last snapshot (SPEC §7 "Refresh").
     * Never removes lines. Unexpected lines whose item now matches become expected.
     *
     * @return array{added: int, reclassified: int}
     * @throws AuditException
     */
    public static function refresh(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$audit->canViewItem() || !(Audit::canStart() || Audit::canManage())) {
            throw new AuditException(__('You are not allowed to refresh this audit.', 'assetaudit'));
        }

        $audits_id = (int) $audit->getID();
        $entities  = self::getAuditEntities($audits_id);
        $itemtypes = self::getAuditItemtypes($audits_id);

        $DB->beginTransaction();
        try {
            if (!self::guardOpen($audits_id)) {
                throw new AuditException(__('This audit is not open.', 'assetaudit'));
            }
            $DB->update(
                Install::TABLE_AUDITS,
                ['date_snapshot' => $_SESSION['glpi_currenttime']],
                ['id' => $audits_id]
            );

            $added        = [];
            $reclassified = 0;
            foreach ($itemtypes as $itemtype) {
                if (!is_a($itemtype, CommonDBTM::class, true)) {
                    continue;
                }
                $added[$itemtype] = self::snapshot($audits_id, $itemtype, $entities, 'refresh');

                // Unexpected lines (counted before they matched) whose item now matches.
                $table = $itemtype::getTable();
                $DB->update(
                    Install::TABLE_LINES,
                    ['is_expected' => 1, 'date_mod' => $_SESSION['glpi_currenttime']],
                    [
                        'plugin_assetaudit_audits_id' => $audits_id,
                        'itemtype'                    => $itemtype,
                        'is_expected'                 => 0,
                        'items_id'                    => new QuerySubQuery([
                            'SELECT' => "$table.id",
                            'FROM'   => $table,
                            'WHERE'  => self::getExpectedCriteria($itemtype, $entities),
                        ]),
                    ]
                );
                $reclassified += $DB->affectedRows();
            }

            EventLog::add($audits_id, EventLog::REFRESH, ['added' => $added, 'reclassified' => $reclassified]);
            $DB->commit();
        } catch (AuditException $e) {
            $DB->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            Toolbox::logInFile('assetaudit', sprintf("[refresh %d] %s\n", $audits_id, $e->getMessage()));
            throw new AuditException(__('The expected list could not be refreshed. The error was logged.', 'assetaudit'));
        }

        return ['added' => array_sum($added), 'reclassified' => $reclassified];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Inside a transaction: lock the audit row and check that the audit is open (SPEC §7, step 1
     * of submit). Concurrent writers on the same audit (submits, refresh, complete, cancel) wait
     * for each other on the row lock. `revision` always changes, so affectedRows() is reliable
     * (MySQL counts only rows whose values actually changed).
     */
    public static function guardOpen(int $audits_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Install::TABLE_AUDITS,
            [
                'revision' => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
                'date_mod' => $_SESSION['glpi_currenttime'],
            ],
            ['id' => $audits_id, 'status' => Audit::STATUS_OPEN]
        );
        return $DB->affectedRows() === 1;
    }

    /**
     * @return int[]
     */
    public static function getAuditEntities(int $audits_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach (
            $DB->request([
                'SELECT' => ['entities_id'],
                'FROM'   => Install::TABLE_ENTITIES,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ]) as $row
        ) {
            $ids[] = (int) $row['entities_id'];
        }
        return $ids;
    }

    /**
     * @return string[]
     */
    public static function getAuditItemtypes(int $audits_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $types = [];
        foreach (
            $DB->request([
                'SELECT' => ['itemtype'],
                'FROM'   => Install::TABLE_ITEMTYPES,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ]) as $row
        ) {
            $types[] = (string) $row['itemtype'];
        }
        return $types;
    }

    private static function isDuplicateKey(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ((int) $current->getCode() === 1062 || str_contains($current->getMessage(), '(1062)')) {
                return true;
            }
        }
        return false;
    }
}
