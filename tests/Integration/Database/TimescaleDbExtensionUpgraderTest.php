<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use App\Database\ConnectionFactory;
use App\Database\TimescaleDbExtensionUpgrader;
use PDO;
use PHPUnit\Framework\TestCase;

final class TimescaleDbExtensionUpgraderTest extends TestCase
{
    /** @var array<string, string> */
    private array $environment;

    protected function setUp(): void
    {
        if (getenv('TEST_DB_HOST') === false) {
            self::markTestSkipped('Set TEST_DB_* to run the TimescaleDB integration suite.');
        }

        $this->environment = [
            'DB_HOST' => (string) getenv('TEST_DB_HOST'),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME' => (string) getenv('TEST_DB_NAME'),
            'DB_USERNAME' => (string) getenv('TEST_DB_USERNAME'),
            'DB_PASSWORD' => (string) getenv('TEST_DB_PASSWORD'),
            'DB_SSLMODE' => (string) (getenv('TEST_DB_SSLMODE') ?: 'disable'),
        ];
    }

    public function testCurrentTimescaleDbExtensionIsIdempotent(): void
    {
        $upgrader = $this->upgrader($this->environment);

        self::assertStringContainsString('already current', $upgrader->upgrade());
        self::assertStringContainsString('already current', $upgrader->upgrade());

        $version = ConnectionFactory::connect($this->environment)
            ->query("SELECT extversion FROM pg_extension WHERE extname = 'timescaledb'")
            ?->fetchColumn();
        self::assertSame('2.28.5', $version);
    }

    public function testDatabaseWithoutInstalledExtensionIsLeftToMigrations(): void
    {
        $admin = ConnectionFactory::connect($this->environment);
        $database = 'mirvmon_upgrade_fresh_' . bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE ' . $database . ' TEMPLATE template0');

        try {
            $freshEnvironment = $this->environment;
            $freshEnvironment['DB_NAME'] = $database;
            $message = $this->upgrader($freshEnvironment)->upgrade();

            self::assertStringContainsString('not installed yet', $message);
            self::assertStringContainsString('2.28.5', $message);

            $installed = ConnectionFactory::connect($freshEnvironment)
                ->query("SELECT count(*) FROM pg_extension WHERE extname = 'timescaledb'")
                ?->fetchColumn();
            self::assertSame('0', (string) $installed);
        } finally {
            $admin->exec('DROP DATABASE IF EXISTS ' . $database . ' WITH (FORCE)');
        }
    }

    /**
     * @param array<string, string> $environment
     */
    private function upgrader(array $environment): TimescaleDbExtensionUpgrader
    {
        return new TimescaleDbExtensionUpgrader(
            static fn (): PDO => ConnectionFactory::connect($environment)
        );
    }
}
