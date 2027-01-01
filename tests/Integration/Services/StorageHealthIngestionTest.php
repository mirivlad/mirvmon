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
