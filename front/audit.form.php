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
 *   POST complete=1, id=N   complete the audit (starter or Manage; no pending carts)
 *   POST discard_carts=1, id=N   discard every pending cart (Manage)
 *   POST reopen=1, id=N     reopen a completed audit (Manage)
 *   GET  ?id=N&view=results&group=G&start=K   results and variances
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
use GlpiPlugin\Assetaudit\Export;
use GlpiPlugin\Assetaudit\Results;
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

// ---- Complete, discard carts, reopen ----------------------------------------------------
foreach (['complete', 'discard_carts', 'reopen'] as $action) {
    if (!isset($_POST[$action])) {
        continue;
    }
    $audit = $load_audit((int) ($_POST['id'] ?? 0));
    if (!AuditManager::canClose($audit) || ($action !== 'complete' && !Audit::canManage())) {
        throw new AccessDeniedHttpException();
    }
    $view_after = null;
    try {
        switch ($action) {
            case 'complete':
                AuditManager::complete($audit);
                Session::addMessageAfterRedirect(__s('The audit was completed. Its results are final.', 'assetaudit'));
                $view_after = AuditView::VIEW_RESULTS;
                break;
            case 'discard_carts':
                $count = AuditManager::discardCarts($audit);
                Session::addMessageAfterRedirect(htmlescape(sprintf(
                    __('%d item(s) in pending carts were discarded.', 'assetaudit'),
                    $count
                )));
                break;
            case 'reopen':
                AuditManager::reopen($audit);
                Session::addMessageAfterRedirect(__s('The audit was reopened.', 'assetaudit'));
                break;
        }
    } catch (AuditException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::redirect(Audit::getFormURLWithID((int) $audit->getID()) . ($view_after !== null ? '&view=' . $view_after : ''));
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
        'type_choices' => AuditManager::getTypeChoices(),
        'form_url'    => Audit::getFormURL(),
        'preview_url' => $CFG_GLPI['root_doc'] . '/plugins/assetaudit/ajax/preview.php',
        'list_url'    => Audit::getSearchURL(),
    ]);
    Html::footer();
    return;
}

// ---- Audit page -----------------------------------------------------------------------
$audit      = $load_audit((int) $_GET['id']);
$audits_id  = (int) $audit->getID();
$results    = new Results($audit);
$frozen     = $results->isFrozen();
$is_open    = $audit->fields['status'] === Audit::STATUS_OPEN;
$interrupted = $is_open && AuditManager::hasInterruptedCancel($audits_id);
$can_close  = AuditManager::canClose($audit);
$can_count  = $is_open && Audit::canCount() && !$interrupted;
$can_results = $frozen || Audit::canManage();

// Tabs: an open audit lists what remains; a closed one shows its results.
$views = AuditView::getViewChoices();
if ($frozen) {
    unset($views[AuditView::VIEW_REMAINING], $views[AuditView::VIEW_TRANSIT]);
} elseif (!$can_results) {
    unset($views[AuditView::VIEW_RESULTS]);
}
if (!TransitInfo::isAvailable()) {
    unset($views[AuditView::VIEW_TRANSIT]);
}
$view = (string) ($_GET['view'] ?? ($frozen ? AuditView::VIEW_RESULTS : AuditView::VIEW_REMAINING));
if (!isset($views[$view])) {
    $view = array_key_first($views);
}

$audit_view = new AuditView($audit);
$base_url   = Audit::getFormURLWithID($audits_id);
$url        = static fn(array $params): string => $base_url . '&' . http_build_query($params);
$start      = max(0, (int) ($_GET['start'] ?? 0));

$summary = [];
$group   = '';
if ($view === AuditView::VIEW_RESULTS) {
    $summary = $results->getSummary();
    $group   = (string) ($_GET['group'] ?? '');
    if (!isset(Results::getGroupLabels()[$group])) {
        // First group with lines, missing items first.
        $group = Results::MISSING;
        foreach ($summary as $key => $count) {
            if ($count > 0) {
                $group = $key;
                break;
            }
        }
    }
    $data  = $results->getGroupLines($group, $start, AuditView::PAGE_SIZE);
    $total = $data['total'];
    $start = $start >= $total ? 0 : $start;
    $page  = [
        'rows'  => $audit_view->describeLines($data['lines'], false),
        'total' => $total,
        'start' => $start,
        'limit' => AuditView::PAGE_SIZE,
    ];
} else {
    $page = $audit_view->getPage($view, $start);
}

$start = $page['start'];
$limit = $page['limit'];
$total = $page['total'];
$paging = ['view' => $view] + ($group !== '' ? ['group' => $group] : []);

$downloads = [];
foreach ([Export::WHAT_REMAINING, Export::WHAT_RESULTS] as $what) {
    if (Export::canExport($audit, $what) && !($what === Export::WHAT_REMAINING && $frozen)) {
        foreach ([Export::FORMAT_CSV, Export::FORMAT_XLSX] as $format) {
            $downloads[$what][$format] = Export::getUrl($audits_id, $what, $format);
        }
    }
}

Html::header((string) $audit->fields['name'], '', 'tools', Menu::class);
TemplateRenderer::getInstance()->display('@assetaudit/audit.html.twig', [
    'audit'          => $audit_view->getHeader(),
    'counters'       => $audit_view->getCounters(),
    'view'           => $view,
    'views'          => $views,
    'view_urls'      => array_combine(
        array_keys($views),
        array_map(static fn(string $key) => $url(['view' => $key]), array_keys($views))
    ),
    'rows'           => $page['rows'],
    'drift_labels'   => AuditView::getDriftLabels(),
    'total'          => $total,
    'first'          => $total > 0 ? $start + 1 : 0,
    'last'           => min($start + $limit, $total),
    'prev_url'       => $start > 0 ? $url($paging + ['start' => max(0, $start - $limit)]) : '',
    'next_url'       => $start + $limit < $total ? $url($paging + ['start' => $start + $limit]) : '',
    'form_url'       => Audit::getFormURL(),
    'list_url'       => Audit::getSearchURL(),
    'can_refresh'    => $is_open && !$interrupted && (Audit::canStart() || Audit::canManage()),
    'can_count'      => $can_count,
    'can_cancel'     => $is_open && $can_close,
    'can_complete'   => $is_open && $can_close && !$interrupted,
    'can_reopen'     => $audit->fields['status'] === Audit::STATUS_COMPLETED && $can_close && Audit::canManage(),
    'can_discard'    => $is_open && $can_close && Audit::canManage(),
    'pending_carts'  => $is_open && $can_close ? AuditManager::getPendingCarts($audits_id) : [],
    'interrupted'    => $interrupted,
    'frozen'         => $frozen,
    'locations'      => $can_count ? CountManager::getLocationOptions($audit) : [],
    'cart_url'       => $CFG_GLPI['root_doc'] . '/plugins/assetaudit/ajax/cart.php',
    'warning_labels' => CountManager::getWarningLabels(),
    'summary'        => $summary,
    'group'          => $group,
    'group_labels'   => Results::getGroupLabels(),
    'group_urls'     => array_map(
        static fn(string $key) => $url(['view' => AuditView::VIEW_RESULTS, 'group' => $key]),
        array_combine(array_keys(Results::getGroupLabels()), array_keys(Results::getGroupLabels()))
    ),
    'downloads'      => $downloads,
]);
Html::footer();
