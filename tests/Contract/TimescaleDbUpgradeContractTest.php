<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\TestCase;

final class TimescaleDbUpgradeContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testEntrypointUpgradesExtensionBeforeMigrationsAndApplicationStart(): void
    {
        $entrypoint = (string) file_get_contents($this->root . '/docker/entrypoint.sh');
        $upgrade = strpos($entrypoint, 'php /app/bin/upgrade-timescaledb');
        $migrate = strpos($entrypoint, 'php /app/bin/migrate');
        $exec = strpos($entrypoint, 'exec "$@"');

        self::assertNotFalse($upgrade);
        self::assertNotFalse($migrate);
        self::assertNotFalse($exec);
        self::assertTrue($upgrade < $migrate && $migrate < $exec);

        $dockerfile = (string) file_get_contents($this->root . '/docker/Dockerfile');
        self::assertStringContainsString('/app/bin/upgrade-timescaledb \\', $dockerfile);
        self::assertFileExists($this->root . '/bin/upgrade-timescaledb');
        self::assertTrue(is_executable($this->root . '/bin/upgrade-timescaledb'));

        $upgrader = (string) file_get_contents(
            $this->root . '/src/Database/TimescaleDbExtensionUpgrader.php'
        );
        self::assertStringContainsString('ALTER EXTENSION timescaledb UPDATE TO', $upgrader);
        self::assertStringContainsString('connectionOptions', $upgrader);
        self::assertStringContainsString('lock_timeout', $upgrader);
        self::assertStringContainsString('statement_timeout', $upgrader);
        self::assertStringContainsString('pg_extension_update_paths', $upgrader);
        self::assertStringContainsString('observeInstalledVersion', $upgrader);
        self::assertStringContainsString('server_version_num', $upgrader);

        $policy = (string) file_get_contents(
            $this->root . '/src/Database/TimescaleDbExtensionUpgradePolicy.php'
        );
        self::assertStringContainsString('SUPPORTED_POSTGRES_MAJOR = 17', $policy);
        self::assertStringContainsString('SUPPORTED_TIMESCALE_LINE', $policy);
        self::assertStringContainsString('outside the supported', $policy);

        $diagnostics = (string) file_get_contents(
            $this->root . '/src/Database/TimescaleDbExtensionUpgradeDiagnostics.php'
        );
        self::assertStringContainsString('outcome of ALTER', $diagnostics);
        self::assertStringContainsString('no rollback is assumed', $diagnostics);
        self::assertStringContainsString('Observed installed extension version after failure', $diagnostics);
    }

    public function testComposeAcceptanceCoversRealUpgradeAndNegativePaths(): void
    {
        $script = (string) file_get_contents(
            $this->root . '/tests/Acceptance/run-compose-upgrade.sh'
        );
        foreach ([
            'ghcr.io/mirivlad/mirvmon:0.11.0@sha256:a455b7434a53c833dec3440025eac1e9d181ec8d2dee64abd904bf72203295fa',
            'timescale/timescaledb:2.28.3-pg17@sha256:9372c578c11ea83c56e4a8f7af6ec4156646722d270f5ade79559ccb101161a9',
            'timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135',
            'up -d --wait',
            'up -d --force-recreate --wait',
            'Updated TimescaleDB extension 2.28.3 -> 2.28.5.',
            'SELECT extversion FROM pg_extension',
            'TIMESCALEDB_UPGRADE_LOCK_TIMEOUT_MS=1000',
            'app_limited',
            'no supported TimescaleDB extension update path from 2.28.3 to 2.28.5',
            'no migration table after lock timeout',
            'two concurrent app containers wait on ALTER EXTENSION',
            'APP_KEY decrypts preserved notification secrets',
            'fresh install extension version',
            'repeated redeploy extension version',
        ] as $needle) {
            self::assertStringContainsString($needle, $script, $needle);
        }
        self::assertStringNotContainsString('ALTER EXTENSION timescaledb UPDATE', $script);
        self::assertFileExists(
            $this->root . '/tests/Acceptance/fixtures/v0.11.0-compose.yml'
        );
    }

    public function testCiRunsComposeAcceptanceAlongsideExistingDatabaseAcceptance(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');

        self::assertStringContainsString('run: tests/Acceptance/run-db-upgrade.sh', $ci);
        self::assertStringContainsString('run: tests/Acceptance/run-compose-upgrade.sh', $ci);
        self::assertStringContainsString('MIRVMON_IMAGE: mirvmon:test', $ci);
    }

    public function testDocumentationDescribesAutomaticComposeUpgradeAndExternalRecovery(): void
    {
        $dockerReadme = (string) file_get_contents($this->root . '/docker/README.md');
        self::assertStringContainsString('separate fresh database session', $dockerReadme);
        self::assertStringContainsString('fails closed', $dockerReadme);
        self::assertStringContainsString('external PostgreSQL/TimescaleDB', $dockerReadme);
        self::assertStringContainsString('PostgreSQL 17 with TimescaleDB 2.28.x', $dockerReadme);
        self::assertStringContainsString('pre-upgrade backup', $dockerReadme);
        self::assertStringContainsString(
            'extension downgrades in place are not supported',
            $dockerReadme
        );
        self::assertStringNotContainsString(
            'run `ALTER EXTENSION timescaledb UPDATE;` in the database,',
            $dockerReadme
        );

        $install = (string) file_get_contents($this->root . '/INSTALL.md');
        self::assertStringContainsString('автоматически проверяет установленную версию', $install);
        self::assertStringContainsString('внешней PostgreSQL/TimescaleDB', $install);
        self::assertStringContainsString('PostgreSQL 17 + TimescaleDB 2.28.x', $install);
        self::assertStringContainsString('in-place downgrade', $install);

        $security = (string) file_get_contents($this->root . '/docs/docker-image-security.md');
        self::assertStringContainsString('run-compose-upgrade.sh', $security);
        self::assertStringContainsString('отдельной свежей сессии', $security);
        self::assertStringContainsString('run-db-upgrade.sh', $security);
    }
}
