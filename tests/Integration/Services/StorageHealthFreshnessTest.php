<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Database\ConnectionFactory;
use App\Database\Migrator;
use App\Services\StorageHealthService;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class StorageHealthFreshnessTest extends TestCase
{
    private static ?PDO $pdo = null;
    private int $serverId;
    private DateTimeImmutable $now;

    public static function setUpBeforeClass(): void
    {
        if (getenv('TEST_DB_HOST') === false) {
            self::markTestSkipped('Set TEST_DB_* to run the TimescaleDB integration suite.');
        }
        self::$pdo = ConnectionFactory::connect([
            'DB_HOST' => (string) getenv('TEST_DB_HOST'),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME' => (string) getenv('TEST_DB_NAME'),
            'DB_USERNAME' => (string) getenv('TEST_DB_USERNAME'),
            'DB_PASSWORD' => (string) getenv('TEST_DB_PASSWORD'),
            'DB_SSLMODE' => (string) (getenv('TEST_DB_SSLMODE') ?: 'disable'),
        ]);
        (new Migrator(self::$pdo, dirname(__DIR__, 3) . '/migrations'))->migrate();
    }

    protected function setUp(): void
    {
        self::$pdo?->beginTransaction();
        $this->now = new DateTimeImmutable('2027-01-02T12:00:00Z');
        $this->serverId = (int) self::$pdo?->query(
            "INSERT INTO servers (
                name, agent_capabilities, is_active, offline_timeout_seconds
             ) VALUES (
                'storage-freshness-server', '[\"storage_health_v1\"]'::jsonb, TRUE, 300
             ) RETURNING id"
        )->fetchColumn();
        self::$pdo?->prepare(
            'INSERT INTO agent_tokens (server_id, token_hash, last_used_at)
             VALUES (:server_id, :token_hash, :last_used_at)'
        )->execute([
            'server_id' => $this->serverId,
            'token_hash' => hash('sha256', str_repeat('f', 64)),
            'last_used_at' => $this->at(-10),
        ]);
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, storage_poll_interval_seconds)
             VALUES (:server_id, 300)'
        )->execute(['server_id' => $this->serverId]);
    }

    protected function tearDown(): void
    {
        if (self::$pdo?->inTransaction()) {
            self::$pdo->rollBack();
        }
    }

    public function testFreshHealthySnapshotIsReportedAsCurrent(): void
    {
        $this->storeSnapshot($this->at(-60), $this->health('ok'));

        $current = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);

        self::assertIsArray($current);
        self::assertTrue($current['reported']);
        self::assertTrue($current['fresh']);
        self::assertFalse($current['stale']);
        self::assertSame('fresh', $current['freshness']);
        self::assertSame('', $current['reason']);
        self::assertSame(900, $current['stale_after_seconds']);
        self::assertSame('ok', $current['status']);
        self::assertSame('', $current['md_raid']['arrays'][0]['id']);
        self::assertSame('md0', $current['md_raid']['arrays'][0]['name']);
        self::assertSame('sda', $current['smart']['devices'][0]['device']);
        self::assertNull($current['last_known']);

        $history = (new StorageHealthService(self::$pdo))->history(
            $this->serverId,
            $this->now->modify('-1 day'),
            $this->now,
            10
        );
        self::assertCount(1, $history['items']);
        self::assertSame('ok', $history['items'][0]['status']);
    }

    public function testStaleSnapshotBecomesUnknownWhileLastKnownAndHistoryRemain(): void
    {
        $this->storeSnapshot($this->at(-1000), $this->health('ok'));

        $current = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);

        self::assertTrue($current['reported']);
        self::assertFalse($current['fresh']);
        self::assertTrue($current['stale']);
        self::assertSame('stale', $current['freshness']);
        self::assertSame('stale_data', $current['reason']);
        self::assertSame('unknown', $current['status']);
        self::assertSame('unknown', $current['md_raid']['status']);
        self::assertSame([], $current['md_raid']['arrays']);
        self::assertSame('unknown', $current['smart']['status']);
        self::assertSame([], $current['smart']['devices']);
        self::assertSame('ok', $current['last_known']['status']);
        self::assertSame('md0', $current['last_known']['md_raid']['arrays'][0]['name']);
        self::assertSame('sda', $current['last_known']['smart']['devices'][0]['device']);
        self::assertSame(
            $this->now->modify('-1000 seconds')->getTimestamp(),
            (new DateTimeImmutable($current['last_known']['sample_time']))->getTimestamp()
        );

        $history = (new StorageHealthService(self::$pdo))->history(
            $this->serverId,
            $this->now->modify('-1 day'),
            $this->now,
            10
        );
        self::assertCount(1, $history['items']);
        self::assertSame('ok', $history['items'][0]['status']);
    }

    public function testFreshnessFollowsConfiguredInterval(): void
    {
        $this->storeSnapshot($this->at(-1000), $this->health('ok'));

        $current = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($current['fresh']);

        self::$pdo?->prepare(
            'UPDATE agent_configs SET storage_poll_interval_seconds = 600 WHERE server_id = :id'
        )->execute(['id' => $this->serverId]);
        $current = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($current['fresh']);
        self::assertSame(1800, $current['stale_after_seconds']);
        self::assertSame('ok', $current['status']);
    }

    public function testCapabilityLossIsUnsupportedNotHealthyAndRecoveryRequiresFreshSnapshot(): void
    {
        $this->storeSnapshot($this->at(-60), $this->health('ok'));

        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[\"self_update_v1\"]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        $current = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($current['reported']);
        self::assertFalse($current['fresh']);
        self::assertSame('unsupported', $current['freshness']);
        self::assertSame('unsupported', $current['status']);
        self::assertSame('agent_unsupported', $current['reason']);
        self::assertSame('ok', $current['last_known']['status']);
        self::assertSame([], $current['smart']['devices']);

        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[\"storage_health_v1\"]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        self::$pdo?->prepare(
            'UPDATE storage_health_current SET sample_time = :sample_time WHERE server_id = :id'
        )->execute(['sample_time' => $this->at(-1000), 'id' => $this->serverId]);
        $stale = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($stale['fresh']);
        self::assertSame('stale_data', $stale['reason']);
        self::assertSame('unknown', $stale['status']);

        $this->storeSnapshot($this->at(-5), $this->health('ok'));
        $recovered = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($recovered['fresh']);
        self::assertSame('fresh', $recovered['freshness']);
        self::assertSame('ok', $recovered['status']);
    }

    public function testCapabilityRegainWithoutNewReportDoesNotResurrectOldHealthy(): void
    {
        $this->storeSnapshot($this->at(-60), $this->health('ok'));
        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        $lost = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($lost['fresh']);
        self::assertSame('unsupported', $lost['freshness']);

        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[\"storage_health_v1\"]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        $regained = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($regained['reported']);
        self::assertFalse($regained['fresh']);
        self::assertTrue($regained['stale']);
        self::assertSame('capability_changed', $regained['reason']);
        self::assertSame('unknown', $regained['status']);
        self::assertSame('ok', $regained['last_known']['status']);

        $this->storeSnapshot($this->at(-5), $this->health('ok'));
        $recovered = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($recovered['fresh']);
        self::assertSame('ok', $recovered['status']);
    }

    public function testOfflineInactiveAndFutureSnapshotsAreNotCurrent(): void
    {
        $this->storeSnapshot($this->at(-30), $this->health('ok'));
        self::$pdo?->prepare(
            'UPDATE agent_tokens SET last_used_at = :last_used_at WHERE server_id = :id'
        )->execute(['last_used_at' => $this->at(-1000), 'id' => $this->serverId]);
        $offline = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($offline['fresh']);
        self::assertSame('stale', $offline['freshness']);
        self::assertSame('server_offline', $offline['reason']);
        self::assertSame('unknown', $offline['status']);

        self::$pdo?->prepare(
            'UPDATE agent_tokens SET last_used_at = :last_used_at WHERE server_id = :id'
        )->execute(['last_used_at' => $this->at(-10), 'id' => $this->serverId]);
        self::$pdo?->prepare(
            "INSERT INTO server_availability_state (server_id, state)
             VALUES (:id, 'offline')
             ON CONFLICT (server_id) DO UPDATE SET state = 'offline'"
        )->execute(['id' => $this->serverId]);
        $availabilityOffline = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertSame('server_offline', $availabilityOffline['reason']);
        self::assertSame('unknown', $availabilityOffline['status']);

        self::$pdo?->prepare(
            "UPDATE server_availability_state SET state = 'online' WHERE server_id = :id"
        )->execute(['id' => $this->serverId]);
        self::$pdo?->prepare(
            'UPDATE servers SET is_active = FALSE WHERE id = :id'
        )->execute(['id' => $this->serverId]);
        $inactive = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($inactive['fresh']);
        self::assertSame('server_inactive', $inactive['reason']);
        self::assertSame('unknown', $inactive['status']);

        self::$pdo?->prepare(
            'UPDATE servers SET is_active = TRUE WHERE id = :id'
        )->execute(['id' => $this->serverId]);
        self::$pdo?->prepare(
            'UPDATE storage_health_current SET sample_time = :sample_time WHERE server_id = :id'
        )->execute(['sample_time' => $this->at(1000), 'id' => $this->serverId]);
        $future = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($future['fresh']);
        self::assertSame('future_timestamp', $future['reason']);
        self::assertSame('unknown', $future['status']);
    }

    public function testAwaitingDataAndUnsupportedResponsesNeverLookFresh(): void
    {
        $service = new StorageHealthService(self::$pdo);
        $awaiting = $service->current($this->serverId, $this->now);
        self::assertFalse($awaiting['reported']);
        self::assertFalse($awaiting['fresh']);
        self::assertFalse($awaiting['stale']);
        self::assertSame('awaiting_data', $awaiting['freshness']);
        self::assertSame('unknown', $awaiting['status']);
        self::assertSame('awaiting_data', $awaiting['reason']);
        self::assertNull($awaiting['last_known']);

        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        $unsupported = $service->current($this->serverId, $this->now);
        self::assertSame('unsupported', $unsupported['freshness']);
        self::assertSame('unsupported', $unsupported['status']);
        self::assertSame('agent_unsupported', $unsupported['reason']);
    }

    private function at(int $seconds): string
    {
        return $this->now->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')
            ->format('Y-m-d H:i:s.uP');
    }

    private function storeSnapshot(string $sampleTime, array $health): void
    {
        $json = json_encode($health, JSON_THROW_ON_ERROR);
        $sampleId = '91000000-0000-4000-8000-' . sprintf('%012d', abs(crc32($sampleTime . $sampleTime)));
        self::$pdo?->prepare(
            'INSERT INTO storage_health_samples (server_id, sample_time, sample_id, health)
             VALUES (:id, :sample_time, :sample_id, CAST(:health AS jsonb))'
        )->execute([
            'id' => $this->serverId,
            'sample_time' => $sampleTime,
            'sample_id' => $sampleId,
            'health' => $json,
        ]);
        $epochStatement = self::$pdo?->prepare(
            'SELECT storage_identity_epoch FROM servers WHERE id = :id'
        );
        $epochStatement?->execute(['id' => $this->serverId]);
        $epoch = (int) $epochStatement?->fetchColumn();
        self::$pdo?->prepare(
            'INSERT INTO storage_health_current (server_id, sample_time, sample_id, health, agent_epoch)
             VALUES (:id, :sample_time, :sample_id, CAST(:health AS jsonb), :agent_epoch)
             ON CONFLICT (server_id) DO UPDATE SET
                sample_time = EXCLUDED.sample_time,
                sample_id = EXCLUDED.sample_id,
                health = EXCLUDED.health,
                agent_epoch = EXCLUDED.agent_epoch'
        )->execute([
            'id' => $this->serverId,
            'sample_time' => $sampleTime,
            'sample_id' => $sampleId,
            'health' => $json,
            'agent_epoch' => $epoch,
        ]);
    }

    /** @return array<string, mixed> */
    private function health(string $status): array
    {
        return [
            'status' => $status,
            'md_raid' => [
                'status' => $status === 'ok' ? 'ok' : 'degraded',
                'reason' => '',
                'arrays' => [[
                    'name' => 'md0',
                    'id' => '',
                    'level' => 'raid1',
                    'state' => 'active',
                    'health' => $status === 'ok' ? 'healthy' : 'degraded',
                    'devices_total' => 2,
                    'devices_active' => $status === 'ok' ? 2 : 1,
                    'devices_failed' => $status === 'ok' ? 0 : 1,
                    'devices_spare' => 0,
                    'sync_action' => 'idle',
                    'sync_progress' => null,
                ]],
            ],
            'smart' => [
                'status' => $status === 'ok' ? 'ok' : 'degraded',
                'reason' => '',
                'devices' => [[
                    'device' => 'sda',
                    'id' => '',
                    'kind' => 'sata',
                    'model' => 'Disk A',
                    'status' => $status === 'ok' ? 'healthy' : 'degraded',
                    'reason' => $status === 'ok' ? '' : 'smart_attributes_warning',
                    'temperature_c' => 35,
                    'smart_status_passed' => true,
                    'reallocated_sectors' => $status === 'ok' ? 0 : 12,
                    'pending_sectors' => 0,
                    'uncorrectable_sectors' => 0,
                    'nvme_media_errors' => null,
                    'nvme_critical_warning' => null,
                    'nvme_percentage_used' => null,
                ]],
            ],
        ];
    }
}
