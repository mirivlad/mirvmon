<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Database\ConnectionFactory;
use App\Database\Migrator;
use App\Domain\Metrics\MetricsEnvelope;
use App\Repositories\AgentUpdateRepository;
use App\Repositories\NotificationOutboxRepository;
use App\Services\MetricsIngestionService;
use App\Services\AgentVersionService;
use App\Services\ThresholdEvaluator;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class MetricsIngestionServiceTest extends TestCase
{
    private static ?PDO $pdo = null;
    private int $serverId;
    private string $token;
    private MetricsIngestionService $ingestion;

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
        $server = self::$pdo?->query(
            "INSERT INTO servers (name) VALUES ('ingestion-server') RETURNING id"
        );
        $this->serverId = (int) $server?->fetchColumn();
        $this->token = str_repeat('b', 64);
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

    public function testDuplicateSampleCreatesOneHistoryRowAlertAndOutboxEvent(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds
                (server_id, metric_id, warning_threshold, critical_threshold)
             VALUES (:server_id, :metric_id, 70, 90)'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);
        $envelope = $this->envelope(
            '20000000-0000-4000-8000-000000000001',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 95]
        );

        $startedAt = hrtime(true);
        $accepted = $this->ingestion->ingest($envelope);
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
        $duplicate = $this->ingestion->ingest($envelope);

        self::assertFalse($accepted->duplicate);
        self::assertTrue($duplicate->duplicate);
        self::assertLessThan(500, $elapsedMilliseconds);
        self::assertSame(1, $this->tableCount('ingested_samples'));
        self::assertSame(1, $this->tableCount('metric_samples'));
        self::assertSame(1, $this->tableCount('current_metric_values'));
        self::assertSame(1, $this->tableCount('alerts'));
        self::assertSame(1, $this->tableCount('notification_outbox'));
        self::assertSame(
            ['critical', '95'],
            self::$pdo?->query(
                'SELECT severity, value::text FROM alerts'
            )->fetch(PDO::FETCH_NUM)
        );
        self::assertSame(
            '95',
            (string) self::$pdo?->query(
                'SELECT value FROM current_metric_values'
            )->fetchColumn()
        );
    }

    public function testMaintenanceKeepsMetricsAndAlertsButDefersDeliveryUntilProblemStillExists(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds
                (server_id, metric_id, warning_threshold, critical_threshold)
             VALUES (:server_id, :metric_id, 70, 90)'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);
        self::$pdo?->prepare(
            "INSERT INTO maintenance_windows (
                server_id, ends_at, reason, created_by
             ) VALUES (
                :server_id, CURRENT_TIMESTAMP + INTERVAL '1 hour',
                'Deploy', 'operator'
             )"
        )->execute(['server_id' => $this->serverId]);

        $this->ingestion->ingest($this->envelope(
            '21000000-0000-4000-8000-000000000001',
            '2026-09-19T09:00:00Z',
            ['cpu_load' => 95]
        ));

        self::assertSame(1, $this->tableCount('metric_samples'));
        self::assertSame(1, $this->tableCount('alerts'));
        self::assertSame(0, $this->tableCount('notification_outbox'));
        self::assertSame(1, $this->tableCount('maintenance_notification_deferrals'));

        self::$pdo?->prepare(
            'UPDATE maintenance_windows
             SET ends_at = CURRENT_TIMESTAMP
             WHERE server_id = :server_id'
        )->execute(['server_id' => $this->serverId]);

        $this->ingestion->ingest($this->envelope(
            '21000000-0000-4000-8000-000000000002',
            '2026-09-19T09:01:00Z',
            ['cpu_load' => 94]
        ));

        self::assertSame(2, $this->tableCount('metric_samples'));
        self::assertSame(1, $this->tableCount('alerts'));
        self::assertSame(1, $this->tableCount('notification_outbox'));
        self::assertSame(0, $this->tableCount('maintenance_notification_deferrals'));

        $payload = self::$pdo?->query(
            'SELECT payload::text FROM notification_outbox ORDER BY id DESC LIMIT 1'
        )->fetchColumn();
        self::assertIsString($payload);
        $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['post_maintenance'] ?? false);
    }

    public function testRecoveryResolvesAlertAndQueuesOneRecovery(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds (
                server_id,
                metric_id,
                warning_threshold,
                critical_threshold,
                recovery_duration_seconds
             ) VALUES (:server_id, :metric_id, 70, 90, 0)'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000002',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 95]
        ));
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000003',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 20]
        ));

        self::assertSame(
            ['true', 2],
            self::$pdo?->query(
                'SELECT resolved::text, (SELECT count(*) FROM notification_outbox)
                 FROM alerts'
            )->fetch(PDO::FETCH_NUM)
        );
    }

    public function testRecoveryWaitsForACompleteWindowBelowTheThreshold(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds (
                server_id,
                metric_id,
                warning_threshold,
                critical_threshold,
                recovery_duration_seconds
             ) VALUES (:server_id, :metric_id, 70, 90, 300)'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);

        $samples = [
            ['2026-07-30T12:00:00Z', 95],
            ['2026-07-30T12:01:00Z', 20],
            ['2026-07-30T12:03:00Z', 20],
        ];
        foreach ($samples as $index => [$time, $value]) {
            $this->ingestion->ingest($this->envelope(
                sprintf('30000000-0000-4000-8000-00000000000%d', $index),
                $time,
                ['cpu_load' => $value]
            ));
        }

        // Four minutes below the threshold is short of the five-minute window.
        self::assertSame('false', (string) self::$pdo?->query(
            'SELECT resolved::text FROM alerts'
        )->fetchColumn());

        $this->ingestion->ingest($this->envelope(
            '30000000-0000-4000-8000-000000000009',
            '2026-07-30T12:07:00Z',
            ['cpu_load' => 20]
        ));

        self::assertSame('true', (string) self::$pdo?->query(
            'SELECT resolved::text FROM alerts'
        )->fetchColumn());
        self::assertSame(1, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox
             WHERE event_type = 'metric_recovered'"
        )->fetchColumn());
    }

    public function testAFlappingMetricDoesNotCloseTheAlert(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds (
                server_id,
                metric_id,
                warning_threshold,
                critical_threshold,
                recovery_duration_seconds
             ) VALUES (:server_id, :metric_id, 70, 90, 300)'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);

        $samples = [
            ['2026-07-30T12:00:00Z', 95],
            ['2026-07-30T12:02:00Z', 20],
            ['2026-07-30T12:04:00Z', 95],
            ['2026-07-30T12:06:00Z', 20],
            ['2026-07-30T12:08:00Z', 20],
        ];
        foreach ($samples as $index => [$time, $value]) {
            $this->ingestion->ingest($this->envelope(
                sprintf('40000000-0000-4000-8000-00000000000%d', $index),
                $time,
                ['cpu_load' => $value]
            ));
        }

        self::assertSame('false', (string) self::$pdo?->query(
            'SELECT resolved::text FROM alerts'
        )->fetchColumn());
        self::assertSame(0, (int) self::$pdo?->query(
            "SELECT count(*) FROM notification_outbox
             WHERE event_type = 'metric_recovered'"
        )->fetchColumn());
    }

    public function testOutOfOrderSampleAddsHistoryButDoesNotRegressCurrentState(): void
    {
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000004',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 50]
        ));
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000005',
            '2026-07-30T11:50:00Z',
            ['cpu_load' => 5]
        ));

        self::assertSame(2, $this->tableCount('metric_samples'));
        self::assertSame(
            '50',
            (string) self::$pdo?->query(
                'SELECT value FROM current_metric_values'
            )->fetchColumn()
        );
        self::assertStringStartsWith(
            '2026-07-30 11:59:00',
            (string) self::$pdo?->query(
                'SELECT last_metrics_at FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn()
        );
    }

    public function testServiceAlertsOnlyOnMonitoredStateTransitions(): void
    {
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["postgresql.service"]',
        ]);

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000006',
            '2026-07-30T11:57:00Z',
            ['cpu_load' => 10],
            [$this->service('running')]
        ));
        self::assertSame(0, $this->tableCount('alerts'));

        $stopped = $this->envelope(
            '20000000-0000-4000-8000-000000000007',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 11],
            [$this->service('stopped')]
        );
        $this->ingestion->ingest($stopped);
        $this->ingestion->ingest($stopped);
        self::assertSame(1, $this->tableCount('alerts'));
        self::assertSame(1, $this->tableCount('notification_outbox'));

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000008',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 12],
            [$this->service('running')]
        ));

        self::assertSame('true', self::$pdo?->query(
            "SELECT resolved::text FROM alerts WHERE kind = 'service'"
        )->fetchColumn());
        self::assertSame(2, $this->tableCount('notification_outbox'));
    }

    public function testOnDemandSocketActivationClosesExistingFalseAlertAndDoesNotDuplicate(): void
    {
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["backuphub-remote.service","backuphub-storage.service"]',
        ]);

        // Old agent reports cleanly exited services as stopped and creates alerts.
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000020',
            '2026-07-30T11:57:00Z',
            ['cpu_load' => 10],
            [
                $this->service('stopped', 'backuphub-remote.service'),
                $this->service('stopped', 'backuphub-storage.service'),
            ]
        ));
        self::assertSame(2, $this->tableCount('alerts'));
        self::assertSame(
            '2',
            (string) self::$pdo?->query(
                "SELECT count(*) FROM alerts WHERE kind = 'service' AND resolved = FALSE"
            )->fetchColumn()
        );

        $waiting = [
            $this->systemdService('backuphub-remote.service'),
            $this->systemdService('backuphub-storage.service'),
        ];
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000021',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 11],
            $waiting
        ));
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000022',
            '2026-07-30T11:58:30Z',
            ['cpu_load' => 11],
            $waiting
        ));

        self::assertSame(
            '0',
            (string) self::$pdo?->query(
                "SELECT count(*) FROM alerts WHERE kind = 'service' AND resolved = FALSE"
            )->fetchColumn()
        );
        self::assertSame(
            '2',
            (string) self::$pdo?->query(
                "SELECT count(*) FROM alerts WHERE kind = 'service' AND resolved = TRUE"
            )->fetchColumn()
        );
        $rows = self::$pdo?->query(
            "SELECT service_name, status, state_reason, unit_type, unit_result,
                    triggered_by::text, activators::text
             FROM service_status
             WHERE service_name IN ('backuphub-remote.service','backuphub-storage.service')
             ORDER BY service_name"
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('waiting', $row['status']);
            self::assertSame('waiting_socket', $row['state_reason']);
            self::assertSame('oneshot', $row['unit_type']);
            self::assertSame('success', $row['unit_result']);
            self::assertStringContainsString('.socket', (string) $row['triggered_by']);
            self::assertStringContainsString('"active_state": "active"', (string) $row['activators']);
        }
        self::assertSame(4, $this->tableCount('notification_outbox'));
    }

    public function testRealFailuresAndDisabledActivatorTransitionsAreClassified(): void
    {
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["backup.service"]',
        ]);

        $disabled = $this->envelope(
            '20000000-0000-4000-8000-000000000030',
            '2026-07-30T11:57:00Z',
            ['cpu_load' => 10],
            [$this->systemdService('backup.service', [
                'activators' => [$this->activator('backup.socket', 'inactive', 'loaded', 'disabled', 'dead')],
            ])]
        );
        $this->ingestion->ingest($disabled);
        self::assertSame(0, $this->tableCount('alerts'));
        self::assertSame(
            'disabled',
            self::$pdo?->query(
                "SELECT status FROM service_status WHERE service_name = 'backup.service'"
            )->fetchColumn()
        );

        $brokenActivator = $this->envelope(
            '20000000-0000-4000-8000-000000000031',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 11],
            [$this->systemdService('backup.service', [
                'activators' => [
                    $this->activator('backup.socket', 'active', 'loaded', 'enabled', 'listening'),
                    $this->activator('backup.timer', 'failed', 'loaded', 'enabled', 'failed'),
                ],
            ])]
        );
        $this->ingestion->ingest($brokenActivator);
        $row = self::$pdo?->query(
            "SELECT a.severity, a.resolved, s.status, s.state_reason
             FROM alerts a
             JOIN service_status s ON s.server_id = a.server_id AND s.service_name = a.subject
             WHERE a.kind = 'service' AND a.subject = 'backup.service'"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('critical', $row['severity']);
        self::assertFalse((bool) $row['resolved']);
        self::assertSame('stopped', $row['status']);
        self::assertSame('activator_failed', $row['state_reason']);

        $healthy = $this->envelope(
            '20000000-0000-4000-8000-000000000032',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 12],
            [$this->systemdService('backup.service')]
        );
        $this->ingestion->ingest($healthy);
        self::assertSame(
            'true',
            self::$pdo?->query(
                "SELECT resolved::text FROM alerts WHERE kind = 'service' AND subject = 'backup.service'"
            )->fetchColumn()
        );
        self::assertSame(
            'waiting_socket',
            self::$pdo?->query(
                "SELECT state_reason FROM service_status WHERE service_name = 'backup.service'"
            )->fetchColumn()
        );
    }

    public function testPreviousSchemaWithoutServiceMetadataColumnsStillIngestsServices(): void
    {
        self::$pdo?->exec('ALTER TABLE service_status DROP COLUMN state_reason');
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["postgresql.service"]',
        ]);

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000050',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 10],
            [$this->service('stopped')]
        ));

        self::assertSame(
            'stopped',
            self::$pdo?->query(
                "SELECT status FROM service_status WHERE service_name = 'postgresql.service'"
            )->fetchColumn()
        );
        self::assertSame(1, $this->tableCount('alerts'));
    }

    public function testSuccessfulOneshotWithNonZeroSuccessExitStatusDoesNotAlert(): void
    {
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["success-exit.service"]',
        ]);
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000060',
            '2026-07-30T11:57:00Z',
            ['cpu_load' => 10],
            [$this->systemdService('success-exit.service', [
                'unit_type' => 'oneshot',
                'result' => 'success',
                'exec_main_code' => '1',
                'exec_main_status' => '2',
                'triggered_by' => [],
                'activators' => [],
            ])]
        ));

        self::assertSame(0, $this->tableCount('alerts'));
        self::assertSame(
            'waiting',
            self::$pdo?->query(
                "SELECT status FROM service_status WHERE service_name = 'success-exit.service'"
            )->fetchColumn()
        );
        self::assertSame(
            'oneshot_completed',
            self::$pdo?->query(
                "SELECT state_reason FROM service_status WHERE service_name = 'success-exit.service'"
            )->fetchColumn()
        );
    }

    public function testLegacyUnknownServiceStatusRemainsWarningNotHealthy(): void
    {
        self::$pdo?->prepare(
            'INSERT INTO agent_configs (server_id, monitor_services)
             VALUES (:server_id, CAST(:services AS jsonb))'
        )->execute([
            'server_id' => $this->serverId,
            'services' => '["legacy.service"]',
        ]);
        $legacy = [
            'name' => 'legacy.service',
            'status' => 'unknown',
            'load_state' => '',
            'active_state' => '',
            'sub_state' => '',
        ];
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000040',
            '2026-07-30T11:58:00Z',
            ['cpu_load' => 10],
            [$legacy]
        ));
        self::assertSame(
            'warning',
            self::$pdo?->query(
                "SELECT severity FROM alerts WHERE kind = 'service' AND subject = 'legacy.service'"
            )->fetchColumn()
        );
        self::assertSame(
            'unknown',
            self::$pdo?->query(
                "SELECT status FROM service_status WHERE service_name = 'legacy.service'"
            )->fetchColumn()
        );
    }

    public function testProcessSnapshotIsStoredSeparatelyFromNumericMetrics(): void
    {
        $envelope = new MetricsEnvelope(
            2,
            '20000000-0000-4000-8000-000000000009',
            new DateTimeImmutable('2026-07-30T11:59:00Z'),
            $this->token,
            ['cpu_load' => 10],
            [],
            [
                'top_cpu' => [[
                    'pid' => 1,
                    'name' => 'init',
                    'command' => '/sbin/init',
                    'value' => 1.0,
                ]],
                'top_memory' => [],
            ],
            '2.0.0',
            null,
            'linux-amd64',
            ['self_update_v1']
        );

        $this->ingestion->ingest($envelope);

        self::assertSame(1, $this->tableCount('process_snapshots'));
        self::assertSame('2.0.0', (string) self::$pdo?->query(
            'SELECT agent_version FROM servers WHERE id = ' . $this->serverId
        )->fetchColumn());
        $identity = self::$pdo?->query(
            'SELECT agent_artifact, agent_capabilities::text
             FROM servers WHERE id = ' . $this->serverId
        )->fetch(PDO::FETCH_NUM);
        self::assertSame(['linux-amd64', '["self_update_v1"]'], $identity);
        self::assertSame(1, $this->tableCount('metric_samples'));
        self::assertStringContainsString(
            '"top_cpu"',
            (string) self::$pdo?->query(
                'SELECT processes::text FROM process_snapshots'
            )->fetchColumn()
        );
    }

    public function testOperatingSystemVersionIsPersistedWithoutClearingOldAgents(): void
    {
        $envelope = new MetricsEnvelope(
            2,
            '20000000-0000-4000-8000-000000000099',
            new DateTimeImmutable('2026-07-30T11:59:00Z'),
            $this->token,
            ['disk_read_sda' => 10.0],
            [],
            null,
            '2.0.0',
            'Windows Server 2008 R2 SP1 (build 7601)'
        );
        $this->ingestion->ingest($envelope);
        self::assertSame(
            'Windows Server 2008 R2 SP1 (build 7601)',
            (string) self::$pdo?->query(
                'SELECT os_version FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn()
        );
        self::assertSame(
            'B/s',
            (string) self::$pdo?->query(
                "SELECT unit FROM metric_names WHERE name = 'disk_read_sda'"
            )->fetchColumn()
        );

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000100',
            '2026-07-30T11:59:01Z',
            ['cpu_load' => 10]
        ));
        self::assertSame(
            'Windows Server 2008 R2 SP1 (build 7601)',
            (string) self::$pdo?->query(
                'SELECT os_version FROM servers WHERE id = ' . $this->serverId
            )->fetchColumn()
        );
    }

    public function testNewerMatchingMetricsCompletePendingUpdateAfterManualInstall(): void
    {
        self::$pdo?->prepare(
            "INSERT INTO agent_update_commands (
                id, server_id, target_version, target_artifact
             ) VALUES (
                '50000000-0000-4000-8000-000000000001',
                :server_id,
                'v0.4.3',
                'linux-amd64'
             )"
        )->execute(['server_id' => $this->serverId]);
        $wrongArtifact = new MetricsEnvelope(
            2,
            '50000000-0000-4000-8000-000000000002',
            new DateTimeImmutable('2026-07-30T11:58:00Z'),
            $this->token,
            ['cpu_load' => 9],
            [],
            null,
            'v0.4.4',
            'Windows Server 2022',
            'windows-amd64',
            ['self_update_v1']
        );
        $this->ingestion->ingest($wrongArtifact);
        self::assertSame(
            'pending',
            (string) self::$pdo?->query(
                "SELECT state FROM agent_update_commands
                 WHERE id = '50000000-0000-4000-8000-000000000001'"
            )->fetchColumn()
        );
        $envelope = new MetricsEnvelope(
            2,
            '50000000-0000-4000-8000-000000000003',
            new DateTimeImmutable('2026-07-30T11:59:00Z'),
            $this->token,
            ['cpu_load' => 10],
            [],
            null,
            'v0.4.4',
            'NethServer 7.9.2009',
            'linux-amd64',
            ['self_update_v1']
        );

        $this->ingestion->ingest($envelope);

        self::assertSame(
            'succeeded',
            (string) self::$pdo?->query(
                "SELECT state FROM agent_update_commands
                 WHERE id = '50000000-0000-4000-8000-000000000001'"
            )->fetchColumn()
        );
    }

    public function testDurationThresholdRequiresACompleteHealthyWindow(): void
    {
        $metricId = $this->metricId('cpu_load');
        self::$pdo?->prepare(
            'INSERT INTO metric_thresholds (
                server_id,
                metric_id,
                warning_threshold,
                critical_threshold,
                duration_seconds
             ) VALUES (
                :server_id,
                :metric_id,
                70,
                90,
                60
             )'
        )->execute(['server_id' => $this->serverId, 'metric_id' => $metricId]);

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000010',
            '2026-07-30T11:57:50Z',
            ['cpu_load' => 95]
        ));
        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000011',
            '2026-07-30T11:58:30Z',
            ['cpu_load' => 95]
        ));
        self::assertSame(0, $this->tableCount('alerts'));

        $this->ingestion->ingest($this->envelope(
            '20000000-0000-4000-8000-000000000012',
            '2026-07-30T11:59:00Z',
            ['cpu_load' => 95]
        ));

        self::assertSame(1, $this->tableCount('alerts'));
    }

    /** @param array<string, float> $metrics
     *  @param list<array<string, string>> $services
     */
    private function envelope(
        string $sampleId,
        string $sampleTime,
        array $metrics,
        array $services = []
    ): MetricsEnvelope {
        return new MetricsEnvelope(
            2,
            $sampleId,
            new DateTimeImmutable($sampleTime),
            $this->token,
            $metrics,
            $services,
            null
        );
    }

    /** @return array<string, string> */
    private function service(string $status, string $name = 'postgresql.service'): array
    {
        return [
            'name' => $name,
            'status' => $status,
            'load_state' => 'loaded',
            'active_state' => $status === 'running' ? 'active' : 'inactive',
            'sub_state' => $status === 'running' ? 'running' : 'dead',
        ];
    }

    /**
     * @param array<string, mixed> $systemd
     * @return array<string, mixed>
     */
    private function systemdService(string $name, array $systemd = []): array
    {
        $socketName = preg_replace('/\.service$/', '.socket', $name) ?? 'backup.socket';
        return [
            'name' => $name,
            'status' => 'stopped',
            'load_state' => 'loaded',
            'active_state' => 'inactive',
            'sub_state' => 'dead',
            'systemd' => array_merge([
                'unit_type' => 'oneshot',
                'result' => 'success',
                'exec_main_code' => '1',
                'exec_main_status' => '0',
                'unit_file_state' => 'static',
                'triggered_by' => [$socketName],
                'activators' => [$this->activator($socketName, 'active', 'loaded', 'enabled', 'listening')],
            ], $systemd),
        ];
    }

    /** @return array<string, string> */
    private function activator(
        string $name,
        string $activeState,
        string $loadState,
        string $unitFileState,
        string $subState
    ): array {
        return [
            'name' => $name,
            'load_state' => $loadState,
            'active_state' => $activeState,
            'sub_state' => $subState,
            'unit_file_state' => $unitFileState,
            'result' => 'success',
        ];
    }

    private function metricId(string $name): int
    {
        $statement = self::$pdo?->prepare('SELECT id FROM metric_names WHERE name = :name');
        $statement?->execute(['name' => $name]);

        return (int) $statement?->fetchColumn();
    }

    private function tableCount(string $table): int
    {
        return (int) self::$pdo?->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
