<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Infocom;

/**
 * Finding items to count (SPEC.md §8): by a scanned code (exact identifier) or by a manual
 * search (name or GLPI ID).
 *
 * Ported from transitmanager's ItemLookup:
 * - the entity restriction (AuditScope) is part of every query, so items outside the user's
 *   entities are never loaded, listed or named: they are simply "not found";
 * - every configured item type the user can see is searched, not only the audit's own types:
 *   an item of another type is an "unexpected" find (SPEC §3);
 * - deleted items and templates are excluded.
 */
final class ItemLookup
{
    public const MAX_CODE_LENGTH   = 255;
    public const MIN_SEARCH_LENGTH = 2;
    public const MAX_SEARCH_RESULTS = 20;

    /**
     * Item types a code or search may match.
     *
     * @return class-string<CommonDBTM>[]
     */
    public static function getSearchableItemtypes(): array
    {
        return array_values(array_filter(
            Config::getInstance()->getItemtypes(),
            static fn(string $itemtype) => $itemtype::canView()
        ));
    }

    /**
     * Items whose identifier equals the code.
     *
     * @return array<int, CommonDBTM> matching items, in the user's scope, deduplicated
     */
    public static function find(string $code): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $code     = trim($code);
        $entities = AuditScope::getEntities();
        if ($code === '' || mb_strlen($code) > self::MAX_CODE_LENGTH || $entities === []) {
            return [];
        }

        $config   = Config::getInstance();
        $builtins = $config->getLookupFields();
        $fields   = $config->getFieldsLookup();
        $found    = [];   // "itemtype:id" => [itemtype, id]

        foreach (self::getSearchableItemtypes() as $itemtype) {
            $table = $itemtype::getTable();

            // Columns of the asset itself.
            $or = [];
            foreach ([Config::LOOKUP_SERIAL, Config::LOOKUP_OTHERSERIAL] as $column) {
                if (in_array($column, $builtins, true) && $DB->fieldExists($table, $column)) {
                    $or[] = ["$table.$column" => $code];
                }
            }
            if ($or !== []) {
                foreach (
                    $DB->request([
                        'SELECT' => ["$table.id"],
                        'FROM'   => $table,
                        'WHERE'  => [['OR' => $or]] + self::assetCriteria($itemtype, $table, $entities),
                    ]) as $row
                ) {
                    $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                }
            }

            // Immobilization number, on the financial information.
            if (in_array(Config::LOOKUP_IMMO_NUMBER, $builtins, true)) {
                $infocoms = Infocom::getTable();
                foreach (
                    $DB->request([
                        'SELECT'     => ["$table.id"],
                        'FROM'       => $table,
                        'INNER JOIN' => [
                            $infocoms => ['ON' => [$infocoms => 'items_id', $table => 'id', [
                                'AND' => ["$infocoms.itemtype" => $itemtype],
                            ]]],
                        ],
                        'WHERE'      => ["$infocoms.immo_number" => $code] + self::assetCriteria($itemtype, $table, $entities),
                    ]) as $row
                ) {
                    $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                }
            }

            // Fields plugin container, where this item type has it.
            if ($fields !== null) {
                $fields_table = self::getFieldsTable($itemtype, $fields['container']);
                if ($DB->tableExists($fields_table) && $DB->fieldExists($fields_table, $fields['field'])) {
                    foreach (
                        $DB->request([
                            'SELECT'     => ["$table.id"],
                            'FROM'       => $table,
                            'INNER JOIN' => [
                                $fields_table => ['ON' => [$fields_table => 'items_id', $table => 'id']],
                            ],
                            'WHERE'      => ["$fields_table.{$fields['field']}" => $code]
                                + self::assetCriteria($itemtype, $table, $entities),
                        ]) as $row
                    ) {
                        $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                    }
                }
            }
        }

        return self::load($found);
    }

    /**
     * Manual add (SPEC §8): items whose name contains the term, or whose GLPI ID is the term.
     *
     * @return array<int, CommonDBTM>
     */
    public static function search(string $term): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $term     = trim($term);
        $entities = AuditScope::getEntities();
        if (mb_strlen($term) < self::MIN_SEARCH_LENGTH && !ctype_digit($term)) {
            return [];
        }
        if ($term === '' || mb_strlen($term) > self::MAX_CODE_LENGTH || $entities === []) {
            return [];
        }

        // LIKE wildcards in the term are literal characters.
        $like  = '%' . addcslashes($term, '\\%_') . '%';
        $found = [];
        foreach (self::getSearchableItemtypes() as $itemtype) {
            $table = $itemtype::getTable();
            $or    = [];
            if ($DB->fieldExists($table, 'name')) {
                $or[] = ["$table.name" => ['LIKE', $like]];
            }
            if (ctype_digit($term)) {
                $or[] = ["$table.id" => (int) $term];
            }
            if ($or === []) {
                continue;
            }
            foreach (
                $DB->request([
                    'SELECT' => ["$table.id"],
                    'FROM'   => $table,
                    'WHERE'  => [['OR' => $or]] + self::assetCriteria($itemtype, $table, $entities),
                    'ORDER'  => $DB->fieldExists($table, 'name') ? "$table.name" : "$table.id",
                    'LIMIT'  => self::MAX_SEARCH_RESULTS,
                ]) as $row
            ) {
                $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                if (count($found) >= self::MAX_SEARCH_RESULTS) {
                    break 2;
                }
            }
        }

        return self::load($found);
    }

    /**
     * One item chosen by the user (after several matches or a manual search), checked again
     * exactly like a lookup: searchable type, in scope, not deleted, not a template.
     */
    public static function get(string $itemtype, int $items_id): ?CommonDBTM
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($items_id <= 0 || !in_array($itemtype, self::getSearchableItemtypes(), true)) {
            return null;
        }
        $entities = AuditScope::getEntities();
        if ($entities === []) {
            return null;
        }
        $table = $itemtype::getTable();
        $row   = $DB->request([
            'SELECT' => ["$table.id"],
            'FROM'   => $table,
            'WHERE'  => ["$table.id" => $items_id] + self::assetCriteria($itemtype, $table, $entities),
        ])->current();
        if (!$row) {
            return null;
        }
        $item = getItemForItemtype($itemtype);
        return $item && $item->getFromDB($items_id) ? $item : null;
    }

    /**
     * Several items of one type at once, checked like get(): searchable type, in scope, not
     * deleted, not a template. Items failing a check are simply absent from the result.
     *
     * @param int[] $ids
     * @return array<int, array<string, mixed>> items_id => row (id, entities_id and the identity
     *                                           columns the type has)
     */
    public static function getRows(string $itemtype, array $ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids      = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        $entities = AuditScope::getEntities();
        if ($ids === [] || $entities === [] || !in_array($itemtype, self::getSearchableItemtypes(), true)) {
            return [];
        }
        $table   = $itemtype::getTable();
        $columns = ["$table.id", "$table.entities_id"];
        foreach (['name', 'serial', 'otherserial', 'locations_id'] as $column) {
            if ($DB->fieldExists($table, $column)) {
                $columns[] = "$table.$column";
            }
        }
        $rows = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (
                $DB->request([
                    'SELECT' => $columns,
                    'FROM'   => $table,
                    'WHERE'  => ["$table.id" => $chunk] + self::assetCriteria($itemtype, $table, $entities),
                ]) as $row
            ) {
                $rows[(int) $row['id']] = $row;
            }
        }
        return $rows;
    }

    /**
     * @param array<string, array{0: class-string<CommonDBTM>, 1: int}> $found
     * @return array<int, CommonDBTM>
     */
    private static function load(array $found): array
    {
        $items = [];
        foreach ($found as [$itemtype, $id]) {
            $item = getItemForItemtype($itemtype);
            if ($item && $item->getFromDB($id)) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * Table of a Fields plugin container for an item type, e.g.
     * glpi_plugin_fields_computerlegacyinventoryids. Namespaced classes (custom assets) lose
     * their separators, as the Fields plugin names them.
     */
    public static function getFieldsTable(string $itemtype, string $container): string
    {
        return 'glpi_plugin_fields_' . strtolower(str_replace('\\', '', $itemtype)) . $container;
    }

    /**
     * In the user's scope, not deleted, not a template (when the type has those columns), and of
     * this item type.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $entities
     * @return array<mixed>
     */
    private static function assetCriteria(string $itemtype, string $table, array $entities): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Custom assets share one table: getSystemSQLCriteria() restricts to this definition.
        $criteria = ["$table.entities_id" => $entities] + $itemtype::getSystemSQLCriteria($table);
        foreach (['is_deleted', 'is_template'] as $flag) {
            if ($DB->fieldExists($table, $flag)) {
                $criteria["$table.$flag"] = 0;
            }
        }
        return $criteria;
    }
}
