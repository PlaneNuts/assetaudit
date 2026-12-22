<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Count screen (SPEC.md §7 "Scan", §9.3 "Count"). POST only, from the plugin's JS; GLPI 11
 * checks the CSRF token of XHR requests from the X-Glpi-Csrf-Token header. Nothing here writes
 * to assets: only the user's own cart and the audit's unknown codes. Submitting the cart is a
 * normal form POST to front/audit.form.php.
 *
 *   id=N & action=state                                   -> {status: "ok", cart}
 *   id=N & action=location & locations_id=L               -> {status: "ok", cart}
 *   id=N & action=scan & code=…                           -> {status: added|notice|unknown|choose|error, …, cart}
 *   id=N & action=pick & itemtype=… & items_id=… & method=scan|manual & code=…
 *   id=N & action=search & term=…                         -> {status: "results", matches}
 *   id=N & action=remove & cartitems_id=K                 -> {status: "ok", cart}
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\AuditException;
use GlpiPlugin\Assetaudit\CountManager;

if (!Plugin::isPluginActive('assetaudit') || !Audit::canCount()) {
    throw new AccessDeniedHttpException();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    throw new BadRequestHttpException();
}

$audit = new Audit();
if (!$audit->getFromDB((int) ($_POST['id'] ?? 0)) || !$audit->canViewItem()) {
    throw new NotFoundHttpException();
}

header('Content-Type: application/json; charset=UTF-8');

try {
    $answer = match ((string) ($_POST['action'] ?? '')) {
        'state'    => (static function () use ($audit): array {
            CountManager::checkCanCount($audit);
            return ['status' => 'ok'];
        })(),
        'location' => (static function () use ($audit): array {
            CountManager::setLocation($audit, (int) ($_POST['locations_id'] ?? 0));
            return ['status' => 'ok'];
        })(),
        'scan'     => CountManager::scan($audit, (string) ($_POST['code'] ?? '')),
        'pick'     => CountManager::pick(
            $audit,
            (string) ($_POST['itemtype'] ?? ''),
            (int) ($_POST['items_id'] ?? 0),
            (string) ($_POST['method'] ?? ''),
            (string) ($_POST['code'] ?? '')
        ),
        'search'   => CountManager::search($audit, (string) ($_POST['term'] ?? '')),
        'remove'   => (static function () use ($audit): array {
            CountManager::remove($audit, (int) ($_POST['cartitems_id'] ?? 0));
            return ['status' => 'ok'];
        })(),
        default    => throw new BadRequestHttpException(),
    };
} catch (AuditException $e) {
    $answer = ['status' => 'error', 'message' => $e->getMessage()];
}

// Every answer but a search carries the cart, so the page always shows the server's truth.
if (($answer['status'] ?? '') !== 'results') {
    $answer['cart'] = CountManager::getCartState($audit);
}
echo json_encode($answer, JSON_UNESCAPED_UNICODE);
