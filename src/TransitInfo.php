<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use Plugin;

/**
 * Read-only view of transitmanager's in-transit locks (SPEC.md §11).
 *
 * An item is in transit while transitmanager holds a row for it in its lock table
 * (UNIQUE itemtype + items_id). This class only READS transitmanager's tables: no class of that
 * plugin is used, nothing is written, and its TransferGuard is never touched.
 */
final class TransitInfo
{
    public const TABLE_LOCKS     = 'glpi_plugin_transitmanager_locks';
    public const TABLE_LINES     = 'glpi_plugin_transitmanager_shipments_items';
    public const TABLE_SHIPMENTS = 'glpi_plugin_transitmanager_shipments';

    private static ?bool $available = null;

    /**
     * transitmanager is active and its tables exist.
     */
    public static function isAvailable(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$available === null) {
            self::$available = Plugin::isPluginActive('transitmanager')
                && $DB->tableExists(self::TABLE_LOCKS)
                && $DB->tableExists(self::TABLE_LINES)
                && $DB->tableExists(self::TABLE_SHIPMENTS);
        }
        return self::$available;
    }

    /**
     * Shipment references of the given items that are in transit right now.
     *
     * @param int[] $ids
     * @return array<int, string> items_id => shipment reference (its name, or "#id")
     */
    public static function getReferences(string $itemtype, array $ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        if ($ids === [] || !self::isAvailable()) {
            return [];
        }

        $references = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $DB->request([
                'SELECT'    => [
                    self::TABLE_LOCKS . '.items_id',
                    self::TABLE_SHIPMENTS . '.id AS shipments_id',
                    self::TABLE_SHIPMENTS . '.name AS shipment_name',
                ],
                'FROM'      => self::TABLE_LOCKS,
                'LEFT JOIN' => [
                    self::TABLE_LINES     => [
                        'ON' => [
                            self::TABLE_LINES => 'id',
                            self::TABLE_LOCKS => 'plugin_transitmanager_shipments_items_id',
                        ],
                    ],
                    self::TABLE_SHIPMENTS => [
                        'ON' => [
                            self::TABLE_SHIPMENTS => 'id',
                            self::TABLE_LINES     => 'plugin_transitmanager_shipments_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    self::TABLE_LOCKS . '.itemtype' => $itemtype,
                    self::TABLE_LOCKS . '.items_id' => $chunk,
                ],
            ]);
            foreach ($rows as $row) {
                $name = trim((string) ($row['shipment_name'] ?? ''));
                $references[(int) $row['items_id']] = $name !== ''
                    ? $name
                    : '#' . (int) ($row['shipments_id'] ?? 0);
            }
        }
        return $references;
    }

    /**
     * LEFT JOIN on the lock table for a query FROM the plugin's lines table, so lists and counters
     * can split remaining items from items in transit in SQL. Empty when transitmanager is absent.
     *
     * @return array<string, array<mixed>>
     */
    public static function getLinesJoin(): array
    {
        if (!self::isAvailable()) {
            return [];
        }
        return [
            self::TABLE_LOCKS => [
                'ON' => [
                    self::TABLE_LOCKS   => 'items_id',
                    Install::TABLE_LINES => 'items_id',
                    [
                        'AND' => [self::TABLE_LOCKS . '.itemtype' => new \Glpi\DBAL\QueryExpression(
                            \DBmysql::quoteName(Install::TABLE_LINES . '.itemtype')
                        )],
                    ],
                ],
            ],
        ];
    }

    /**
     * Criteria on a query using getLinesJoin(): the line's item is (not) in transit.
     *
     * @return array<string, mixed>
     */
    public static function getInTransitCriteria(bool $in_transit): array
    {
        if (!self::isAvailable()) {
            // Without transitmanager nothing is in transit.
            return $in_transit ? [Install::TABLE_LINES . '.id' => 0] : [];
        }
        return $in_transit
            ? ['NOT' => [self::TABLE_LOCKS . '.id' => null]]
            : [self::TABLE_LOCKS . '.id' => null];
    }
}
