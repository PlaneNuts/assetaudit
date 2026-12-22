<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Physical inventory audits: freeze the expected items of an entity, count
 * them by scanning, set their "Date of last physical inventory" and correct
 * their location, then report variances. See SPEC.md.
 *
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Assetaudit\Menu;
use GlpiPlugin\Assetaudit\Profile as AuditProfile;

define('PLUGIN_ASSETAUDIT_VERSION', '1.0.0');

// Minimal GLPI version, inclusive
define('PLUGIN_ASSETAUDIT_MIN_GLPI_VERSION', '11.0.0');
// Maximum GLPI version, exclusive (SPEC.md §2: core facts must be re-checked on upgrade)
define('PLUGIN_ASSETAUDIT_MAX_GLPI_VERSION', '11.0.99');

/**
 * Init hooks of the plugin.
 */
function plugin_init_assetaudit(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    // GLPI 11 enforces CSRF on every non-GET request (CheckCsrfListener): nothing to declare.

    Plugin::registerClass(AuditProfile::class, ['addtabon' => Profile::class]);

    // Rights are checked where it matters (Menu::getMenuContent(), front/*.php).
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['assetaudit'] = 'front/config.form.php';
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['assetaudit']  = ['tools' => Menu::class];

    if (!Plugin::isPluginActive('assetaudit')) {
        // Not installed / not active: the tables may not exist, don't touch the database.
        return;
    }

    // Confirmation dialogs and the start form preview (public/js/assetaudit.js, no inline JS).
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetaudit'] = ['js/assetaudit.js'];
}

/**
 * Get the name and the version of the plugin.
 */
function plugin_version_assetaudit(): array
{
    return [
        'name'         => __('Asset audit', 'assetaudit'),
        'version'      => PLUGIN_ASSETAUDIT_VERSION,
        'author'       => 'Terrell Eaton',
        'license'      => 'GPLv3',
        'homepage'     => 'https://github.com/PlaneNuts/assetaudit',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ASSETAUDIT_MIN_GLPI_VERSION,
                'max' => PLUGIN_ASSETAUDIT_MAX_GLPI_VERSION,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
        // No inline scripts or event handlers in the plugin's pages.
        'csp_compliant' => true,
    ];
}

/**
 * Check pre-requisites before install.
 */
function plugin_assetaudit_check_prerequisites(): bool
{
    return true;
}

/**
 * Check configuration process.
 *
 * @param bool $verbose Whether to display message on failure
 */
function plugin_assetaudit_check_config($verbose = false): bool
{
    return true;
}
