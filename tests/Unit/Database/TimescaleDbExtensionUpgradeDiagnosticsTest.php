<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\TimescaleDbExtensionUpgradeDiagnostics;
use PHPUnit\Framework\TestCase;

final class TimescaleDbExtensionUpgradeDiagnosticsTest extends TestCase
{
    public function testVerifyFailureAfterSuccessfulAlterDoesNotClaimRollback(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::verificationFailure(
            '2.28.5',
            null,
            '08006',
            'server closed the connection unexpectedly'
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('returned success', $message);
        self::assertStringContainsString('verifying', $message);
        self::assertStringContainsString('may have been committed', $message);
        self::assertStringContainsString('no rollback is assumed', $message);
        self::assertStringContainsString('Restart/redeploy will re-inspect', $message);
        self::assertStringNotContainsString('rolled back', $message);
        self::assertStringNotContainsString('No changes were applied', $message);
    }

    public function testVersionMismatchAfterSuccessfulAlterDoesNotClaimRollback(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::verificationFailure(
            '2.28.5',
            '2.28.4',
            null,
            ''
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('returned success', $message);
        self::assertStringContainsString('2.28.4', $message);
        self::assertStringContainsString('no rollback is assumed', $message);
        self::assertStringContainsString('Restart/redeploy will re-inspect', $message);
        self::assertStringNotContainsString('rolled back', $message);
        self::assertStringNotContainsString('No changes were applied', $message);
    }

    public function testUnknownConnectionOutcomeDuringAlterIsExplicitlyUnknown(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::alterFailure(
            '08006',
            'connection lost while executing statement',
            '2.28.3',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            '2.28.5'
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('outcome of ALTER EXTENSION is unknown', $message);
        self::assertStringContainsString('may already have been applied', $message);
        self::assertStringContainsString('no rollback is assumed', $message);
        self::assertStringContainsString('Observed installed extension version after failure: 2.28.5', $message);
        self::assertStringContainsString('Restart/redeploy will re-inspect', $message);
        self::assertStringNotContainsString('rolled back', $message);
    }

    public function testNonSqlStateClientErrorIsTreatedAsUnknownOutcome(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::alterFailure(
            '7',
            'lost connection to server',
            '2.28.3',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            '2.28.3'
        );

        self::assertStringContainsString('outcome of ALTER EXTENSION is unknown', $exception->getMessage());
        self::assertStringNotContainsString('rolled back', $exception->getMessage());
    }

    public function testObservedStateMissingStatesThatItCouldNotBeObserved(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::alterFailure(
            '55P03',
            'canceling statement due to lock timeout',
            '2.28.3',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            null
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('timed out waiting for a database lock', $message);
        self::assertStringContainsString('rolled the statement back', $message);
        self::assertStringContainsString('could not be observed after failure', $message);
    }

    public function testServerRejectedAlterReportsObservedState(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::alterFailure(
            'XX000',
            'update script failed',
            '2.28.3',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            '2.28.3'
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('PostgreSQL rejected ALTER EXTENSION', $message);
        self::assertStringContainsString('rolled the statement back', $message);
        self::assertStringContainsString('Observed installed extension version after failure: 2.28.3', $message);
        self::assertStringContainsString('XX000', $message);
    }

    public function testConnectionFailureBeforeAlterSaysAlterWasNotExecuted(): void
    {
        $exception = TimescaleDbExtensionUpgradeDiagnostics::connectionFailure(
            '08006',
            'connection refused'
        );
        $message = $exception->getMessage();

        self::assertStringContainsString('ALTER EXTENSION was not executed', $message);
        self::assertStringContainsString('fresh database session', $message);
    }
}
