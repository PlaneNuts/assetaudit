<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Glpi\DBAL\QuerySubQuery;
use Session;

/**
 * A physical inventory audit of one entity (optionally with its sub-entities) and some item
 * types. See SPEC.md §5–§7.
 *
 * All writes go through the plugin's managers: the standard CRUD rights are always false, so
 * GLPI's generic forms, massive actions and APIs can't create or edit audits.
 */
class Audit extends CommonDBTM
{
    public static $rightname = 'plugin_assetaudit_audit';

    public $dohistory = true;

    /** No "Item successfully added" message: the plugin's pages say what happened. */
    public $auto_message_on_action = false;

    /** Scan, submit and un-count own lines in open audits (SPEC §6). */
    public const COUNT  = 256;
    /** Start audits, refresh the expected list; complete or cancel own audits. */
    public const START  = 512;
    /** Complete, cancel and reopen any visible audit; un-count any line. */
    public const MANAGE = 1024;

    public const STATUS_OPEN      = 'open';
    public const STATUS_BUSY      = 'busy';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public static function getTypeName($nb = 0)
    {
        return _n('Asset audit', 'Asset audits', $nb, 'assetaudit');
    }

    public static function getIcon()
    {
        return 'ti ti-clipboard-check';
    }

    /**
     * @return array<string, string> status => label
     */
    public static function getStatusChoices(): array
    {
        return [
            self::STATUS_OPEN      => __('Open', 'assetaudit'),
            self::STATUS_BUSY      => __('Processing', 'assetaudit'),
            self::STATUS_COMPLETED => __('Completed', 'assetaudit'),
            self::STATUS_CANCELLED => __('Cancelled', 'assetaudit'),
        ];
    }

    public static function getStatusLabel(string $status): string
    {
        return self::getStatusChoices()[$status] ?? $status;
    }

    /* ------------------------------------------------------------------ */
    /* Rights                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Only the rights this plugin actually uses; the standard CREATE/UPDATE/DELETE/PURGE
     * bits are deliberately absent so they can't be granted by mistake.
     */
    public function getRights($interface = 'central')
    {
        return self::getRightsList();
    }

    /**
     * @return array<int, array{short: string, long: string}>
     */
    public static function getRightsList(): array
    {
        return [
            READ         => [
                'short' => __('Read'),
                'long'  => __('See audits of my entities, their progress and results, and download them', 'assetaudit'),
            ],
            self::COUNT  => [
                'short' => __('Count', 'assetaudit'),
                'long'  => __('Scan and submit items in open audits; un-count my own lines', 'assetaudit'),
            ],
            self::START  => [
                'short' => __('Start', 'assetaudit'),
                'long'  => __('Start audits and refresh their expected list; complete or cancel my own audits', 'assetaudit'),
            ],
            self::MANAGE => [
                'short' => __('Manage', 'assetaudit'),
                'long'  => __('Complete, cancel and reopen any audit of my entities; un-count any line', 'assetaudit'),
            ],
        ];
    }

    /** Every action also requires READ (SPEC §6). */
    public static function canView(): bool
    {
        return Session::haveRight(self::$rightname, READ);
    }

    public static function canCount(): bool
    {
        return self::canView() && Session::haveRight(self::$rightname, self::COUNT);
    }

    public static function canStart(): bool
    {
        return self::canView() && Session::haveRight(self::$rightname, self::START);
    }

    public static function canManage(): bool
    {
        return self::canView() && Session::haveRight(self::$rightname, self::MANAGE);
    }

    // Writes only through the plugin's managers (see class comment).
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Visible when the user has READ and at least one of the audit's entities is in their
     * AuditScope (SPEC §4).
     */
    public function canViewItem(): bool
    {
        if (!self::canView() || $this->isNewItem()) {
            return false;
        }
        return countElementsInTable(Install::TABLE_AUDITS, [
            'id' => $this->getID(),
        ] + self::getVisibilityCriteria()) > 0;
    }

    /**
     * Query-builder criteria on the audits table: only audits the current user may see.
     * Used by the plugin's own lists and by plugin_assetaudit_addDefaultWhere().
     *
     * @return array<mixed>
     */
    public static function getVisibilityCriteria(): array
    {
        $entities = AuditScope::getEntities();
        if (!self::canView() || $entities === []) {
            return [Install::TABLE_AUDITS . '.id' => 0];
        }
        return [
            Install::TABLE_AUDITS . '.id' => new QuerySubQuery([
                'SELECT' => 'plugin_assetaudit_audits_id',
                'FROM'   => Install::TABLE_ENTITIES,
                'WHERE'  => ['entities_id' => $entities],
            ]),
        ];
    }

    public static function getSearchURL($full = true)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $path = '/plugins/assetaudit/front/audit.php';
        return $full ? $CFG_GLPI['root_doc'] . $path : $path;
    }

    public static function getFormURL($full = true)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $path = '/plugins/assetaudit/front/audit.form.php';
        return $full ? $CFG_GLPI['root_doc'] . $path : $path;
    }

    public function rawSearchOptions()
    {
        $options = [];

        $options[] = [
            'id'   => 'common',
            'name' => self::getTypeName(1),
        ];

        $options[] = [
            'id'            => '1',
            'table'         => $this->getTable(),
            'field'         => 'name',
            'name'          => __('Name'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $options[] = [
            'id'            => '2',
            'table'         => $this->getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $options[] = [
            'id'            => '3',
            'table'         => $this->getTable(),
            'field'         => 'status',
            'name'          => __('Status'),
            'datatype'      => 'specific',
            'massiveaction' => false,
        ];

        $options[] = [
            'id'            => '4',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => \Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $options[] = [
            'id'            => '5',
            'table'         => $this->getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $options;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            return htmlescape(self::getStatusLabel((string) $values[$field]));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }
}
