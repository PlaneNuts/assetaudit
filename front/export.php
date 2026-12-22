<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Downloads (SPEC.md §10): GET ?id=N&what=remaining|results&format=csv|xlsx
 *
 * Read and visibility are checked like the audit page (404 for an audit the user can't see);
 * rows are limited to the lines the user can see. GLPI 11: a legacy front script may return a
 * Symfony Response.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetaudit\Audit;
use GlpiPlugin\Assetaudit\Export;

if (!Plugin::isPluginActive('assetaudit') || !Audit::canView()) {
    throw new AccessDeniedHttpException();
}

$what   = (string) ($_GET['what'] ?? '');
$format = (string) ($_GET['format'] ?? '');
if (
    !in_array($what, [Export::WHAT_REMAINING, Export::WHAT_RESULTS], true)
    || !in_array($format, [Export::FORMAT_CSV, Export::FORMAT_XLSX], true)
) {
    throw new BadRequestHttpException();
}

$audit = new Audit();
if (!$audit->getFromDB((int) ($_GET['id'] ?? 0)) || !$audit->canViewItem()) {
    throw new NotFoundHttpException();
}
if (!Export::canExport($audit, $what)) {
    throw new AccessDeniedHttpException();
}

@set_time_limit(0);
return Export::getResponse($audit, $what, $format);
