<?php

declare(strict_types=1);

namespace App\Database;

final class TimescaleDbExtensionUpgradeDiagnostics
{
    public static function connectionFailure(string $sqlState, string $detail): TimescaleDbExtensionUpgradeException
    {
        return new TimescaleDbExtensionUpgradeException(sprintf(
            'could not open a fresh database session for the TimescaleDB extension update '
            . '(SQLSTATE %s): %s. ALTER EXTENSION was not executed; check database availability '
            . 'and retry startup/redeploy.',
            $sqlState,
            $detail
        ));
    }

    public static function alterFailure(
        string $sqlState,
        string $detail,
        string $installedVersion,
        string $targetVersion,
        string $currentRole,
        string $extensionOwner,
        ?string $observedVersion
    ): TimescaleDbExtensionUpgradeException {
        $observed = self::observedSuffix($observedVersion);

        if (self::isUnknownOutcome($sqlState)) {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'database connection or client error occurred while executing ALTER EXTENSION '
                . 'timescaledb UPDATE TO \'%s\' from %s (SQLSTATE %s): %s. The outcome of ALTER '
                . 'EXTENSION is unknown; it may already have been applied and no rollback is '
                . 'assumed.%s Restart/redeploy will re-inspect the actual extension state before '
                . 'migrations and proceed idempotently. Do not edit pg_extension or delete the '
                . 'volume.',
                $targetVersion,
                $installedVersion,
                $sqlState,
                $detail,
                $observed
            ));
        }

        if ($sqlState === '55P03') {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'timed out waiting for a database lock while updating TimescaleDB extension %s -> '
                . '%s. PostgreSQL rejected ALTER EXTENSION and rolled the statement back; no '
                . 'partial update was committed and no migrations or application processes were '
                . 'started.%s Another MirvMon instance may be upgrading or a long-running query '
                . 'holds a lock. Retry startup/redeploy (raise TIMESCALEDB_UPGRADE_LOCK_TIMEOUT_MS '
                . 'if a normal upgrade needs more time).',
                $installedVersion,
                $targetVersion,
                $observed
            ));
        }

        if ($sqlState === '57014') {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'timed out while updating TimescaleDB extension %s -> %s. PostgreSQL rejected '
                . 'ALTER EXTENSION and rolled the statement back; no partial update was committed '
                . 'and no migrations or application processes were started.%s Check database load, '
                . 'raise TIMESCALEDB_UPGRADE_STATEMENT_TIMEOUT_MS if needed, then retry '
                . 'startup/redeploy.',
                $installedVersion,
                $targetVersion,
                $observed
            ));
        }

        if (in_array($sqlState, ['40001', '40P01'], true)) {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'concurrent database activity interrupted TimescaleDB extension update %s -> %s '
                . '(SQLSTATE %s). PostgreSQL rolled the statement back without partial migration.%s '
                . 'Retry startup/redeploy.',
                $installedVersion,
                $targetVersion,
                $sqlState,
                $observed
            ));
        }

        if ($sqlState === '42501') {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'database role "%s" cannot update extension "timescaledb" (extension owner: "%s"): '
                . 'the role must own the extension or be a superuser. PostgreSQL rejected ALTER '
                . 'EXTENSION; no changes were applied.%s Run ALTER EXTENSION timescaledb UPDATE as '
                . 'the extension owner or a superuser, or connect the application with the '
                . 'extension-owning role from the supported Compose setup, then restart.',
                $currentRole,
                $extensionOwner,
                $observed
            ));
        }

        return new TimescaleDbExtensionUpgradeException(sprintf(
            'PostgreSQL rejected ALTER EXTENSION timescaledb UPDATE TO \'%s\' from %s and rolled '
            . 'the statement back (SQLSTATE %s): %s. No partial extension update was committed and '
            . 'no migrations or application processes were started.%s Fix the database error and '
            . 'retry startup/redeploy. Do not delete the volume or edit pg_extension manually.',
            $targetVersion,
            $installedVersion,
            $sqlState,
            $detail,
            $observed
        ));
    }

    public static function verificationFailure(
        string $targetVersion,
        ?string $actualVersion,
        ?string $sqlState,
        string $detail
    ): TimescaleDbExtensionUpgradeException {
        if ($sqlState !== null) {
            return new TimescaleDbExtensionUpgradeException(sprintf(
                'ALTER EXTENSION timescaledb UPDATE TO \'%s\' returned success, but verifying the '
                . 'resulting extension version failed (SQLSTATE %s): %s. The ALTER statement was '
                . 'already sent and may have been committed; no rollback is assumed.%s '
                . 'Restart/redeploy will re-inspect the actual extension state before migrations '
                . 'and skip the update if it is already current. Inspect database logs and do not '
                . 'edit pg_extension manually.',
                $targetVersion,
                $sqlState,
                $detail,
                self::observedSuffix($actualVersion)
            ));
        }

        return new TimescaleDbExtensionUpgradeException(sprintf(
            'ALTER EXTENSION timescaledb UPDATE TO \'%s\' returned success, but the installed '
            . 'extension version is %s instead of the expected target. The ALTER statement was '
            . 'already sent and may have been committed; no rollback is assumed.%s Restart/redeploy '
            . 'will re-inspect the actual extension state before migrations; inspect database logs '
            . 'before retrying and do not edit pg_extension manually.',
            $targetVersion,
            $actualVersion !== null && $actualVersion !== '' ? $actualVersion : 'unknown',
            self::observedSuffix($actualVersion)
        ));
    }

    private static function isUnknownOutcome(string $sqlState): bool
    {
        return $sqlState === ''
            || $sqlState === 'HY000'
            || str_starts_with($sqlState, '08')
            || preg_match('/^[0-9A-Z]{5}$/', $sqlState) !== 1;
    }

    private static function observedSuffix(?string $observedVersion): string
    {
        if ($observedVersion !== null && $observedVersion !== '') {
            return ' Observed installed extension version after failure: ' . $observedVersion . '.';
        }

        return ' The current installed extension version could not be observed after failure; '
            . 'restart/redeploy will inspect it before migrations.';
    }
}
