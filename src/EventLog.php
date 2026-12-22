<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use Session;

/**
 * Audit trail (SPEC.md §5, table events): who did what on an audit, and on which item.
 */
final class EventLog
{
    public const START           = 'start';
    public const REFRESH         = 'refresh';
    public const SUBMIT          = 'submit';
    public const UNCOUNT         = 'uncount';
    public const COMPLETE        = 'complete';
    public const CANCEL          = 'cancel';
    public const REOPEN          = 'reopen';
    public const RESTORE_SKIPPED = 'restore_skipped';
    public const DISCARD_CARTS   = 'discard_carts';

    /**
     * @param array<string, mixed> $details
     */
    public static function add(
        int $audits_id,
        string $action,
        array $details = [],
        ?string $itemtype = null,
        int $items_id = 0
    ): void {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->insert(Install::TABLE_EVENTS, [
            'plugin_assetaudit_audits_id' => $audits_id,
            'users_id'                    => Session::getLoginUserID() ?: 0,
            'date'                        => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'action'                      => $action,
            'itemtype'                    => $itemtype,
            'items_id'                    => $items_id,
            'details'                     => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);
    }
}
