<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use RuntimeException;

/**
 * An action was refused or failed. The message is plain text meant for the user, and never
 * names anything outside the user's scope.
 */
final class AuditException extends RuntimeException
{
}
