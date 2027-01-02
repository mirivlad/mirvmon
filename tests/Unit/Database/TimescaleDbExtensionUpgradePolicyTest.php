<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\TimescaleDbExtensionUpgradeException;
use App\Database\TimescaleDbExtensionUpgradePolicy;
use PHPUnit\Framework\TestCase;

final class TimescaleDbExtensionUpgradePolicyTest extends TestCase
{
    private TimescaleDbExtensionUpgradePolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new TimescaleDbExtensionUpgradePolicy();
    }

    public function testFreshDatabaseOnSupportedMatrixDefersExtensionCreationToMigrations(): void
    {
        $decision = $this->policy->decide(
            17,
            null,
            '2.28.5',
            'mirvmon',
            '',
            true,
            false
        );

        self::assertSame(TimescaleDbExtensionUpgradePolicy::ACTION_INSTALL_BY_MIGRATION, $decision['action']);
        self::assertNull($decision['installedVersion']);
        self::assertSame('2.28.5', $decision['targetVersion']);
    }

    public function testCurrentSupportedVersionIsIdempotent(): void
    {
        $decision = $this->policy->decide(
            17,
            '2.28.5',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            true,
            false
        );

        self::assertSame(TimescaleDbExtensionUpgradePolicy::ACTION_UP_TO_DATE, $decision['action']);
        self::assertSame('2.28.5', $decision['installedVersion']);
        self::assertSame('2.28.5', $decision['targetVersion']);
    }

    public function testOlderSupportedVersionWithSupportedPathIsUpdated(): void
    {
        $decision = $this->policy->decide(
            17,
            '2.28.3',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            true,
            true
        );

        self::assertSame(TimescaleDbExtensionUpgradePolicy::ACTION_UPDATE, $decision['action']);
        self::assertSame('2.28.3', $decision['installedVersion']);
        self::assertSame('2.28.5', $decision['targetVersion']);
    }

    public function testMissingExtensionControlFileIsActionable(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('TimescaleDB extension is not available');

        $this->policy->decide(17, '2.28.3', null, 'mirvmon', 'mirvmon', true, false);
    }

    public function testNewerSupportedLineVersionIsNeverDowngraded(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('downgrade is not supported');

        $this->policy->decide(17, '2.28.5', '2.28.3', 'mirvmon', 'mirvmon', true, true);
    }

    public function testUnsupportedTargetLineIsRejectedBeforeUpdate(): void
    {
        foreach (['2.32.3', '3.0.0'] as $unsupportedTarget) {
            try {
                $this->policy->decide(
                    17,
                    '2.28.5',
                    $unsupportedTarget,
                    'mirvmon',
                    'mirvmon',
                    true,
                    true
                );
                self::fail('Expected unsupported target ' . $unsupportedTarget . ' to be rejected.');
            } catch (TimescaleDbExtensionUpgradeException $exception) {
                self::assertStringContainsString('outside the supported 2.28.x line', $exception->getMessage());
                self::assertStringContainsString($unsupportedTarget, $exception->getMessage());
            }
        }
    }

    public function testFreshDatabaseOnUnsupportedLineIsRejected(): void
    {
        foreach (['2.32.3', '3.0.0'] as $unsupportedTarget) {
            try {
                $this->policy->decide(17, null, $unsupportedTarget, 'mirvmon', '', true, false);
                self::fail('Expected fresh unsupported target ' . $unsupportedTarget . ' to be rejected.');
            } catch (TimescaleDbExtensionUpgradeException $exception) {
                self::assertStringContainsString('outside the supported 2.28.x line', $exception->getMessage());
                self::assertStringContainsString($unsupportedTarget, $exception->getMessage());
            }
        }
    }

    public function testAlreadyInstalledUnsupportedLineIsRejected(): void
    {
        foreach (['2.32.3', '3.0.0'] as $unsupportedVersion) {
            try {
                $this->policy->decide(
                    17,
                    $unsupportedVersion,
                    $unsupportedVersion,
                    'mirvmon',
                    'mirvmon',
                    true,
                    false
                );
                self::fail('Expected installed unsupported ' . $unsupportedVersion . ' to be rejected.');
            } catch (TimescaleDbExtensionUpgradeException $exception) {
                self::assertStringContainsString('outside the supported 2.28.x line', $exception->getMessage());
                self::assertStringContainsString($unsupportedVersion, $exception->getMessage());
            }
        }
    }

    public function testInstalledUnsupportedLineIsRejectedEvenWhenTargetIsSupported(): void
    {
        foreach (['2.27.0', '2.32.3', '3.0.0'] as $unsupportedInstalled) {
            try {
                $this->policy->decide(
                    17,
                    $unsupportedInstalled,
                    '2.28.5',
                    'mirvmon',
                    'mirvmon',
                    true,
                    true
                );
                self::fail('Expected installed ' . $unsupportedInstalled . ' to be rejected.');
            } catch (TimescaleDbExtensionUpgradeException $exception) {
                self::assertStringContainsString('outside the supported 2.28.x line', $exception->getMessage());
                self::assertStringContainsString($unsupportedInstalled, $exception->getMessage());
            }
        }
    }

    public function testUnsupportedPostgresMajorIsRejectedForCurrentAndFreshDatabases(): void
    {
        foreach ([16, 18] as $unsupportedMajor) {
            foreach ([
                ['2.28.5', '2.28.5'],
                [null, '2.28.5'],
                ['2.28.3', '2.28.5'],
            ] as [$installed, $target]) {
                try {
                    $this->policy->decide(
                        $unsupportedMajor,
                        $installed,
                        $target,
                        'mirvmon',
                        'mirvmon',
                        true,
                        true
                    );
                    self::fail('Expected PostgreSQL major ' . $unsupportedMajor . ' to be rejected.');
                } catch (TimescaleDbExtensionUpgradeException $exception) {
                    self::assertStringContainsString(
                        'PostgreSQL major version ' . $unsupportedMajor . ' is not supported',
                        $exception->getMessage()
                    );
                    self::assertStringContainsString('PostgreSQL 17', $exception->getMessage());
                    self::assertStringContainsString('2.28.x', $exception->getMessage());
                }
            }
        }
    }

    public function testVersionWithoutUpdatePathIsRejected(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('no supported TimescaleDB extension update path from 2.28.3 to 2.28.5');

        $this->policy->decide(17, '2.28.3', '2.28.5', 'mirvmon', 'mirvmon', true, false);
    }

    public function testMissingAlterPrivilegeIsActionable(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('database role "app_role" cannot update extension "timescaledb"');

        $this->policy->decide(17, '2.28.3', '2.28.5', 'app_role', 'postgres', false, true);
    }

    public function testSuperuserOrOwnerMembershipCanAlter(): void
    {
        $decision = $this->policy->decide(
            17,
            '2.28.3',
            '2.28.5',
            'app_role',
            'mirvmon',
            true,
            true
        );

        self::assertSame(TimescaleDbExtensionUpgradePolicy::ACTION_UPDATE, $decision['action']);
    }

    public function testMalformedInstalledVersionIsRejected(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('unrecognized installed TimescaleDB extension version');

        $this->policy->decide(
            17,
            '2.28.3; DROP EXTENSION timescaledb',
            '2.28.5',
            'mirvmon',
            'mirvmon',
            true,
            true
        );
    }
}
