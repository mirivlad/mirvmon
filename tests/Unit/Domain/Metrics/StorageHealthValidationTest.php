<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Metrics;

use App\Domain\Metrics\MetricsValidationException;
use App\Domain\Metrics\MetricsValidator;
use App\Domain\Metrics\StorageHealthValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageHealthValidationTest extends TestCase
{
    private MetricsValidator $validator;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->validator = new MetricsValidator();
        $this->now = new DateTimeImmutable('2027-01-01T12:00:00Z');
    }

    public function testStorageOnlyEnvelopeIsAcceptedAndNormalized(): void
    {
        $payload = $this->payload(['storage_health' => $this->validStorageHealth()]);
        $envelope = $this->validator->validate($payload, $this->now);

        self::assertSame([], $envelope->metrics);
        self::assertNotNull($envelope->storageHealth);
        self::assertSame('degraded', $envelope->storageHealth['status']);
        self::assertSame('8.5', (string) $envelope->storageHealth['md_raid']['arrays'][0]['sync_progress']);
        self::assertSame(12, $envelope->storageHealth['smart']['devices'][0]['reallocated_sectors']);
        self::assertNull($envelope->storageHealth['smart']['devices'][0]['nvme_media_errors']);
    }

    public function testOldAgentEnvelopeWithoutStorageHealthRemainsAccepted(): void
    {
        $payload = $this->payload();
        unset($payload['storage_health']);
        $payload['metrics'] = ['cpu_load' => 1.5];

        $envelope = $this->validator->validate($payload, $this->now);
        self::assertNull($envelope->storageHealth);
        self::assertSame(['cpu_load' => 1.5], $envelope->metrics);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutate
     */
    #[DataProvider('invalidStoragePayloads')]
    public function testInvalidStorageHealthIsRejected(callable $mutate, string $code): void
    {
        $health = $this->validStorageHealth();
        $health = $mutate($health);
        try {
            $this->validator->validate($this->payload(['storage_health' => $health]), $this->now);
            self::fail('Expected storage health validation to fail.');
        } catch (MetricsValidationException $exception) {
            self::assertSame($code, $exception->errorCode);
        }
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function invalidStoragePayloads(): iterable
    {
        yield 'unknown status' => [
            static function (array $health): array {
                $health['status'] = 'healthy';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'unknown field' => [
            static function (array $health): array {
                $health['raw'] = 'smartctl output';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'bad reason' => [
            static function (array $health): array {
                $health['md_raid']['reason'] = 'Permission denied!';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'negative device count' => [
            static function (array $health): array {
                $health['md_raid']['arrays'][0]['devices_active'] = -1;
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'progress above 100' => [
            static function (array $health): array {
                $health['md_raid']['arrays'][0]['sync_progress'] = 101;
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'bad sync action' => [
            static function (array $health): array {
                $health['md_raid']['arrays'][0]['sync_action'] = 'write';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'bad device status' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['status'] = 'ok';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'bad device kind' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['kind'] = 'tape';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'temperature out of range' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['temperature_c'] = 201;
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'negative sector counter' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['reallocated_sectors'] = -1;
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'nvme percentage out of range' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['nvme_percentage_used'] = 65536;
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'invalid stable device identity' => [
            static function (array $health): array {
                $health['smart']['devices'][0]['id'] = 'bad identity!';
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'too many devices' => [
            static function (array $health): array {
                $device = $health['smart']['devices'][0];
                $health['smart']['devices'] = array_fill(0, 65, $device);
                return $health;
            },
            'invalid_storage_health',
        ];
        yield 'oversized snapshot' => [
            static function (array $health): array {
                $health['md_raid']['arrays'] = [];
                for ($i = 0; $i < 64; $i++) {
                    $health['md_raid']['arrays'][] = [
                        'name' => sprintf('md%062d', $i),
                        'level' => 'raid10',
                        'state' => 'active',
                        'health' => 'healthy',
                        'devices_total' => 2,
                        'devices_active' => 2,
                        'devices_failed' => 0,
                        'devices_spare' => 0,
                        'sync_action' => 'idle',
                        'sync_progress' => null,
                    ];
                }
                $device = $health['smart']['devices'][0];
                $device['device'] = str_repeat('d', 64);
                $device['model'] = str_repeat('m', 128);
                $device['reason'] = str_repeat('r', 64);
                $device['temperature_c'] = 40;
                $device['smart_status_passed'] = true;
                $device['reallocated_sectors'] = 123456789012;
                $device['pending_sectors'] = 123456789012;
                $device['uncorrectable_sectors'] = 123456789012;
                $device['nvme_media_errors'] = 123456789012;
                $device['nvme_critical_warning'] = 65535;
                $device['nvme_percentage_used'] = 100;
                $health['smart']['devices'] = array_fill(0, 64, $device);
                return $health;
            },
            'storage_health_too_large',
        ];
    }

    public function testStableIdentityAndWearAbove100AreNormalizedWithoutClamping(): void
    {
        $health = $this->validStorageHealth();
        $health['md_raid']['arrays'][0]['id'] = 'abcdef0123456789abcdef0123456789';
        $health['smart']['devices'][0]['id'] = str_repeat('a', 32);
        $health['smart']['devices'][0]['nvme_percentage_used'] = 105;

        $result = (new StorageHealthValidator())->validate($health);
        self::assertSame('abcdef0123456789abcdef0123456789', $result['md_raid']['arrays'][0]['id']);
        self::assertSame(str_repeat('a', 32), $result['smart']['devices'][0]['id']);
        self::assertSame(105, $result['smart']['devices'][0]['nvme_percentage_used']);

        unset($health['md_raid']['arrays'][0]['id'], $health['smart']['devices'][0]['id']);
        $result = (new StorageHealthValidator())->validate($health);
        self::assertSame('', $result['md_raid']['arrays'][0]['id']);
        self::assertSame('', $result['smart']['devices'][0]['id']);
    }

    public function testValidatorBoundsConstantsMatchAgent(): void
    {
        self::assertSame(64, StorageHealthValidator::MAX_ARRAYS);
        self::assertSame(64, StorageHealthValidator::MAX_DEVICES);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'version' => 2,
            'sample_id' => '018f47a2-8e4c-7d0a-8d8b-45de8fd746a1',
            'sample_time' => '2027-01-01T11:59:00Z',
            'token' => str_repeat('a', 64),
            'metrics' => [],
            'services' => [],
            'process_snapshot' => null,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function validStorageHealth(): array
    {
        return [
            'status' => 'degraded',
            'md_raid' => [
                'status' => 'degraded',
                'reason' => '',
                'arrays' => [[
                    'name' => 'md0',
                    'level' => 'raid1',
                    'state' => 'active',
                    'health' => 'degraded',
                    'devices_total' => 2,
                    'devices_active' => 1,
                    'devices_failed' => 1,
                    'devices_spare' => 0,
                    'sync_action' => 'recovery',
                    'sync_progress' => 8.5,
                ]],
            ],
            'smart' => [
                'status' => 'degraded',
                'reason' => '',
                'devices' => [[
                    'device' => 'sda',
                    'kind' => 'sata',
                    'model' => 'Disk A',
                    'status' => 'degraded',
                    'reason' => 'smart_attributes_warning',
                    'temperature_c' => 41,
                    'smart_status_passed' => true,
                    'reallocated_sectors' => 12,
                    'pending_sectors' => 2,
                    'uncorrectable_sectors' => 0,
                ]],
            ],
        ];
    }
}
