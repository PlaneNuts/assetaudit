<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\Install;

/**
 * Plugin install / upgrade process. Idempotent: see Install.
 */
function plugin_assetaudit_install(): bool
{
    return Install::install(new Migration(PLUGIN_ASSETAUDIT_VERSION));
}

/**
 * Plugin uninstall process: removes tables, rights and the plugin's history rows.
 */
function plugin_assetaudit_uninstall(): bool
{
    return Install::uninstall(new Migration(PLUGIN_ASSETAUDIT_VERSION));
}

/**
 * Restriction of GLPI's search engine on audits (Hooks::AUTO_ADD_DEFAULT_WHERE).
 *
 * The plugin's own list (front/audit.php) does not use the search engine, but core search
 * endpoints (ajax/search.php, the APIs) are reachable for any itemtype whose canView() is true.
 * Core would filter on the audit's root entity only; an audit is visible when ANY of its
 * entities is in the user's AuditScope (SPEC.md §4), so apply the same rule here.
 *
 * @param string $itemtype
 * @return array<mixed> query-builder criteria
 */
function plugin_assetaudit_addDefaultWhere($itemtype): array
{
    if ($itemtype === Audit::class) {
        return Audit::getVisibilityCriteria();
    }
    return [];
}
