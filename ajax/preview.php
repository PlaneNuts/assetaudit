<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Start form preview (SPEC.md §9.2): how many items the audit would expect. POST only, from the
 * plugin's JS; GLPI 11 checks the CSRF token of XHR requests from the X-Glpi-Csrf-Token header.
 * Read-only; the start POST validates everything again.
 *
 *   entities_id, include_subentities, itemtypes[], types[<itemtype>][]  ->  {"count": N}
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\AuditManager;

if (!Plugin::isPluginActive('assetaudit') || !Audit::canStart()) {
    throw new AccessDeniedHttpException();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    throw new BadRequestHttpException();
}

$itemtypes = is_array($_POST['itemtypes'] ?? null) ? array_filter($_POST['itemtypes'], 'is_string') : [];

header('Content-Type: application/json; charset=UTF-8');
echo json_encode([
    'count' => AuditManager::countExpected(
        (int) ($_POST['entities_id'] ?? -1),
        !empty($_POST['include_subentities']),
        array_values($itemtypes),
        $_POST['types'] ?? []
    ),
]);
