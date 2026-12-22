<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Audit page and start form (SPEC.md §9.2, §9.3).
 *
 *   GET                     start form (Start right)
 *   POST start=1            start an audit, then show it
 *   GET  ?id=N[&view=remaining|transit&start=K]   audit page
 *   POST refresh=1, id=N    refresh the expected list (Start or Manage, audit open)
 *   POST submit=1, id=N     submit the user's cart (Count, audit open)
 *   POST uncount=1, id=N, lines_id=L   un-count a line (own with Count, any with Manage)
 *   POST cancel=1, id=N     cancel the audit and restore what it wrote (starter or Manage)
 *
 * GLPI 11: served through the Symfony router; the firewall requires an authenticated session
 * and CheckCsrfListener checks the CSRF token of every POST.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\AuditException;
use GlpiPlugin\Assetaudit\AuditManager;
use GlpiPlugin\Assetaudit\AuditView;
use GlpiPlugin\Assetaudit\CountManager;
use GlpiPlugin\Assetaudit\Menu;
use GlpiPlugin\Assetaudit\TransitInfo;

/** @var array $CFG_GLPI */
global $CFG_GLPI;

if (!Plugin::isPluginActive('assetaudit') || !Audit::canView()) {
    throw new AccessDeniedHttpException();
}

/**
 * The audit named by the request, if the user may see it; 404 otherwise (an audit outside the
 * user's entities looks exactly like one that does not exist).
 */
$load_audit = static function (int $id): Audit {
    $audit = new Audit();
    if ($id <= 0 || !$audit->getFromDB($id) || !$audit->canViewItem()) {
        throw new NotFoundHttpException();
    }
    return $audit;
};

// ---- Start an audit -------------------------------------------------------------------
if (isset($_POST['start'])) {
    if (!Audit::canStart()) {
        throw new AccessDeniedHttpException();
    }
    try {
        $audits_id = AuditManager::start($_POST);
        Session::addMessageAfterRedirect(__s('The audit was started and its expected list frozen.', 'assetaudit'));
        Html::redirect(Audit::getFormURLWithID($audits_id));
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        Html::redirect(Audit::getFormURL());
    }
    return;
}

// ---- Refresh the expected list ----------------------------------------------------------
if (isset($_POST['refresh'])) {
    $audit = $load_audit((int) ($_POST['id'] ?? 0));
    if (!Audit::canStart() && !Audit::canManage()) {
        throw new AccessDeniedHttpException();
    }
    try {
        $result = AuditManager::refresh($audit);
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Expected list refreshed: %1$d item(s) added, %2$d unexpected item(s) now expected.', 'assetaudit'),
            $result['added'],
            $result['reclassified']
        )));
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Audit::getFormURLWithID((int) $audit->getID()));
    return;
}

// ---- Submit the cart ------------------------------------------------------------------
if (isset($_POST['submit'])) {
    $audit = $load_audit((int) ($_POST['id'] ?? 0));
    if (!Audit::canCount()) {
        throw new AccessDeniedHttpException();
    }
    try {
        $summary = CountManager::submit($audit);
        $done    = $summary['counted'] + $summary['recounted'] + $summary['unchanged'];
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Cart submitted: %1$d item(s) counted, %2$d recounted, %3$d already counted here, %4$d relocated.', 'assetaudit'),
            $summary['counted'],
            $summary['recounted'],
            $summary['unchanged'],
            $summary['relocated']
        )), false, $done > 0 ? INFO : WARNING);
        if ($summary['warnings'] > 0) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                __('%d item(s) were counted with a warning: see the Counted list.', 'assetaudit'),
                $summary['warnings']
            )), false, WARNING);
        }
        if ($summary['failed'] > 0) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                __('%d item(s) could not be counted and stay in your cart with the reason.', 'assetaudit'),
                $summary['failed']
            )), false, ERROR);
        }
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Audit::getFormURLWithID((int) $audit->getID()));
    return;
}

// ---- Un-count a line ------------------------------------------------------------------
if (isset($_POST['uncount'])) {
    $audit = $load_audit((int) ($_POST['id'] ?? 0));
    if (!Audit::canCount() && !Audit::canManage()) {
        throw new AccessDeniedHttpException();
    }
    try {
        $warnings = CountManager::uncount($audit, (int) ($_POST['lines_id'] ?? 0));
        Session::addMessageAfterRedirect(__s('The line was un-counted.', 'assetaudit'));
        $labels = CountManager::getWarningLabels();
        foreach ($warnings as $warning) {
            Session::addMessageAfterRedirect(htmlescape($labels[$warning] ?? $warning), false, WARNING);
        }
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Audit::getFormURLWithID((int) $audit->getID()) . '&view=' . AuditView::VIEW_COUNTED);
    return;
}

// ---- Cancel the audit -----------------------------------------------------------------
if (isset($_POST['cancel'])) {
    $audit = $load_audit((int) ($_POST['id'] ?? 0));
    if (!AuditManager::canClose($audit)) {
        throw new AccessDeniedHttpException();
    }
    try {
        $result = AuditManager::cancel($audit);
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('The audit was cancelled: %1$d line(s) restored, %2$d left as they were because they changed since the count.', 'assetaudit'),
            $result['restored'],
            $result['skipped']
        )));
        if ($result['failed'] > 0) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                __('%d line(s) could not be restored. The errors were logged.', 'assetaudit'),
                $result['failed']
            )), false, ERROR);
        }
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Audit::getFormURLWithID((int) $audit->getID()));
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    throw new \Glpi\Exception\Http\BadRequestHttpException();
}

// ---- Start form -----------------------------------------------------------------------
if (!isset($_GET['id'])) {
    if (!Audit::canStart()) {
        throw new AccessDeniedHttpException();
    }
    $title = __('Start an audit', 'assetaudit');
    Html::header($title, '', 'tools', Menu::class);
    TemplateRenderer::getInstance()->display('@assetaudit/audit_start.html.twig', [
        'title'       => $title,
        'entities'    => AuditManager::getEntityChoices(),
        'active'      => (int) ($_SESSION['glpiactive_entity'] ?? -1),
        'itemtypes'   => AuditManager::getItemtypeChoices(),
        'form_url'    => Audit::getFormURL(),
        'preview_url' => $CFG_GLPI['root_doc'] . '/plugins/assetaudit/ajax/preview.php',
        'list_url'    => Audit::getSearchURL(),
    ]);
    Html::footer();
    return;
}

// ---- Audit page -----------------------------------------------------------------------
$audit = $load_audit((int) $_GET['id']);
$view  = (string) ($_GET['view'] ?? AuditView::VIEW_REMAINING);
if (!isset(AuditView::getViewChoices()[$view])) {
    $view = AuditView::VIEW_REMAINING;
}

$audit_view = new AuditView($audit);
$page       = $audit_view->getPage($view, (int) ($_GET['start'] ?? 0));
$base_url   = Audit::getFormURLWithID((int) $audit->getID());
$url        = static fn(array $params): string => $base_url . '&' . http_build_query($params);

$start = $page['start'];
$limit = $page['limit'];
$total = $page['total'];
$is_open   = $audit->fields['status'] === Audit::STATUS_OPEN;
$can_count = $is_open && Audit::canCount() && !AuditManager::hasInterruptedCancel((int) $audit->getID());

Html::header((string) $audit->fields['name'], '', 'tools', Menu::class);
TemplateRenderer::getInstance()->display('@assetaudit/audit.html.twig', [
    'audit'        => $audit_view->getHeader(),
    'counters'     => $audit_view->getCounters(),
    'view'         => $view,
    'views'        => AuditView::getViewChoices(),
    'view_urls'    => array_combine(
        array_keys(AuditView::getViewChoices()),
        array_map(static fn(string $key) => $url(['view' => $key]), array_keys(AuditView::getViewChoices()))
    ),
    'transit_available' => TransitInfo::isAvailable(),
    'rows'         => $page['rows'],
    'drift_labels' => AuditView::getDriftLabels(),
    'total'        => $total,
    'first'        => $total > 0 ? $start + 1 : 0,
    'last'         => min($start + $limit, $total),
    'prev_url'     => $start > 0 ? $url(['view' => $view, 'start' => max(0, $start - $limit)]) : '',
    'next_url'     => $start + $limit < $total ? $url(['view' => $view, 'start' => $start + $limit]) : '',
    'form_url'     => Audit::getFormURL(),
    'list_url'     => Audit::getSearchURL(),
    'can_refresh'  => $is_open && (Audit::canStart() || Audit::canManage()),
    'can_count'    => $can_count,
    'can_cancel'   => $is_open && AuditManager::canClose($audit),
    'interrupted'  => $is_open && AuditManager::hasInterruptedCancel((int) $audit->getID()),
    'locations'    => $can_count ? CountManager::getLocationChoices($audit) : [],
    'cart_url'     => $CFG_GLPI['root_doc'] . '/plugins/assetaudit/ajax/cart.php',
    'warning_labels' => CountManager::getWarningLabels(),
]);
Html::footer();
