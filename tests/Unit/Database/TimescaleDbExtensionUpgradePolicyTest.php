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

    public function testFreshDatabaseDefersExtensionCreationToMigrations(): void
    {
        $decision = $this->policy->decide(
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

    public function testCurrentVersionIsIdempotent(): void
    {
        $decision = $this->policy->decide(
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

    public function testOlderVersionWithSupportedPathIsUpdated(): void
    {
        $decision = $this->policy->decide(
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

        $this->policy->decide('2.28.3', null, 'mirvmon', 'mirvmon', true, false);
    }

    public function testNewerExtensionIsNeverDowngraded(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('downgrade is not supported');

        $this->policy->decide('2.29.0', '2.28.5', 'mirvmon', 'mirvmon', true, true);
    }

    public function testVersionWithoutUpdatePathIsRejected(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('no supported TimescaleDB extension update path from 2.27.0 to 2.28.5');

        $this->policy->decide('2.27.0', '2.28.5', 'mirvmon', 'mirvmon', true, false);
    }

    public function testMissingAlterPrivilegeIsActionable(): void
    {
        $this->expectException(TimescaleDbExtensionUpgradeException::class);
        $this->expectExceptionMessage('database role "app_role" cannot update extension "timescaledb"');

        $this->policy->decide('2.28.3', '2.28.5', 'app_role', 'postgres', false, true);
    }

    public function testSuperuserOrOwnerMembershipCanAlter(): void
    {
        $decision = $this->policy->decide(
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

        $this->policy->decide('2.28.3; DROP EXTENSION timescaledb', '2.28.5', 'mirvmon', 'mirvmon', true, true);
    }
}
