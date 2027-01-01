<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Notifications\NotificationMessageFormatter;
use PHPUnit\Framework\TestCase;

final class StorageNotificationMessageTest extends TestCase
{
    public function testStorageDegradationIncludesUsefulDeviceContext(): void
    {
        $message = (new NotificationMessageFormatter('https://monitor.example'))->format([
            'event_type' => 'storage_triggered',
            'payload' => [
                'type' => 'storage',
                'event' => 'triggered',
                'server_id' => 7,
                'server_name' => 'db-1',
                'target' => 'device',
                'name' => 'sda',
                'health' => 'degraded',
                'reason' => 'smart_attributes_warning',
                'severity' => 'warning',
                'details' => [
                    'kind' => 'sata',
                    'model' => 'Disk A',
                    'temperature_c' => 43,
                    'smart_status_passed' => true,
                    'reallocated_sectors' => 12,
                    'pending_sectors' => 2,
                    'uncorrectable_sectors' => 0,
                ],
                'sample_time' => '2027-01-01T12:00:00+00:00',
            ],
        ]);

        self::assertStringContainsString('db-1', $message['subject']);
        self::assertStringContainsString('Накопитель sda', $message['subject']);
        self::assertStringContainsString('деградация (degraded)', $message['body']);
        self::assertStringContainsString('smart_attributes_warning', $message['body']);
        self::assertStringContainsString('Disk A', $message['body']);
        self::assertStringContainsString('Переназначено секторов: 12', $message['body']);
        self::assertStringContainsString('Открыть сервер: https://monitor.example/servers/7', $message['body']);
    }

    public function testStorageRecoveryAndRaidProgressAreExplicit(): void
    {
        $formatter = new NotificationMessageFormatter();
        $recovered = $formatter->format([
            'event_type' => 'storage_recovered',
            'payload' => [
                'type' => 'storage',
                'event' => 'recovered',
                'server_name' => 'db-1',
                'target' => 'array',
                'name' => 'md0',
                'health' => 'healthy',
                'severity' => 'critical',
                'sample_time' => '2027-01-01T12:05:00+00:00',
            ],
        ]);
        $escalated = $formatter->format([
            'event_type' => 'storage_escalated',
            'payload' => [
                'type' => 'storage',
                'event' => 'escalated',
                'server_name' => 'db-1',
                'target' => 'array',
                'name' => 'md0',
                'health' => 'failed',
                'reason' => '',
                'severity' => 'critical',
                'details' => [
                    'level' => 'raid1',
                    'devices_active' => 0,
                    'devices_total' => 2,
                    'devices_failed' => 2,
                    'sync_action' => 'recovery',
                    'sync_progress' => 42.5,
                ],
                'sample_time' => '2027-01-01T12:00:00+00:00',
            ],
        ]);

        self::assertStringContainsString('Хранилище восстановлено', $recovered['subject']);
        self::assertStringContainsString('RAID-массив md0', $recovered['body']);
        self::assertStringContainsString('Критическая проблема хранилища', $escalated['subject']);
        self::assertStringContainsString('RAID-массив md0', $escalated['subject']);
        self::assertStringContainsString('отказ (failed)', $escalated['body']);
        self::assertStringContainsString('Прогресс синхронизации: 42.5%', $escalated['body']);
    }
}
