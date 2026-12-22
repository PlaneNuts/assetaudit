<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonGLPI;
use CronTask;
use Toolbox;

/**
 * Automatic action AuditClaimRelease (SPEC.md §7 "Stale claim"): an audit left in the `busy`
 * status for more than an hour (a PHP fatal error or timeout in the middle of a cancel or a
 * completion) goes back to the status it had before the claim.
 */
class ClaimTask extends CommonGLPI
{
    public const TASK_NAME           = 'AuditClaimRelease';
    public const STALE_CLAIM_MINUTES = 60;

    public static function getTypeName($nb = 0)
    {
        return __('Asset audit', 'assetaudit');
    }

    public static function cronInfo(string $name): array
    {
        return $name === self::TASK_NAME
            ? ['description' => __('Release audits stuck in processing', 'assetaudit')]
            : [];
    }

    public static function register(): void
    {
        // Does nothing if already registered (CronTask::register() checks itemtype + name).
        CronTask::register(self::class, self::TASK_NAME, HOUR_TIMESTAMP, [
            'comment' => __('Asset audit: release audits stuck in processing', 'assetaudit'),
        ]);
    }

    public static function cronAuditClaimRelease(CronTask $task): int
    {
        $released = self::releaseStaleClaims();
        $task->addVolume($released);
        $task->log(sprintf('Stale claims released: %d.', $released));
        return $released > 0 ? 1 : 0;
    }

    public static function releaseStaleClaims(): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $limit = date('Y-m-d H:i:s', strtotime($_SESSION['glpi_currenttime'] ?? 'now') - self::STALE_CLAIM_MINUTES * 60);
        $released = 0;
        foreach (
            $DB->request([
                'SELECT' => ['id', 'claim_status'],
                'FROM'   => Install::TABLE_AUDITS,
                'WHERE'  => [
                    'status'     => Audit::STATUS_BUSY,
                    'date_claim' => ['<', $limit],
                ],
            ]) as $row
        ) {
            if (AuditManager::releaseClaim((int) $row['id'])) {
                $released++;
                Toolbox::logInFile('assetaudit', sprintf(
                    "[claim] audit %d released after %d minutes (back to %s)\n",
                    (int) $row['id'],
                    self::STALE_CLAIM_MINUTES,
                    (string) $row['claim_status']
                ));
            }
        }
        return $released;
    }
}
