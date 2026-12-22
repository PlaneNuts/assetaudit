<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use Dropdown;
use Glpi\DBAL\QueryFunction;

/**
 * The audit list (front/audit.php, SPEC.md §9.1): visible audits only (Audit::getVisibilityCriteria),
 * with a status filter and paging. A custom query rather than GLPI's search engine, so the
 * visibility rule is applied the same way everywhere.
 */
final class AuditList
{
    public const PAGE_SIZE = 20;

    public const FILTER_ALL = 'all';

    /**
     * @return array{status: string, start: int}
     */
    public function readFilters(array $get): array
    {
        $status = (string) ($get['status'] ?? self::FILTER_ALL);
        if ($status !== self::FILTER_ALL && !isset(Audit::getStatusChoices()[$status])) {
            $status = self::FILTER_ALL;
        }
        return [
            'status' => $status,
            'start'  => max(0, (int) ($get['start'] ?? 0)),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusFilterChoices(): array
    {
        return [self::FILTER_ALL => __('All statuses', 'assetaudit')] + Audit::getStatusChoices();
    }

    /**
     * @param array{status: string, start: int} $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, start: int, limit: int}
     */
    public function getPage(array $filters): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = Audit::getVisibilityCriteria();
        if ($filters['status'] !== self::FILTER_ALL) {
            $where[Install::TABLE_AUDITS . '.status'] = $filters['status'];
        }

        $total = (int) ($DB->request([
            'SELECT' => [QueryFunction::count('id', alias: 'cpt')],
            'FROM'   => Install::TABLE_AUDITS,
            'WHERE'  => $where,
        ])->current()['cpt'] ?? 0);

        $start = $filters['start'] >= $total ? 0 : $filters['start'];

        $scope = AuditScope::getEntities() ?: [-1];
        $rows  = [];
        foreach (
            $DB->request([
                'FROM'   => Install::TABLE_AUDITS,
                'WHERE'  => $where,
                'ORDER'  => ['date_creation DESC', 'id DESC'],
                'START'  => $start,
                'LIMIT'  => self::PAGE_SIZE,
            ]) as $audit
        ) {
            $id = (int) $audit['id'];
            $rows[] = [
                'id'           => $id,
                'name'         => (string) ($audit['name'] ?? ''),
                'url'          => Audit::getFormURLWithID($id),
                'entity'       => Dropdown::getDropdownName('glpi_entities', (int) $audit['entities_id']),
                'subentities'  => (bool) $audit['include_subentities'],
                'itemtypes'    => self::getItemtypeNames($id),
                'status'       => Audit::getStatusLabel((string) $audit['status']),
                'status_key'   => (string) $audit['status'],
                'starter'      => getUserName((int) $audit['users_id']),
                'date_start'   => (string) ($audit['date_creation'] ?? ''),
                'date_end'     => (string) ($audit['date_completed'] ?? $audit['date_cancelled'] ?? ''),
                // Only the user's part of the audit, like the audit page counters.
                'expected'     => countElementsInTable(Install::TABLE_LINES, [
                    'plugin_assetaudit_audits_id' => $id,
                    'is_expected'                 => 1,
                    'snap_entities_id'            => $scope,
                ]),
                'counted'      => countElementsInTable(Install::TABLE_LINES, [
                    'plugin_assetaudit_audits_id' => $id,
                    'is_expected'                 => 1,
                    'is_counted'                  => 1,
                    'snap_entities_id'            => $scope,
                ]),
            ];
        }

        return ['rows' => $rows, 'total' => $total, 'start' => $start, 'limit' => self::PAGE_SIZE];
    }

    /**
     * @return string[] type names of an audit's item types
     */
    private static function getItemtypeNames(int $audits_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        foreach (
            $DB->request([
                'SELECT' => ['itemtype'],
                'FROM'   => Install::TABLE_ITEMTYPES,
                'WHERE'  => ['plugin_assetaudit_audits_id' => $audits_id],
            ]) as $row
        ) {
            $itemtype = (string) $row['itemtype'];
            $names[]  = is_a($itemtype, \CommonDBTM::class, true) ? $itemtype::getTypeName(1) : $itemtype;
        }
        sort($names);
        return $names;
    }

    /**
     * @param array<string, scalar> $params
     */
    public static function getUrl(array $params = []): string
    {
        $url = Audit::getSearchURL();
        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }
}
