<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Database\ConnectionFactory;
use App\Database\Migrator;
use App\Domain\Metrics\MetricsEnvelope;
use App\Repositories\AgentUpdateRepository;
use App\Repositories\NotificationOutboxRepository;
use App\Services\AgentVersionService;
use App\Services\MetricsIngestionService;
use App\Services\StorageHealthService;
use App\Services\ThresholdEvaluator;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class StorageHealthIngestionTest extends TestCase
{
    private static ?PDO $pdo = null;
    private int $serverId;
    private string $token;
    private MetricsIngestionService $ingestion;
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
        $this->now = new DateTimeImmutable();
        $server = self::$pdo?->query(
            "INSERT INTO servers (name, agent_capabilities)
             VALUES ('storage-ingestion-server', '[]'::jsonb) RETURNING id"
        );
        $this->serverId = (int) $server?->fetchColumn();
        $this->token = str_repeat('s', 64);
        self::$pdo?->prepare(
            'INSERT INTO agent_tokens (server_id, token_hash)
             VALUES (:server_id, :token_hash)'
        )->execute([
            'server_id' => $this->serverId,
            'token_hash' => hash('sha256', $this->token),
        ]);
        self::$pdo?->exec(
            "UPDATE notification_settings
             SET telegram_enabled = TRUE, telegram_chat_id = '123'"
        );
        $this->ingestion = new MetricsIngestionService(
            self::$pdo,
            new ThresholdEvaluator(),
            new NotificationOutboxRepository(self::$pdo),
            new AgentUpdateRepository(self::$pdo),
            new AgentVersionService()
        );
    }

    protected function tearDown(): void
    {
        if (self::$pdo?->inTransaction()) {
            self::$pdo->rollBack();
        }
    }

    public function testHealthySnapshotIsStoredIdempotentlyWithoutAlerts(): void
    {
        $health = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $envelope = $this->envelope(
            '60000000-0000-4000-8000-000000000001',
            $this->sampleTime(-60),
            $health
        );

        $this->ingestion->ingest($envelope);
        $duplicate = $this->ingestion->ingest($envelope);

        self::assertTrue($duplicate->duplicate);
        self::assertSame(1, $this->tableCount('storage_health_samples'));
        self::assertSame(1, $this->tableCount('storage_health_current'));
        self::assertSame(0, $this->tableCount('alerts'));
        self::assertSame(0, $this->tableCount('notification_outbox'));
        $current = (new StorageHealthService(self::$pdo))->current($this->serverId);
        self::assertIsArray($current);
        self::assertTrue($current['reported']);
        self::assertSame('ok', $current['status']);
        self::assertSame('healthy', $current['smart']['devices'][0]['status']);
    }

    public function testDegradedAndFailedStorageAlertsEscalateAndRecoverOnlyOnExplicitHealthy(): void
    {
        $degradedArray = $this->arrayItem('md0', 'degraded', [
            'devices_total' => 2,
            'devices_active' => 1,
            'devices_failed' => 1,
            'sync_action' => 'recovery',
            'sync_progress' => 42.5,
        ]);
        $degradedDevice = $this->deviceItem('sda', 'degraded', 'smart_attributes_warning', [
            'temperature_c' => 42,
            'smart_status_passed' => true,
            'reallocated_sectors' => 12,
            'pending_sectors' => 2,
        ]);
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000010',
            $this->sampleTime(-300),
            $this->health('degraded', [$degradedArray], [$degradedDevice])
        ));

        self::assertSame(2, $this->tableCount('alerts'));
        self::assertSame(2, $this->tableCount('notification_outbox'));
        self::assertSame(
            ['array:md0', 'warning'],
            self::$pdo?->query(
                "SELECT subject, severity FROM alerts WHERE kind = 'storage' AND subject = 'array:md0'"
            )->fetch(PDO::FETCH_NUM)
        );
        self::assertSame(
            ['device:sda', 'warning'],
            self::$pdo?->query(
                "SELECT subject, severity FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
            )->fetch(PDO::FETCH_NUM)
        );
        $payload = json_decode((string) self::$pdo?->query(
            "SELECT payload FROM notification_outbox
             WHERE event_type = 'storage_triggered'
               AND payload->>'target' = 'device'
             ORDER BY id LIMIT 1"
        )->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('device', $payload['target']);
        self::assertSame('sda', $payload['name']);
        self::assertSame('degraded', $payload['health']);
        self::assertSame(12, $payload['details']['reallocated_sectors']);

        $failedArray = $this->arrayItem('md0', 'failed', [
            'state' => 'inactive',
            'devices_total' => 2,
            'devices_active' => 0,
            'devices_failed' => 2,
        ]);
        $failedDevice = $this->deviceItem('sda', 'failed', 'smart_status_failed', [
            'smart_status_passed' => false,
            'reallocated_sectors' => 12,
        ]);
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000011',
            $this->sampleTime(-180),
            $this->health('failed', [$failedArray], [$failedDevice])
        ));

        self::assertSame(2, $this->tableCount('alerts'));
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND severity = 'critical' AND resolved = FALSE"
        )->fetchColumn());
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox WHERE event_type = 'storage_escalated'"
        )->fetchColumn());

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000012',
            $this->sampleTime(-60),
            $this->health(
                'no_access',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'no_access', 'permission_denied')]
            )
        ));

        self::assertSame(
            ['false', 'false'],
            self::$pdo?->query(
                "SELECT
                    (SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'array:md0'),
                    (SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda')"
            )->fetch(PDO::FETCH_NUM)
        );
        self::assertSame(0, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox WHERE event_type = 'storage_recovered'"
        )->fetchColumn());
        $current = (new StorageHealthService(self::$pdo))->current($this->serverId);
        self::assertSame('no_access', $current['status']);
        self::assertSame('no_access', $current['smart']['devices'][0]['status']);

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000013',
            $this->sampleTime(0),
            $this->health(
                'ok',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'healthy')]
            )
        ));

        self::assertSame(0, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND resolved = FALSE"
        )->fetchColumn());
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox WHERE event_type = 'storage_recovered'"
        )->fetchColumn());
        self::assertSame(6, $this->tableCount('notification_outbox'));
        self::assertSame(4, $this->tableCount('storage_health_samples'));
    }

    public function testOutOfOrderSnapshotAddsHistoryButDoesNotRegressCurrentState(): void
    {
        $degraded = $this->health(
            'degraded',
            [$this->arrayItem('md0', 'degraded', [
                'devices_total' => 2, 'devices_active' => 1, 'devices_failed' => 1,
            ])],
            [$this->deviceItem('sda', 'healthy')]
        );
        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000020',
            $this->sampleTime(-120),
            $degraded
        ));
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000021',
            $this->sampleTime(-300),
            $healthy
        ));

        self::assertSame(2, $this->tableCount('storage_health_samples'));
        self::assertSame(1, $this->tableCount('storage_health_current'));
        self::assertSame('degraded', (new StorageHealthService(self::$pdo))->current($this->serverId)['status']);
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage'"
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('notification_outbox'));
    }

    public function testOldAgentAndMissingAccessAreNotHealthy(): void
    {
        $service = new StorageHealthService(self::$pdo);
        $old = $service->current($this->serverId);
        self::assertIsArray($old);
        self::assertFalse($old['reported']);
        self::assertSame('unsupported', $old['status']);
        self::assertSame('agent_unsupported', $old['reason']);
        self::assertSame('unsupported', $old['md_raid']['status']);
        self::assertSame('unsupported', $old['smart']['status']);

        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000030',
            $this->now->modify('-120 seconds'),
            $this->token,
            ['cpu_load' => 10],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            []
        ));
        self::assertSame(0, $this->tableCount('storage_health_current'));

        self::$pdo?->prepare(
            "UPDATE servers SET agent_capabilities = '[\"storage_health_v1\"]'::jsonb WHERE id = :id"
        )->execute(['id' => $this->serverId]);
        $awaiting = $service->current($this->serverId);
        self::assertSame('unknown', $awaiting['status']);
        self::assertSame('awaiting_data', $awaiting['reason']);

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000031',
            $this->sampleTime(-10),
            $this->health(
                'no_access',
                [],
                [$this->deviceItem('sda', 'no_access', 'permission_denied')],
                ['md' => ['status' => 'no_access', 'reason' => 'permission_denied', 'arrays' => []]]
            )
        ));
        $current = $service->current($this->serverId);
        self::assertTrue($current['reported']);
        self::assertSame('no_access', $current['status']);
        self::assertSame('no_access', $current['smart']['devices'][0]['status']);
        self::assertSame(0, $this->tableCount('alerts'));
    }

    public function testHistoryReturnsCompactBoundedSnapshots(): void
    {
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000040',
            $this->sampleTime(-120),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'degraded', [
                    'devices_total' => 2,
                    'devices_active' => 1,
                    'devices_failed' => 1,
                    'sync_action' => 'recovery',
                    'sync_progress' => 42.5,
                ])],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning')]
            )
        ));
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000041',
            $this->sampleTime(-60),
            $this->health(
                'ok',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'healthy')]
            )
        ));

        $history = (new StorageHealthService(self::$pdo))->history(
            $this->serverId,
            $this->now->modify('-1 hour'),
            $this->now->modify('+1 hour'),
            10
        );
        self::assertCount(2, $history['items']);
        self::assertSame('ok', $history['items'][0]['status']);
        self::assertSame('degraded', $history['items'][1]['status']);
        self::assertSame(['md0 (degraded)'], $history['items'][1]['md_raid']['degraded']);
        self::assertSame([
            ['name' => 'md0', 'action' => 'recovery', 'progress' => 42.5],
        ], $history['items'][1]['md_raid']['syncing']);
        self::assertSame([
            ['device' => 'sda', 'status' => 'degraded'],
        ], $history['items'][1]['smart']['problems']);

        $limited = (new StorageHealthService(self::$pdo))->history(
            $this->serverId,
            $this->now->modify('-1 hour'),
            $this->now->modify('+1 hour'),
            1
        );
        self::assertCount(1, $limited['items']);
        self::assertSame('ok', $limited['items'][0]['status']);
    }

    public function testStaleRecoveryIsIgnoredUntilFreshHealthySnapshotArrives(): void
    {
        $degraded = $this->health(
            'degraded',
            [$this->arrayItem('md0', 'degraded', [
                'devices_total' => 2,
                'devices_active' => 1,
                'devices_failed' => 1,
            ])],
            [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000070',
            $this->sampleTime(-4200),
            $degraded
        ));
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND resolved = FALSE"
        )->fetchColumn());
        $oldFailure = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($oldFailure['fresh']);
        self::assertSame('stale', $oldFailure['freshness']);
        self::assertSame('unknown', $oldFailure['status']);
        self::assertSame('degraded', $oldFailure['last_known']['status']);
        self::assertSame([], $oldFailure['smart']['devices']);

        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        // Newer than the failure but older than the freshness threshold: history/current
        // may update, yet it must not be accepted as a reliable recovery.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000071',
            $this->sampleTime(-3600),
            $healthy
        ));
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND resolved = FALSE"
        )->fetchColumn());
        self::assertSame(0, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox WHERE event_type = 'storage_recovered'"
        )->fetchColumn());
        $stale = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertFalse($stale['fresh']);
        self::assertSame('stale', $stale['freshness']);
        self::assertSame('unknown', $stale['status']);
        self::assertSame('ok', $stale['last_known']['status']);

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000072',
            $this->sampleTime(-10),
            $healthy
        ));
        self::assertSame(0, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND resolved = FALSE"
        )->fetchColumn());
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox WHERE event_type = 'storage_recovered'"
        )->fetchColumn());
        $fresh = (new StorageHealthService(self::$pdo))->current($this->serverId, $this->now);
        self::assertTrue($fresh['fresh']);
        self::assertSame('ok', $fresh['status']);
    }

    public function testIncompleteUnknownOrPartialSnapshotsDoNotResolveActiveAlerts(): void
    {
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000090',
            $this->sampleTime(-60),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning')]
            )
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());

        $unknown = $this->health(
            'unknown',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'unknown', 'smart_status_missing')]
        );
        $unknown['smart']['status'] = 'partial';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000091',
            $this->sampleTime(-30),
            $unknown
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());

        $partial = $this->health(
            'partial',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $partial['smart']['status'] = 'partial';
        $partial['smart']['reason'] = 'limit_reached';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000093',
            $this->sampleTime(-10),
            $partial
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000092',
            $this->sampleTime(-5),
            $this->health(
                'ok',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'healthy')]
            )
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());
    }

    public function testMissingCurrentSnapshotKeepsActiveAlertAndHistory(): void
    {
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000100',
            $this->sampleTime(-60),
            $this->health(
                'failed',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'failed', 'smart_status_failed')]
            )
        ));
        self::$pdo?->exec('DELETE FROM storage_health_current WHERE server_id = ' . $this->serverId);

        $current = (new StorageHealthService(self::$pdo))->current($this->serverId);
        self::assertFalse($current['reported']);
        self::assertFalse($current['fresh']);
        self::assertSame('awaiting_data', $current['freshness']);
        self::assertSame('unknown', $current['status']);
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('storage_health_samples'));

        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000101',
            $this->sampleTime(-5),
            $this->health(
                'ok',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'healthy')]
            )
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());
    }

    public function testDelayedSameEpochStorageBehindHostReportIsCurrent(): void
    {
        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000230',
            $this->sampleTime(-120),
            $healthy
        ));
        self::assertSame(
            '60000000-0000-4000-8000-000000000230',
            (string) self::$pdo?->query(
                'SELECT storage_identity_changed_sample_id FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn()
        );
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000231',
            new DateTimeImmutable($this->sampleTime(-5)),
            $this->token,
            ['cpu.load_1' => 1.0],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            ['storage_health_v1'],
            [],
            null
        ));
        $failed = $this->health(
            'failed',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'failed', 'smart_status_failed')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000232',
            $this->sampleTime(-10),
            $failed
        ));
        self::assertSame(2, $this->tableCount('storage_health_samples'));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(
            ['device:sda', 'critical'],
            self::$pdo?->query(
                "SELECT subject, severity FROM alerts
                 WHERE kind = 'storage' AND resolved = FALSE"
            )->fetch(PDO::FETCH_NUM)
        );

        // Older same-epoch storage still cannot roll current state back.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000233',
            $this->sampleTime(-30),
            $healthy
        ));
        self::assertSame(3, $this->tableCount('storage_health_samples'));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('alerts'));

        // A delayed conflicting identity is history-only and cannot replace
        // capabilities or the current same-epoch snapshot.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000234',
            new DateTimeImmutable($this->sampleTime(-8)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            $healthy
        ));
        self::assertSame(4, $this->tableCount('storage_health_samples'));
        self::assertSame('0.11.0', (string) self::$pdo?->query(
            'SELECT agent_version FROM servers WHERE id = ' . $this->serverId
        )->fetchColumn());
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('alerts'));

        // Same version/artifact but conflicting capability identity also stays
        // history-only.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000235',
            new DateTimeImmutable($this->sampleTime(-7)),
            $this->token,
            [],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            ['storage_health_v1', 'self_update_v1'],
            [],
            $healthy
        ));
        self::assertSame(5, $this->tableCount('storage_health_samples'));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(
            ['storage_health_v1'],
            json_decode((string) self::$pdo?->query(
                'SELECT agent_capabilities FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn(), true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertSame(1, $this->tableCount('alerts'));
    }

    public function testDelayedStorageTimestampTieUsesStorageOrder(): void
    {
        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $failed = $this->health(
            'failed',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'failed', 'smart_status_failed')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000220',
            $this->sampleTime(-120),
            $healthy
        ));
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000230',
            new DateTimeImmutable($this->sampleTime(-5)),
            $this->token,
            ['cpu.load_1' => 1.0],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            ['storage_health_v1'],
            [],
            null
        ));
        // Same timestamp as the newer host report but a lower sample id:
        // identity ordering rejects the metadata, storage ordering still
        // accepts the newer same-epoch snapshot.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000229',
            $this->sampleTime(-5),
            $failed
        ));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('alerts'));

        // Same-epoch tie against current storage with a lower sample id is a
        // delayed rollback and must not overwrite current/alerts.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000228',
            $this->sampleTime(-5),
            $healthy
        ));
        self::assertSame(3, $this->tableCount('storage_health_samples'));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('alerts'));
    }

    public function testDelayedStorageRejectsPreTransitionIdentity(): void
    {
        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $failed = $this->health(
            'failed',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'failed', 'smart_status_failed')]
        );
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000260',
            $this->sampleTime(-180),
            $healthy
        ));
        // New identity transition at -60s without a storage snapshot.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000261',
            new DateTimeImmutable($this->sampleTime(-60)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            null
        ));
        // Matching new identity, but tuple and timestamp before transition.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000239',
            new DateTimeImmutable($this->sampleTime(-60)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            $failed
        ));
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000240',
            new DateTimeImmutable($this->sampleTime(-90)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            $failed
        ));
        // Conflicting older identity is history-only as well.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000241',
            new DateTimeImmutable($this->sampleTime(-70)),
            $this->token,
            [],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            ['storage_health_v1'],
            [],
            $failed
        ));
        self::assertSame(4, $this->tableCount('storage_health_samples'));
        self::assertSame('ok', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(0, $this->tableCount('alerts'));
        self::assertSame('0.12.0', (string) self::$pdo?->query(
            'SELECT agent_version FROM servers WHERE id = ' . $this->serverId
        )->fetchColumn());

        // Same timestamp as transition but a higher sample id is post-transition.
        $this->ingestion->ingest(new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000262',
            new DateTimeImmutable($this->sampleTime(-60)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            $failed
        ));
        self::assertSame('failed', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('alerts'));
    }

    public function testOutOfOrderIdentityReportDoesNotOverwriteCapabilities(): void
    {
        $healthy = $this->health(
            'ok',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $newer = new MetricsEnvelope(
            2,
            '60000000-0000-4000-8000-000000000110',
            new DateTimeImmutable($this->sampleTime(-60)),
            $this->token,
            [],
            [],
            null,
            '0.12.0',
            'Debian 13',
            'linux-amd64',
            ['self_update_v1', 'storage_health_v1'],
            [],
            $healthy
        );
        $this->ingestion->ingest($newer);
        $epochBefore = (int) self::$pdo?->query(
            'SELECT storage_identity_epoch FROM servers WHERE id = ' . $this->serverId
        )->fetchColumn();
        self::assertSame(
            ['0.12.0', ['self_update_v1', 'storage_health_v1']],
            (function (): array {
                $row = self::$pdo?->query(
                    'SELECT agent_version, agent_capabilities
                     FROM servers WHERE id = ' . $this->serverId
                )->fetch(PDO::FETCH_NUM);
                return [(string) $row[0], json_decode((string) $row[1], true, 512, JSON_THROW_ON_ERROR)];
            })()
        );

        $older = $this->envelope(
            '60000000-0000-4000-8000-000000000111',
            $this->sampleTime(-300),
            $this->health(
                'failed',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'failed', 'smart_status_failed')]
            )
        );
        $this->ingestion->ingest($older);
        self::assertSame(
            $epochBefore,
            (int) self::$pdo?->query(
                'SELECT storage_identity_epoch FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn()
        );
        $serverRow = self::$pdo?->query(
            'SELECT agent_version, agent_capabilities
             FROM servers WHERE id = ' . $this->serverId
        )->fetch(PDO::FETCH_NUM);
        self::assertSame('0.12.0', (string) $serverRow[0]);
        self::assertSame(
            ['self_update_v1', 'storage_health_v1'],
            json_decode((string) $serverRow[1], true, 512, JSON_THROW_ON_ERROR)
        );
        // The delayed envelope still keeps its history sample but cannot
        // regress the newer current state or open alerts.
        self::assertSame(0, $this->tableCount('alerts'));
        self::assertSame('ok', (string) self::$pdo?->query(
            "SELECT health->>'status' FROM storage_health_current WHERE server_id = " . $this->serverId
        )->fetchColumn());
        self::assertSame(1, $this->tableCount('storage_health_current'));
        self::assertSame(2, $this->tableCount('storage_health_samples'));
    }

    public function testSubsystemCompletenessIsEvaluatedIndependently(): void
    {
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000180',
            $this->sampleTime(-60),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'degraded')],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning')]
            )
        ));
        $partialArray = $this->health(
            'partial',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy')]
        );
        $partialArray['md_raid']['status'] = 'partial';
        $partialArray['md_raid']['reason'] = 'limit_reached';
        $partialArray['smart']['status'] = 'ok';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000181',
            $this->sampleTime(-30),
            $partialArray
        ));
        self::assertSame(
            ['array:md0' => 'false', 'device:sda' => 'true'],
            self::$pdo?->query(
                "SELECT subject, resolved::text
                 FROM alerts
                 WHERE kind = 'storage'
                 ORDER BY subject"
            )->fetchAll(PDO::FETCH_KEY_PAIR)
        );

        $partialSmart = $this->health(
            'partial',
            [$this->arrayItem('md0', 'healthy')],
            [$this->deviceItem('sda', 'healthy'), $this->deviceItem('sdb', 'unknown', 'budget_exhausted')]
        );
        $partialSmart['md_raid']['status'] = 'ok';
        $partialSmart['smart']['status'] = 'partial';
        $partialSmart['smart']['reason'] = 'budget_exhausted';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000182',
            $this->sampleTime(-10),
            $partialSmart
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'array:md0'"
        )->fetchColumn());
    }

    public function testPartialSmartWithDegradedRaidDoesNotRecover(): void
    {
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000190',
            $this->sampleTime(-60),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'healthy')],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning')]
            )
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());
        $report = $this->health(
            'degraded',
            [$this->arrayItem('md0', 'degraded', [
                'devices_total' => 2,
                'devices_active' => 1,
                'devices_failed' => 1,
            ])],
            [
                $this->deviceItem('sda', 'healthy'),
                $this->deviceItem('sdb', 'unknown', 'budget_exhausted'),
            ]
        );
        $report['smart']['status'] = 'partial';
        $report['smart']['reason'] = 'budget_exhausted';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000191',
            $this->sampleTime(-10),
            $report
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());

        $complete = $this->health(
            'degraded',
            [$this->arrayItem('md0', 'degraded', [
                'devices_total' => 2,
                'devices_active' => 1,
                'devices_failed' => 1,
            ])],
            [$this->deviceItem('sda', 'healthy'), $this->deviceItem('sdb', 'healthy')]
        );
        $complete['smart']['status'] = 'ok';
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000192',
            $this->sampleTime(-5),
            $complete
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:sda'"
        )->fetchColumn());
    }

    public function testStableIdentityTracksRenameReplacementAndDisappearance(): void
    {
        $diskA = str_repeat('a', 32);
        $diskB = str_repeat('b', 32);
        $arrayA = str_repeat('c', 32);
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000080',
            $this->sampleTime(-120),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'degraded', [
                    'id' => $arrayA,
                    'devices_total' => 2,
                    'devices_active' => 1,
                    'devices_failed' => 1,
                ])],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning', ['id' => $diskA])]
            )
        ));
        self::assertSame(2, (int) self::$pdo?->query(
            "SELECT count(*) FROM alerts WHERE kind = 'storage' AND resolved = FALSE"
        )->fetchColumn());
        self::assertSame('array:' . $arrayA, (string) self::$pdo?->query(
            "SELECT subject FROM alerts WHERE kind = 'storage' AND subject LIKE 'array:%'"
        )->fetchColumn());
        self::assertSame('device:' . $diskA, (string) self::$pdo?->query(
            "SELECT subject FROM alerts WHERE kind = 'storage' AND subject LIKE 'device:%'"
        )->fetchColumn());

        // A different physical disk appears at the same /dev/sda path while the
        // array recovered. The old disk alert must not be falsely resolved.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000081',
            $this->sampleTime(-60),
            $this->health(
                'ok',
                [$this->arrayItem('md1', 'healthy', ['id' => $arrayA])],
                [$this->deviceItem('sda', 'healthy', '', ['id' => $diskB])]
            )
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'array:" . $arrayA . "'"
        )->fetchColumn());
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:" . $diskA . "'"
        )->fetchColumn());

        // The same physical disk returns under another kernel name; its stable
        // identity now matches and the alarm is explicitly recovered.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000082',
            $this->sampleTime(-30),
            $this->health(
                'ok',
                [$this->arrayItem('md0', 'healthy', ['id' => $arrayA])],
                [$this->deviceItem('sdb', 'healthy', '', ['id' => $diskA])]
            )
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:" . $diskA . "'"
        )->fetchColumn());

        // Failure on another disk followed by its disappearance keeps the alarm
        // active until reliable healthy telemetry for the same identity arrives.
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000083',
            $this->sampleTime(-20),
            $this->health(
                'degraded',
                [$this->arrayItem('md0', 'healthy', ['id' => $arrayA])],
                [$this->deviceItem('sda', 'degraded', 'smart_attributes_warning', ['id' => $diskB])]
            )
        ));
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000084',
            $this->sampleTime(-10),
            $this->health(
                'ok',
                [$this->arrayItem('md1', 'healthy', ['id' => $arrayA])],
                [$this->deviceItem('sdb', 'healthy', '', ['id' => $diskA])]
            )
        ));
        self::assertSame('false', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:" . $diskB . "'"
        )->fetchColumn());
        $this->ingestion->ingest($this->envelope(
            '60000000-0000-4000-8000-000000000085',
            $this->sampleTime(-5),
            $this->health(
                'ok',
                [$this->arrayItem('md1', 'healthy', ['id' => $arrayA])],
                [$this->deviceItem('sda', 'healthy', '', ['id' => $diskB])]
            )
        ));
        self::assertSame('true', (string) self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'storage' AND subject = 'device:" . $diskB . "'"
        )->fetchColumn());
    }

    /** @param list<array<string, mixed>> $arrays
     *  @param list<array<string, mixed>> $devices
     *  @param array<string, mixed> $overrides */
    private function health(
        string $status,
        array $arrays,
        array $devices,
        array $overrides = []
    ): array {
        $health = [
            'status' => $status,
            'md_raid' => [
                'status' => $status === 'ok' ? 'ok' : ($status === 'no_access' ? 'no_access' : $status),
                'reason' => $status === 'no_access' ? 'permission_denied' : '',
                'arrays' => $arrays,
            ],
            'smart' => [
                'status' => $status === 'ok' ? 'ok' : ($status === 'no_access' ? 'no_access' : $status),
                'reason' => $status === 'no_access' ? 'permission_denied' : '',
                'devices' => $devices,
            ],
        ];
        foreach ($overrides as $key => $value) {
            $health[$key] = $value;
        }
        return $health;
    }

    /** @param array<string, mixed> $overrides
     *  @return array<string, mixed> */
    private function arrayItem(string $name, string $health, array $overrides = []): array
    {
        return array_replace([
            'name' => $name,
            'id' => '',
            'level' => 'raid1',
            'state' => 'active',
            'health' => $health,
            'devices_total' => 2,
            'devices_active' => 2,
            'devices_failed' => 0,
            'devices_spare' => 0,
            'sync_action' => 'idle',
            'sync_progress' => null,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides
     *  @return array<string, mixed> */
    private function deviceItem(
        string $device,
        string $status,
        string $reason = '',
        array $overrides = []
    ): array {
        return array_replace([
            'device' => $device,
            'id' => '',
            'kind' => 'sata',
            'model' => 'Disk A',
            'status' => $status,
            'reason' => $reason,
            'temperature_c' => 35,
            'smart_status_passed' => $status !== 'failed',
            'reallocated_sectors' => 0,
            'pending_sectors' => 0,
            'uncorrectable_sectors' => 0,
            'nvme_media_errors' => null,
            'nvme_critical_warning' => null,
            'nvme_percentage_used' => null,
        ], $overrides);
    }

    private function envelope(
        string $sampleId,
        string $sampleTime,
        array $storageHealth
    ): MetricsEnvelope {
        return new MetricsEnvelope(
            2,
            $sampleId,
            new DateTimeImmutable($sampleTime),
            $this->token,
            [],
            [],
            null,
            '0.11.0',
            'Debian 13',
            'linux-amd64',
            ['storage_health_v1'],
            [],
            $storageHealth
        );
    }

    private function sampleTime(int $offsetSeconds): string
    {
        return $this->now->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds')
            ->format('Y-m-d\TH:i:s\Z');
    }

    private function tableCount(string $table): int
    {
        return (int) self::$pdo?->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
