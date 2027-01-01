<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use App\Database\ConnectionFactory;
use App\Database\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/001_initial.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/002_timeseries_policies.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/003_current_metric_values.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/004_alert_state_invariants.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/005_notification_dead_letters.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/006_notification_delivery.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/016_dashboard_widgets_and_availability.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/017_incident_history.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/018_audit_log.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/019_audit_retention.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/020_website_monitoring.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/021_website_timeseries.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/022_website_schedule_cursor.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/023_windows_installer_download_tokens.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/024_observations.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/025_observation_episode_semantics.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/026_contextual_level_shift.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/027_maintenance_notification_deferrals.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/028_website_check_job_terminal.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/029_public_status_page.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/030_observation_assessments.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/041_service_activation_metadata.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/042_storage_health.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/043_storage_identity_tracking.sql');
        self::assertFileExists(dirname(__DIR__, 3) . '/migrations/044_storage_identity_transition_tuple.sql');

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

    public function testTimescaleObjectsExist(): void
    {
        $extension = self::$pdo?->query(
            "SELECT extversion FROM pg_extension WHERE extname = 'timescaledb'"
        )->fetchColumn();
        self::assertIsString($extension);

        $hypertables = self::$pdo?->query(
            "SELECT hypertable_name
             FROM timescaledb_information.hypertables
             WHERE hypertable_name IN (
                 'metric_samples',
                 'process_snapshots',
                 'website_check_samples'
             )
             ORDER BY hypertable_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'metric_samples',
            'process_snapshots',
            'website_check_samples',
        ], $hypertables);

        $aggregates = self::$pdo?->query(
            "SELECT view_name
             FROM timescaledb_information.continuous_aggregates
             WHERE view_name IN (
                 'metric_samples_daily',
                 'metric_samples_hourly',
                 'website_check_samples_daily',
                 'website_check_samples_hourly'
             )
             ORDER BY view_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'metric_samples_daily',
            'metric_samples_hourly',
            'website_check_samples_daily',
            'website_check_samples_hourly',
        ], $aggregates);
    }

    public function testSecurityAndQueueTablesExistWithoutSeededAdministrator(): void
    {
        self::assertSame('0', (string) self::$pdo?->query('SELECT count(*) FROM users')->fetchColumn());

        $tables = self::$pdo?->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
               AND table_name IN (
                   'agent_tokens',
                   'current_metric_values',
                   'ingested_samples',
                   'installer_tokens',
                   'windows_installer_download_tokens',
                   'notification_outbox',
                   'notification_settings',
                   'observations'
               )
             ORDER BY table_name"
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([
            'agent_tokens',
            'current_metric_values',
            'ingested_samples',
            'installer_tokens',
            'notification_outbox',
            'notification_settings',
            'observations',
            'windows_installer_download_tokens',
        ], $tables);

        $secretColumns = self::$pdo?->query(
            "SELECT column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'notification_settings'
               AND column_name IN (
                   'smtp_password_encrypted',
                   'telegram_bot_token_encrypted',
                   'telegram_proxy_password_encrypted'
               )
             ORDER BY column_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'smtp_password_encrypted',
            'telegram_bot_token_encrypted',
            'telegram_proxy_password_encrypted',
        ], $secretColumns);

        $plaintextSecretColumns = self::$pdo?->query(
            "SELECT column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND (
                   (table_name = 'notification_settings'
                    AND column_name IN (
                        'smtp_password',
                        'telegram_bot_token',
                        'telegram_proxy_password'
                    ))
                   OR
                   (table_name = 'agent_tokens' AND column_name = 'encrypted_token')
               )"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([], $plaintextSecretColumns);
    }

    public function testSampleIdentityAndForeignKeysAreEnforced(): void
    {
        $primaryKey = self::$pdo?->query(
            "SELECT array_agg(attribute.attname ORDER BY key.ordinality)
             FROM pg_constraint constraint_definition
             JOIN unnest(constraint_definition.conkey) WITH ORDINALITY
               AS key(attribute_number, ordinality) ON TRUE
             JOIN pg_attribute attribute
               ON attribute.attrelid = constraint_definition.conrelid
              AND attribute.attnum = key.attribute_number
             WHERE constraint_definition.conrelid = 'ingested_samples'::regclass
               AND constraint_definition.contype = 'p'"
        )->fetchColumn();
        self::assertSame('{server_id,sample_id}', $primaryKey);

        $foreignKeys = self::$pdo?->query(
            "SELECT count(*)
             FROM pg_constraint
             WHERE contype = 'f'
               AND conrelid IN (
                   'metric_samples'::regclass,
                   'current_metric_values'::regclass,
                   'process_snapshots'::regclass,
                   'notification_outbox'::regclass,
                   'agent_tokens'::regclass
               )"
        )->fetchColumn();
        self::assertSame('10', (string) $foreignKeys);
    }

    public function testTimescaleMaintenancePoliciesAreInstalled(): void
    {
        $jobs = self::$pdo?->query(
            "SELECT regexp_replace(application_name, ' \\[[0-9]+\\]$', '')
             FROM timescaledb_information.jobs
             WHERE hypertable_name IN (
                 'metric_samples',
                 'process_snapshots',
                 'metric_samples_hourly',
                 'metric_samples_daily',
                 'website_check_samples',
                 'website_check_samples_hourly',
                 'website_check_samples_daily',
                 'storage_health_samples'
             )
             ORDER BY 1, hypertable_name"
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([
            'Columnstore Policy',
            'Columnstore Policy',
            'Columnstore Policy',
            'Columnstore Policy',
            'Refresh Continuous Aggregate Policy',
            'Refresh Continuous Aggregate Policy',
            'Refresh Continuous Aggregate Policy',
            'Refresh Continuous Aggregate Policy',
            'Retention Policy',
            'Retention Policy',
            'Retention Policy',
            'Retention Policy',
            'Retention Policy',
            'Retention Policy',
        ], $jobs);
    }

    public function testMigrationsAreRecordedAndRepeatable(): void
    {
        $migrator = new Migrator(self::$pdo, dirname(__DIR__, 3) . '/migrations');
        self::assertSame([], $migrator->migrate());

        $count = self::$pdo?->query('SELECT count(*) FROM schema_migrations')->fetchColumn();
        self::assertSame('44', (string) $count);
    }

    public function testStorageHealthSchemaSupportsCurrentHistoryAndAlerts(): void
    {
        $tables = self::$pdo?->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
               AND table_name IN ('storage_health_current', 'storage_health_samples')
             ORDER BY table_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['storage_health_current', 'storage_health_samples'], $tables);

        $column = self::$pdo?->query(
            "SELECT column_default, is_nullable
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'agent_configs'
               AND column_name = 'storage_poll_interval_seconds'"
        )->fetch(PDO::FETCH_NUM);
        self::assertIsArray($column);
        self::assertSame('300', (string) $column[0]);
        self::assertSame('NO', $column[1]);

        $hypertable = self::$pdo?->query(
            "SELECT count(*) FROM timescaledb_information.hypertables
             WHERE hypertable_name = 'storage_health_samples'"
        )->fetchColumn();
        self::assertSame('1', (string) $hypertable);

        $constraint = self::$pdo?->query(
            "SELECT pg_get_constraintdef(oid)
             FROM pg_constraint
             WHERE conrelid = 'alerts'::regclass
               AND conname = 'alerts_kind_check'"
        )->fetchColumn();
        self::assertIsString($constraint);
        self::assertStringContainsString("'storage'", $constraint);

        $identityColumns = self::$pdo?->query(
            "SELECT table_name || '.' || column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND (
                   (table_name = 'servers' AND column_name IN (
                       'agent_identity_report_at', 'agent_identity_sample_id',
                       'storage_identity_epoch', 'storage_identity_changed_at',
                       'storage_identity_changed_sample_id'
                   ))
                   OR (table_name = 'storage_health_current' AND column_name = 'agent_epoch')
               )
             ORDER BY table_name, column_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'servers.agent_identity_report_at',
            'servers.agent_identity_sample_id',
            'servers.storage_identity_changed_at',
            'servers.storage_identity_changed_sample_id',
            'servers.storage_identity_epoch',
            'storage_health_current.agent_epoch',
        ], $identityColumns);
        $triggers = self::$pdo?->query(
            "SELECT tgname FROM pg_trigger
             WHERE NOT tgisinternal
               AND (
                   (tgrelid = 'servers'::regclass AND tgname = 'servers_storage_identity_transition')
                   OR (tgrelid = 'storage_health_current'::regclass
                       AND tgname = 'storage_health_current_agent_epoch')
               )
             ORDER BY tgname"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'servers_storage_identity_transition',
            'storage_health_current_agent_epoch',
        ], $triggers);
    }

    public function testCentralWebsiteProbeCannotBeDisabled(): void
    {
        $websiteId = (int) self::$pdo?->query(
            "INSERT INTO websites (name) VALUES ('central-invariant') RETURNING id"
        )->fetchColumn();

        $this->expectException(\PDOException::class);
        self::$pdo?->exec(
            "UPDATE websites SET central_probe_enabled = FALSE WHERE id = {$websiteId}"
        );
    }

    public function testAvailabilitySchemaExists(): void
    {
        $tables = self::$pdo?->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
               AND table_name IN ('server_availability_events', 'server_availability_state')
             ORDER BY table_name"
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([
            'server_availability_events',
            'server_availability_state',
        ], $tables);
    }

    public function testAuditLogSchemaIsAppendOnlyWithControlledRetentionFunction(): void
    {
        self::assertSame('audit_log', self::$pdo?->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
               AND table_name = 'audit_log'"
        )->fetchColumn());

        $columns = self::$pdo?->query(
            "SELECT column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'audit_log'
               AND column_name IN (
                   'occurred_at',
                   'actor_user_id',
                   'actor_username',
                   'actor_role',
                   'action',
                   'object_type',
                   'object_id',
                   'object_label',
                   'description',
                   'metadata'
               )
             ORDER BY column_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([
            'action',
            'actor_role',
            'actor_user_id',
            'actor_username',
            'description',
            'metadata',
            'object_id',
            'object_label',
            'object_type',
            'occurred_at',
        ], $columns);

        $trigger = self::$pdo?->query(
            "SELECT tgname
             FROM pg_trigger
             WHERE tgrelid = 'audit_log'::regclass
               AND NOT tgisinternal
               AND tgname = 'audit_log_append_only'"
        )->fetchColumn();
        self::assertSame('audit_log_append_only', $trigger);

        $retentionFunction = self::$pdo?->query(
            "SELECT proname
             FROM pg_proc
             WHERE proname = 'mirvmon_prune_audit_log'
               AND pg_get_function_identity_arguments(oid) = 'cutoff timestamp with time zone'"
        )->fetchColumn();
        self::assertSame('mirvmon_prune_audit_log', $retentionFunction);
    }

    public function testReportedOperatingSystemColumnIsNullable(): void
    {
        $column = self::$pdo?->query(
            "SELECT is_nullable, character_maximum_length
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'servers'
               AND column_name = 'os_version'"
        )->fetch(PDO::FETCH_NUM);
        self::assertSame(['YES', 255], $column);
    }

    public function testAgentSelfUpdateSchemaHasBoundedCommandState(): void
    {
        $columns = self::$pdo?->query(
            "SELECT column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
               AND table_name = 'servers'
               AND column_name IN ('agent_artifact', 'agent_capabilities')
             ORDER BY column_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['agent_artifact', 'agent_capabilities'], $columns);

        self::assertSame('agent_update_commands', self::$pdo?->query(
            "SELECT table_name
             FROM information_schema.tables
             WHERE table_schema = 'public'
               AND table_name = 'agent_update_commands'"
        )->fetchColumn());
    }
}
