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
 * Audit lifecycle (SPEC.md §7): start with the snapshot of expected items, refresh, cancel
 * (with restore), complete, reopen.
 *
 * Every public method re-checks rights and scope itself: callers (front/ajax scripts) are not
 * trusted to have done it.
 */
final class AuditManager
{
    public const NAME_MAX_LENGTH = 255;

    /** activescopes.types_id of a scope covering all types of an item type (SPEC §15). */
    public const ALL_TYPES = -1;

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
     * The type dropdown of an item type (SPEC §15): `<Itemtype>Type` and its foreign key, for core
     * and custom assets alike, or null when the item type has none.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @return array{class: class-string<CommonDBTM>, field: string}|null
     */
    public static function getTypeField(string $itemtype): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $class = $itemtype . 'Type';
        if (!is_a($itemtype, CommonDBTM::class, true) || !is_a($class, CommonDBTM::class, true)) {
            return null;
        }
        $field = $class::getForeignKeyField();
        return $DB->fieldExists($itemtype::getTable(), $field) ? ['class' => $class, 'field' => $field] : null;
    }

    /**
     * Types offered on the start form for each offered item type that has a type dropdown:
     * "(no type)" (0) first, then the types by name. Custom asset types are limited to their
     * own definition.
     *
     * @return array<class-string<CommonDBTM>, array<int, string>>
     */
    public static function getTypeChoices(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $choices = [];
        foreach (array_keys(self::getItemtypeChoices()) as $itemtype) {
            $type = self::getTypeField($itemtype);
            if ($type === null) {
                continue;
            }
            $class = $type['class'];
            $table = $class::getTable();
            $where = $class::getSystemSQLCriteria($table);
            if ($DB->fieldExists($table, 'entities_id')) {
                $where[] = getEntitiesRestrictCriteria($table, '', '', true);
            }
            $names = [];
            foreach (
                $DB->request([
                    'SELECT' => ["$table.id", "$table.name"],
                    'FROM'   => $table,
                    'WHERE'  => $where,
                ]) as $row
            ) {
                $name = trim((string) ($row['name'] ?? ''));
                $names[(int) $row['id']] = $name !== '' ? $name : sprintf('#%d', (int) $row['id']);
            }
            natcasesort($names);
            $choices[$itemtype] = [0 => __('(no type)', 'assetaudit')] + $names;
        }
        return $choices;
    }

    /**
     * Validate the posted types (`types[<itemtype>][]`) of the chosen item types against the
     * server-built choices. An item type with no type picked, or without a type dropdown, gets
     * [] (all types).
     *
     * @param mixed $posted
     * @param string[] $itemtypes validated item types
     * @return array<string, int[]> itemtype => sorted type ids, [] = all
     * @throws AuditException when a posted type is not offered
     */
    public static function parseTypes(mixed $posted, array $itemtypes): array
    {
        $posted  = is_array($posted) ? $posted : [];
        $choices = self::getTypeChoices();
        $filters = [];
        foreach ($itemtypes as $itemtype) {
            $picked = $posted[$itemtype] ?? [];
            $picked = is_array($picked) ? $picked : [$picked];
            $ids    = [];
            foreach ($picked as $value) {
                if ($value === '' || $value === null) {
                    continue; // empty option of the select
                }
                if (!is_scalar($value) || !ctype_digit((string) $value) || !isset($choices[$itemtype][(int) $value])) {
                    throw new AuditException(__('Choose types from the list.', 'assetaudit'));
                }
                $ids[] = (int) $value;
            }
            $ids = array_values(array_unique($ids));
            sort($ids);
            $filters[$itemtype] = $ids;
        }
        return $filters;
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
     * @param int[] $types picked types (SPEC §15), [] = all
     * @return array<mixed>
     */
    private static function getExpectedCriteria(string $itemtype, array $entities, array $types = []): array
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
        $type = $types !== [] ? self::getTypeField($itemtype) : null;
        if ($type !== null) {
            $where["$table.{$type['field']}"] = $types;
        }
        // Custom assets share one table: restrict to this definition.
        return $where + $itemtype::getSystemSQLCriteria($table);
    }

    /**
     * Number of items an audit would expect, for the start form preview. Validates like start()
     * but returns 0 for anything invalid instead of explaining why.
     *
     * @param string[] $itemtypes
     * @param mixed $types posted `types[<itemtype>][]`
     */
    public static function countExpected(int $entities_id, bool $include_subentities, array $itemtypes, mixed $types = []): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Audit::canStart()) {
            return 0;
        }
        $entities  = self::computeAuditEntities($entities_id, $include_subentities);
        $allowed   = self::getItemtypeChoices();
        $itemtypes = array_values(array_filter(array_unique($itemtypes), static fn($type) => isset($allowed[$type])));
        try {
            $filters = self::parseTypes($types, $itemtypes);
        } catch (AuditException) {
            return 0;
        }
        $total = 0;
        foreach ($itemtypes as $itemtype) {
            if ($entities === []) {
                continue;
            }
            $table  = $itemtype::getTable();
            $total += (int) ($DB->request([
                'SELECT' => [QueryFunction::count("$table.id", alias: 'cpt')],
                'FROM'   => $table,
                'WHERE'  => self::getExpectedCriteria($itemtype, $entities, $filters[$itemtype]),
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
     *                                    include_subentities, itemtypes[], types[<itemtype>][]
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
        $filters = self::parseTypes($input['types'] ?? [], $itemtypes);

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

        // Friendly early message; checked again under the scope lock below.
        $conflict = self::findOverlap(0, $entities, $filters);
        if ($conflict !== null) {
            throw new AuditException($conflict);
        }

        $DB->beginTransaction();
        try {
            self::lockScopes();
            $conflict = self::findOverlap(0, $entities, $filters);
            if ($conflict !== null) {
                throw new AuditException($conflict);
            }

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
                foreach ($filters[$itemtype] as $types_id) {
                    $DB->insert(Install::TABLE_TYPES, [
                        'plugin_assetaudit_audits_id' => $audits_id,
                        'itemtype'                    => $itemtype,
                        'types_id'                    => $types_id,
                    ]);
                }
            }
            self::insertActiveScopes($audits_id, $entities, $filters);

            $counts = [];
            foreach ($itemtypes as $itemtype) {
                $counts[$itemtype] = self::snapshot($audits_id, $itemtype, $entities, 'snapshot', $filters[$itemtype]);
            }

            EventLog::add($audits_id, EventLog::START, [
                'entities'  => $entities,
                'itemtypes' => $itemtypes,
                'types'     => array_filter($filters),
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
                    self::findOverlap(0, $entities, $filters)
                        ?? __('Another open audit already covers some of these entities and item types.', 'assetaudit')
                );
            }
            Toolbox::logInFile('assetaudit', sprintf("[start] %s\n", $e->getMessage()));
            throw new AuditException(__('The audit could not be started. The error was logged.', 'assetaudit'));
        }

        return $audits_id;
    }

    /**
     * Message naming an open audit that already covers part of this scope, or null.
     * $except_audits_id lets reopen() ignore the audit itself. Two scopes on the same entity and
     * item type overlap when either covers all types, or when they share a type (SPEC §15).
     * Reliable only under lockScopes(); without it, an early friendly check.
     *
     * @param int[] $entities
     * @param array<string, int[]> $filters itemtype => picked types, [] = all
     */
    public static function findOverlap(int $except_audits_id, array $entities, array $filters): ?string
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities === [] || $filters === []) {
            return null;
        }
        $per_type = [];
        foreach ($filters as $itemtype => $types) {
            $per_type[] = $types === []
                ? ['itemtype' => $itemtype]
                : ['itemtype' => $itemtype, 'types_id' => array_merge([self::ALL_TYPES], $types)];
        }
        $row = $DB->request([
            'FROM'  => Install::TABLE_ACTIVESCOPES,
            'WHERE' => [
                'entities_id' => $entities,
                'OR'          => $per_type,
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
     * First statement of a start or reopen transaction: serializes them on the config row, so
     * the overlap check that follows sees every committed scope (SPEC §15). Taken before any
     * read, so the transaction's snapshot starts after the lock.
     */
    private static function lockScopes(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Install::TABLE_CONFIGS,
            ['scope_revision' => new QueryExpression(\DBmysql::quoteName('scope_revision') . ' + 1')],
            ['id' => Config::CONFIG_ID]
        );
        if ($DB->affectedRows() !== 1) {
            throw new \RuntimeException('Configuration row missing: reinstall the plugin.');
        }
    }

    /**
     * @param int[] $entities
     * @param array<string, int[]> $filters itemtype => picked types, [] = all
     */
    private static function insertActiveScopes(int $audits_id, array $entities, array $filters): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ($entities as $id) {
            foreach ($filters as $itemtype => $types) {
                foreach ($types === [] ? [self::ALL_TYPES] : $types as $types_id) {
                    $DB->insert(Install::TABLE_ACTIVESCOPES, [
                        'entities_id'                 => $id,
                        'itemtype'                    => $itemtype,
                        'types_id'                    => $types_id,
                        'plugin_assetaudit_audits_id' => $audits_id,
                    ]);
                }
            }
        }
    }

    /**
     * Copy the expected items of one type into the audit's lines, skipping items already there
     * (refresh). Runs inside the caller's transaction.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $entities
     * @param int[] $types picked types, [] = all
     * @return int number of lines added
     */
    private static function snapshot(int $audits_id, string $itemtype, array $entities, string $source, array $types): int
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

        $where = self::getExpectedCriteria($itemtype, $entities, $types);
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
        $filters   = self::getAuditFilters($audits_id);
        if (self::hasInterruptedCancel($audits_id)) {
            throw new AuditException(__('A cancellation of this audit was interrupted. Cancel it again to finish.', 'assetaudit'));
        }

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
            foreach ($filters as $itemtype => $types) {
                if (!is_a($itemtype, CommonDBTM::class, true)) {
                    continue;
                }
                $added[$itemtype] = self::snapshot($audits_id, $itemtype, $entities, 'refresh', $types);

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
                            'WHERE'  => self::getExpectedCriteria($itemtype, $entities, $types),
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
    /* Claim (SPEC §7, PLUGIN-LESSONS "atomic claim")                      */
    /* ------------------------------------------------------------------ */

    /**
     * Take the audit for a multi-step status change: `open` (or another allowed status) becomes
     * `busy`, remembering the previous status. Only one request can win; submits, un-counts and
     * refreshes then fail their open-audit guard.
     *
     * @param string[] $from
     */
    public static function claim(int $audits_id, array $from): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ($from as $status) {
            $DB->update(
                Install::TABLE_AUDITS,
                [
                    'status'       => Audit::STATUS_BUSY,
                    'claim_status' => $status,
                    'date_claim'   => $_SESSION['glpi_currenttime'],
                    'revision'     => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
                ],
                ['id' => $audits_id, 'status' => $status]
            );
            if ($DB->affectedRows() === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Give a claimed audit back its previous status (after an error, or from the cron task).
     */
    public static function releaseClaim(int $audits_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['claim_status'],
            'FROM'   => Install::TABLE_AUDITS,
            'WHERE'  => ['id' => $audits_id, 'status' => Audit::STATUS_BUSY],
        ])->current();
        $previous = (string) ($row['claim_status'] ?? '');
        if (!$row || !in_array($previous, [Audit::STATUS_OPEN, Audit::STATUS_COMPLETED], true)) {
            return false;
        }
        $DB->update(
            Install::TABLE_AUDITS,
            [
                'status'       => $previous,
                'claim_status' => null,
                'date_claim'   => null,
                'revision'     => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
            ],
            ['id' => $audits_id, 'status' => Audit::STATUS_BUSY]
        );
        return $DB->affectedRows() === 1;
    }

    /**
     * Keep a running claim fresh, so the stale-claim cron (AuditClaimRelease) never releases an
     * audit that is still being cancelled or completed.
     */
    private static function touchClaim(int $audits_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Install::TABLE_AUDITS,
            ['date_claim' => date('Y-m-d H:i:s')],
            ['id' => $audits_id, 'status' => Audit::STATUS_BUSY]
        );
    }

    /* ------------------------------------------------------------------ */
    /* Cancel                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * May the current user complete or cancel this audit? The starter (still holding Start) or
     * Manage (SPEC §3 "Close"), and they must cover every entity of the audit: closing acts on
     * the whole audit, not only on the part they see.
     */
    public static function canClose(Audit $audit): bool
    {
        if (!$audit->canViewItem()) {
            return false;
        }
        $is_starter = (int) $audit->fields['users_id'] === (int) Session::getLoginUserID();
        if (!(Audit::canManage() || ($is_starter && Audit::canStart()))) {
            return false;
        }
        return array_diff(self::getAuditEntities((int) $audit->getID()), AuditScope::getEntities()) === [];
    }

    /**
     * A cancel restored some lines but did not finish (the request died; the claim was released
     * by the cron task). The audit must be cancelled again before anything else happens to it.
     */
    public static function hasInterruptedCancel(int $audits_id): bool
    {
        return countElementsInTable(Install::TABLE_LINES, [
            'plugin_assetaudit_audits_id' => $audits_id,
            'NOT'                         => ['date_restored' => null],
        ]) > 0;
    }

    /**
     * Cancel an open audit (SPEC §7 "Cancel"): restore every counted line (§7.1), drop carts and
     * the overlap guard, then mark it cancelled. Lines are kept as the record of what was counted,
     * with date_restored set. A line that can't be restored never blocks the cancel: it is logged
     * (event restore_skipped) and reported.
     *
     * @return array{restored: int, skipped: int, failed: int}
     * @throws AuditException
     */
    public static function cancel(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::canClose($audit)) {
            throw new AuditException(__('You are not allowed to cancel this audit.', 'assetaudit'));
        }
        $audits_id = (int) $audit->getID();

        // A cancel must run to its end once the claim is taken.
        ignore_user_abort(true);
        @set_time_limit(0);

        if (!self::claim($audits_id, [Audit::STATUS_OPEN])) {
            throw new AuditException(__('This audit is not open.', 'assetaudit'));
        }

        $result = ['restored' => 0, 'skipped' => 0, 'failed' => 0];
        $done   = false;
        $in_tx  = false; // DBmysql::rollBack() throws outside a transaction
        try {
            // Counted lines not restored yet (an interrupted cancel resumes where it stopped).
            $last_id = 0;
            do {
                $lines = iterator_to_array($DB->request([
                    'FROM'  => Install::TABLE_LINES,
                    'WHERE' => [
                        'plugin_assetaudit_audits_id' => $audits_id,
                        'is_counted'                  => 1,
                        'date_restored'               => null,
                        'id'                          => ['>', $last_id],
                    ],
                    'ORDER' => 'id',
                    'LIMIT' => 200,
                ]), false);

                self::touchClaim($audits_id);
                foreach ($lines as $line) {
                    $last_id = (int) $line['id'];
                    $DB->beginTransaction();
                    try {
                        $warnings = CountManager::restoreLine($line);
                        $previous = json_decode((string) ($line['warnings'] ?? '[]'), true);
                        $DB->update(
                            Install::TABLE_LINES,
                            [
                                'date_restored' => $_SESSION['glpi_currenttime'],
                                'date_mod'      => $_SESSION['glpi_currenttime'],
                                // Shown on the Counted list of the cancelled audit.
                                'warnings'      => json_encode(array_values(array_unique(array_merge(
                                    is_array($previous) ? $previous : [],
                                    $warnings
                                )))),
                            ],
                            ['id' => $last_id]
                        );
                        if ($warnings !== []) {
                            EventLog::add($audits_id, EventLog::RESTORE_SKIPPED, ['warnings' => $warnings], (string) $line['itemtype'], (int) $line['items_id']);
                            $result['skipped']++;
                        } else {
                            $result['restored']++;
                        }
                        $DB->commit();
                    } catch (Throwable $e) {
                        $DB->rollBack();
                        $result['failed']++;
                        Toolbox::logInFile('assetaudit', sprintf("[cancel audit %d line %d] %s\n", $audits_id, $last_id, $e->getMessage()));
                        // Mark it anyway, outside the failed transaction, so the cancel can finish.
                        $DB->update(Install::TABLE_LINES, ['date_restored' => $_SESSION['glpi_currenttime']], ['id' => $last_id]);
                        EventLog::add($audits_id, EventLog::RESTORE_SKIPPED, ['error' => $e->getMessage()], (string) $line['itemtype'], (int) $line['items_id']);
                    }
                }
            } while (count($lines) === 200);

            // The record of the cancelled audit: each line's result at this moment.
            Results::freeze($audits_id);

            $DB->beginTransaction();
            $in_tx = true;
            $carts = new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => Install::TABLE_CARTS,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ]);
            $DB->delete(Install::TABLE_CARTITEMS, ['plugin_assetaudit_carts_id' => $carts]);
            $DB->delete(Install::TABLE_CARTS, ['plugin_assetaudit_audits_id' => $audits_id]);
            $DB->delete(Install::TABLE_ACTIVESCOPES, ['plugin_assetaudit_audits_id' => $audits_id]);
            $DB->update(
                Install::TABLE_AUDITS,
                [
                    'status'             => Audit::STATUS_CANCELLED,
                    'claim_status'       => null,
                    'date_claim'         => null,
                    'date_cancelled'     => $_SESSION['glpi_currenttime'],
                    'users_id_cancelled' => (int) Session::getLoginUserID(),
                    'date_mod'           => $_SESSION['glpi_currenttime'],
                    'revision'           => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
                ],
                ['id' => $audits_id, 'status' => Audit::STATUS_BUSY]
            );
            if ($DB->affectedRows() !== 1) {
                // The claim was lost meanwhile (released as stale): nothing here may be committed.
                throw new \RuntimeException('The audit is no longer claimed by this cancel.');
            }
            EventLog::add($audits_id, EventLog::CANCEL, $result);
            $DB->commit();
            $in_tx = false;
            $done  = true;
        } catch (Throwable $e) {
            if ($in_tx) {
                $DB->rollBack();
            }
            Toolbox::logInFile('assetaudit', sprintf("[cancel audit %d] %s\n", $audits_id, $e->getMessage()));
            throw new AuditException(__('The audit could not be cancelled. The error was logged; restored lines stay restored, cancel again to finish.', 'assetaudit'));
        } finally {
            if (!$done) {
                self::releaseClaim($audits_id);
            }
        }

        return $result;
    }

    /* ------------------------------------------------------------------ */
    /* Complete, reopen                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Carts with items not submitted yet.
     *
     * @return array<int, array{user: string, items: int}>
     */
    public static function getPendingCarts(int $audits_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $pending = [];
        foreach (
            $DB->request([
                'SELECT'     => [
                    Install::TABLE_CARTS . '.users_id',
                    QueryFunction::count(Install::TABLE_CARTITEMS . '.id', alias: 'items'),
                ],
                'FROM'       => Install::TABLE_CARTS,
                'INNER JOIN' => [
                    Install::TABLE_CARTITEMS => [
                        'ON' => [
                            Install::TABLE_CARTITEMS => 'plugin_assetaudit_carts_id',
                            Install::TABLE_CARTS     => 'id',
                        ],
                    ],
                ],
                'WHERE'      => [Install::TABLE_CARTS . '.plugin_assetaudit_audits_id' => $audits_id],
                'GROUPBY'    => [Install::TABLE_CARTS . '.users_id'],
            ]) as $row
        ) {
            $pending[] = ['user' => getUserName((int) $row['users_id']), 'items' => (int) $row['items']];
        }
        return $pending;
    }

    /**
     * Manage: throw away every pending cart of an open audit (SPEC §7 "Complete").
     *
     * @return int number of cart rows discarded
     * @throws AuditException
     */
    public static function discardCarts(Audit $audit): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Audit::canManage() || !self::canClose($audit)) {
            throw new AuditException(__('You are not allowed to discard carts of this audit.', 'assetaudit'));
        }
        $audits_id = (int) $audit->getID();

        $DB->beginTransaction();
        try {
            if (!self::guardOpen($audits_id)) {
                throw new AuditException(__('This audit is not open.', 'assetaudit'));
            }
            $carts = new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => Install::TABLE_CARTS,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ]);
            $pending = self::getPendingCarts($audits_id);
            $DB->delete(Install::TABLE_CARTITEMS, ['plugin_assetaudit_carts_id' => $carts]);
            $discarded = $DB->affectedRows();
            EventLog::add($audits_id, EventLog::DISCARD_CARTS, ['carts' => $pending, 'items' => $discarded]);
            $DB->commit();
        } catch (AuditException $e) {
            $DB->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            Toolbox::logInFile('assetaudit', sprintf("[discard carts audit %d] %s\n", $audits_id, $e->getMessage()));
            throw new AuditException(__('The carts could not be discarded. The error was logged.', 'assetaudit'));
        }
        return $discarded;
    }

    /**
     * Complete an open audit (SPEC §7 "Complete"): refused while carts are pending; freezes each
     * line's result, drops the overlap guard. The audit becomes read-only.
     *
     * @throws AuditException
     */
    public static function complete(Audit $audit): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::canClose($audit)) {
            throw new AuditException(__('You are not allowed to complete this audit.', 'assetaudit'));
        }
        $audits_id = (int) $audit->getID();
        if (self::hasInterruptedCancel($audits_id)) {
            throw new AuditException(__('A cancellation of this audit was interrupted. Cancel it again to finish.', 'assetaudit'));
        }

        ignore_user_abort(true);
        @set_time_limit(0);

        if (!self::claim($audits_id, [Audit::STATUS_OPEN])) {
            throw new AuditException(__('This audit is not open.', 'assetaudit'));
        }

        $done  = false;
        $in_tx = false;
        try {
            // Checked under the claim: no scan can be submitted any more, so the answer holds.
            $pending = self::getPendingCarts($audits_id);
            if ($pending !== []) {
                $names = array_map(
                    static fn(array $cart) => sprintf('%s (%d)', $cart['user'], $cart['items']),
                    $pending
                );
                throw new AuditException(sprintf(
                    __('Some carts are not submitted yet: %s. Ask these users to submit them, or discard them (Manage right).', 'assetaudit'),
                    implode(', ', $names)
                ));
            }

            Results::freeze($audits_id);
            self::touchClaim($audits_id);

            $DB->beginTransaction();
            $in_tx = true;
            // Empty carts only (checked above), but rows could exist from a race: remove them all.
            $DB->delete(Install::TABLE_CARTITEMS, ['plugin_assetaudit_carts_id' => new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => Install::TABLE_CARTS,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ])]);
            $DB->delete(Install::TABLE_CARTS, ['plugin_assetaudit_audits_id' => $audits_id]);
            $DB->delete(Install::TABLE_ACTIVESCOPES, ['plugin_assetaudit_audits_id' => $audits_id]);
            $DB->update(
                Install::TABLE_AUDITS,
                [
                    'status'             => Audit::STATUS_COMPLETED,
                    'claim_status'       => null,
                    'date_claim'         => null,
                    'date_completed'     => $_SESSION['glpi_currenttime'],
                    'users_id_completed' => (int) Session::getLoginUserID(),
                    'date_mod'           => $_SESSION['glpi_currenttime'],
                    'revision'           => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
                ],
                ['id' => $audits_id, 'status' => Audit::STATUS_BUSY]
            );
            if ($DB->affectedRows() !== 1) {
                // The claim was lost meanwhile (released as stale): nothing here may be committed.
                throw new \RuntimeException('The audit is no longer claimed by this completion.');
            }
            EventLog::add($audits_id, EventLog::COMPLETE);
            $DB->commit();
            $in_tx = false;
            $done  = true;
        } catch (AuditException $e) {
            if ($in_tx) {
                $DB->rollBack();
            }
            throw $e;
        } catch (Throwable $e) {
            if ($in_tx) {
                $DB->rollBack();
            }
            Toolbox::logInFile('assetaudit', sprintf("[complete audit %d] %s\n", $audits_id, $e->getMessage()));
            throw new AuditException(__('The audit could not be completed. The error was logged.', 'assetaudit'));
        } finally {
            if (!$done) {
                Results::clear($audits_id);
                self::releaseClaim($audits_id);
            }
        }
    }

    /**
     * Manage: reopen a completed audit (SPEC §7 "Reopen"), e.g. to count a missed room. The
     * overlap guard is taken again, so it fails if another open audit now covers the same scope.
     *
     * @throws AuditException
     */
    public static function reopen(Audit $audit): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!Audit::canManage() || !self::canClose($audit)) {
            throw new AuditException(__('You are not allowed to reopen this audit.', 'assetaudit'));
        }
        $audits_id = (int) $audit->getID();
        $entities  = self::getAuditEntities($audits_id);
        $filters   = self::getAuditFilters($audits_id);

        $conflict = self::findOverlap($audits_id, $entities, $filters);
        if ($conflict !== null) {
            throw new AuditException($conflict);
        }

        $DB->beginTransaction();
        try {
            self::lockScopes();
            $conflict = self::findOverlap($audits_id, $entities, $filters);
            if ($conflict !== null) {
                throw new AuditException($conflict);
            }
            $DB->update(
                Install::TABLE_AUDITS,
                [
                    'status'             => Audit::STATUS_OPEN,
                    'date_completed'     => null,
                    'users_id_completed' => 0,
                    'date_mod'           => $_SESSION['glpi_currenttime'],
                    'revision'           => new QueryExpression(\DBmysql::quoteName('revision') . ' + 1'),
                ],
                ['id' => $audits_id, 'status' => Audit::STATUS_COMPLETED]
            );
            if ($DB->affectedRows() !== 1) {
                throw new AuditException(__('Only completed audits can be reopened.', 'assetaudit'));
            }
            self::insertActiveScopes($audits_id, $entities, $filters);
            Results::clear($audits_id);
            EventLog::add($audits_id, EventLog::REOPEN);
            $DB->commit();
        } catch (AuditException $e) {
            $DB->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            if (self::isDuplicateKey($e)) {
                throw new AuditException(
                    self::findOverlap($audits_id, $entities, $filters)
                        ?? __('Another open audit already covers some of these entities and item types.', 'assetaudit')
                );
            }
            Toolbox::logInFile('assetaudit', sprintf("[reopen audit %d] %s\n", $audits_id, $e->getMessage()));
            throw new AuditException(__('The audit could not be reopened. The error was logged.', 'assetaudit'));
        }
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

    /**
     * The audit's item types with their picked types (SPEC §15).
     *
     * @return array<string, int[]> itemtype => sorted type ids, [] = all types
     */
    public static function getAuditFilters(int $audits_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $filters = array_fill_keys(self::getAuditItemtypes($audits_id), []);
        foreach (
            $DB->request([
                'SELECT' => ['itemtype', 'types_id'],
                'FROM'   => Install::TABLE_TYPES,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
                'ORDER'  => ['types_id'],
            ]) as $row
        ) {
            if (isset($filters[$row['itemtype']])) {
                $filters[$row['itemtype']][] = (int) $row['types_id'];
            }
        }
        return $filters;
    }

    /**
     * Labels of the audit's item types, with their picked types: "Peripherals: VR Headsets,
     * (no type)" (SPEC §15). A type purged since the start shows as "#id".
     *
     * @return string[] sorted
     */
    public static function describeItemtypes(int $audits_id, bool $plural = true): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $labels = [];
        foreach (self::getAuditFilters($audits_id) as $itemtype => $types) {
            if (!is_a($itemtype, CommonDBTM::class, true)) {
                $labels[] = $itemtype;
                continue;
            }
            $label = $itemtype::getTypeName($plural ? Session::getPluralNumber() : 1);
            $type  = $types !== [] ? self::getTypeField($itemtype) : null;
            if ($type !== null) {
                $table = $type['class']::getTable();
                $names = [];
                if (in_array(0, $types, true)) {
                    $names[0] = __('(no type)', 'assetaudit');
                }
                $ids = array_values(array_diff($types, [0]));
                if ($ids !== []) {
                    foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => ['id' => $ids]]) as $row) {
                        $names[(int) $row['id']] = (string) $row['name'];
                    }
                }
                $parts = [];
                foreach ($types as $id) {
                    $parts[] = $names[$id] ?? sprintf('#%d', $id);
                }
                natcasesort($parts);
                $label = sprintf(__('%1$s: %2$s', 'assetaudit'), $label, implode(', ', $parts));
            }
            $labels[] = $label;
        }
        sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
        return $labels;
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
