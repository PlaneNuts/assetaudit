<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Audit list (SPEC.md §9.1): audits whose entities overlap the user's AuditScope.
 *
 *   GET ?status=all|open|busy|completed|cancelled&start=N
 *
 * GLPI 11: served through the Symfony router; inc/includes.php is not included and the
 * firewall already requires an authenticated session.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\AuditList;
use GlpiPlugin\Assetaudit\Config;
use GlpiPlugin\Assetaudit\Menu;

if (!Plugin::isPluginActive('assetaudit')) {
    throw new AccessDeniedHttpException();
}

if (!Audit::canView()) {
    throw new AccessDeniedHttpException();
}

$list    = new AuditList();
$filters = $list->readFilters($_GET);
$page    = $list->getPage($filters);

$start = $page['start'];
$limit = $page['limit'];
$total = $page['total'];
$base  = ['status' => $filters['status']];

$title = Audit::getTypeName(Session::getPluralNumber());
Html::header($title, '', 'tools', Menu::class);
TemplateRenderer::getInstance()->display('@assetaudit/audits.html.twig', [
    'title'      => $title,
    'rows'       => $page['rows'],
    'filters'    => $filters,
    'statuses'   => AuditList::getStatusFilterChoices(),
    'action_url' => AuditList::getUrl(),
    'config_url' => Session::haveRight(Config::$rightname, READ) ? Config::getConfigFormUrl() : '',
    'start_url'  => Audit::canStart() ? Audit::getFormURL() : '',
    'total'      => $total,
    'first'      => $total > 0 ? $start + 1 : 0,
    'last'       => min($start + $limit, $total),
    'prev_url'   => $start > 0 ? AuditList::getUrl($base + ['start' => max(0, $start - $limit)]) : '',
    'next_url'   => $start + $limit < $total ? AuditList::getUrl($base + ['start' => $start + $limit]) : '',
]);
Html::footer();
