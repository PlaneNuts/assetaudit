<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Configuration page (SPEC.md §9.5).
 *
 * GLPI 11: served through the Symfony router; inc/includes.php is no longer included,
 * the firewall already requires an authenticated session, and CSRF is checked on POST
 * by Glpi\Kernel\Listener\ControllerListener\CheckCsrfListener.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Assetaudit\Config;
use GlpiPlugin\Assetaudit\Menu;

if (!Plugin::isPluginActive('assetaudit')) {
    throw new AccessDeniedHttpException();
}

Session::checkRight(Config::$rightname, READ);

$config = Config::getInstance();

if (isset($_POST['update'])) {
    Session::checkRight(Config::$rightname, UPDATE);

    $input = [
        'id'                => Config::CONFIG_ID,
        // Unticked checkboxes and empty multiple selects post nothing: absent means "none".
        'itemtypes'         => $_POST['itemtypes'] ?? [],
        'lookup_fields'     => $_POST['lookup_fields'] ?? [],
        'use_fields_lookup' => $_POST['use_fields_lookup'] ?? 0,
        'fields_container'  => $_POST['fields_container'] ?? '',
        'fields_field'      => $_POST['fields_field'] ?? '',
        'excluded_states'   => $_POST['excluded_states'] ?? [],
        'max_cart_items'    => $_POST['max_cart_items'] ?? 0,
    ];

    // update() returns true even when validation rejected the input (SPEC.md F11).
    if ($config->update($input) && !$config->hasValidationFailed()) {
        Session::addMessageAfterRedirect(__s('Configuration saved.', 'assetaudit'));
    }
    Html::redirect(Config::getConfigFormUrl());
    return;
}

Html::header(Config::getTypeName(), '', 'tools', Menu::class);
$config->showConfigForm();
Html::footer();
