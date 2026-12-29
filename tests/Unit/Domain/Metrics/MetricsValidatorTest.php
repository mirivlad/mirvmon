<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Metrics;

use App\Domain\Metrics\MetricsValidationException;
use App\Domain\Metrics\MetricsValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MetricsValidatorTest extends TestCase
{
    private MetricsValidator $validator;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->validator = new MetricsValidator();
        $this->now = new DateTimeImmutable('2026-07-30T12:00:00Z');
    }

    public function testValidEnvelopeIsNormalized(): void
    {
        $envelope = $this->validator->validate($this->validPayload(), $this->now);

        self::assertSame(2, $envelope->version);
        self::assertSame('018f47a2-8e4c-7d0a-8d8b-45de8fd746a1', $envelope->sampleId);
        self::assertSame('2026-07-30T11:59:00+00:00', $envelope->sampleTime->format(DATE_ATOM));
        self::assertSame(['cpu_load' => 42.5, 'uptime' => 1234.0], $envelope->metrics);
        self::assertSame('postgresql.service', $envelope->services[0]['name']);
        self::assertSame(321, $envelope->processSnapshot['top_cpu'][0]['pid']);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutate
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidEnvelopeIsRejected(callable $mutate, string $expectedCode): void
    {
        try {
            $this->validator->validate($mutate($this->validPayload()), $this->now);
            self::fail('Expected validation to fail.');
        } catch (MetricsValidationException $exception) {
            self::assertSame($expectedCode, $exception->errorCode);
        }
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function invalidPayloads(): iterable
    {
        yield 'unknown top-level field' => [
            static function (array $payload): array {
                $payload['unexpected'] = true;
                return $payload;
            },
            'unknown_field',
        ];
        yield 'wrong protocol version' => [
            static function (array $payload): array {
                $payload['version'] = 1;
                return $payload;
            },
            'unsupported_version',
        ];
        yield 'invalid uuid' => [
            static function (array $payload): array {
                $payload['sample_id'] = 'not-a-uuid';
                return $payload;
            },
            'invalid_sample_id',
        ];
        yield 'timestamp not UTC' => [
            static function (array $payload): array {
                $payload['sample_time'] = '2026-07-30T19:59:00+08:00';
                return $payload;
            },
            'sample_time_not_utc',
        ];
        yield 'clock too far in future' => [
            static function (array $payload): array {
                $payload['sample_time'] = '2026-07-30T12:05:01Z';
                return $payload;
            },
            'sample_time_in_future',
        ];
        yield 'sample too old' => [
            static function (array $payload): array {
                $payload['sample_time'] = '2026-07-23T11:59:59Z';
                return $payload;
            },
            'sample_time_too_old',
        ];
        yield 'empty token' => [
            static function (array $payload): array {
                $payload['token'] = '';
                return $payload;
            },
            'invalid_token',
        ];
        yield 'invalid metric name' => [
            static function (array $payload): array {
                $payload['metrics'] = ['CPU Load' => 10];
                return $payload;
            },
            'invalid_metric_name',
        ];
        yield 'non-finite metric' => [
            static function (array $payload): array {
                $payload['metrics']['cpu_load'] = INF;
                return $payload;
            },
            'invalid_metric_value',
        ];
        yield 'too many metrics' => [
            static function (array $payload): array {
                $payload['metrics'] = [];
                for ($index = 0; $index < 101; $index++) {
                    $payload['metrics']['metric_' . $index] = $index;
                }
                return $payload;
            },
            'too_many_metrics',
        ];
        yield 'unknown service field' => [
            static function (array $payload): array {
                $payload['services'][0]['pid'] = 1;
                return $payload;
            },
            'unknown_service_field',
        ];
        yield 'invalid service status' => [
            static function (array $payload): array {
                $payload['services'][0]['status'] = 'failed';
                return $payload;
            },
            'invalid_service_status',
        ];
        yield 'unknown systemd service field' => [
            static function (array $payload): array {
                $payload['services'][0]['systemd'] = ['unit_type' => 'oneshot', 'secret' => 'x'];
                return $payload;
            },
            'unknown_service_systemd_field',
        ];
        yield 'invalid service activator name' => [
            static function (array $payload): array {
                $payload['services'][0]['systemd'] = [
                    'unit_type' => 'oneshot',
                    'activators' => [['name' => 'bad name!']],
                ];
                return $payload;
            },
            'invalid_service_systemd',
        ];
        yield 'too many service activators' => [
            static function (array $payload): array {
                $payload['services'][0]['systemd'] = [
                    'activators' => array_fill(0, 17, ['name' => 'backup.socket']),
                ];
                return $payload;
            },
            'invalid_service_systemd',
        ];
        yield 'oversized process snapshot' => [
            static function (array $payload): array {
                $payload['process_snapshot']['top_cpu'][0]['command'] = str_repeat('x', 70000);
                return $payload;
            },
            'process_snapshot_too_large',
        ];
        yield 'unknown process field' => [
            static function (array $payload): array {
                $payload['process_snapshot']['top_cpu'][0]['environment'] = [];
                return $payload;
            },
            'unknown_process_field',
        ];
    }

    /** @return array<string, mixed> */
    private function validPayload(): array
    {
        return [
            'version' => 2,
            'sample_id' => '018f47a2-8e4c-7d0a-8d8b-45de8fd746a1',
            'sample_time' => '2026-07-30T11:59:00Z',
            'token' => str_repeat('a', 64),
            'metrics' => [
                'cpu_load' => 42.5,
                'uptime' => 1234,
            ],
            'services' => [[
                'name' => 'postgresql.service',
                'status' => 'running',
                'load_state' => 'loaded',
                'active_state' => 'active',
                'sub_state' => 'running',
            ]],
            'process_snapshot' => [
                'top_cpu' => [[
                    'pid' => 321,
                    'name' => 'postgres',
                    'command' => 'postgres',
                    'value' => 10.5,
                ]],
                'top_memory' => [],
            ],
        ];
    }

    public function testSystemdServiceMetadataIsOptionalNormalizedAndBounded(): void
    {
        $payload = $this->validPayload();
        self::assertNull(
            $this->validator->validate($payload, $this->now)->services[0]['systemd']
        );

        $payload['services'][0]['systemd'] = [
            'unit_type' => 'oneshot',
            'result' => 'success',
            'exec_main_code' => '1',
            'exec_main_status' => '0',
            'unit_file_state' => 'static',
            'triggered_by' => ['backup.socket'],
            'activators' => [[
                'name' => 'backup.socket',
                'load_state' => 'loaded',
                'active_state' => 'active',
                'sub_state' => 'listening',
                'unit_file_state' => 'enabled',
                'result' => 'success',
            ]],
        ];
        $systemd = $this->validator->validate($payload, $this->now)->services[0]['systemd'];
        self::assertSame('oneshot', $systemd['unit_type']);
        self::assertSame(['backup.socket'], $systemd['triggered_by']);
        self::assertSame('listening', $systemd['activators'][0]['sub_state']);
    }

    public function testProbeOnlyEnvelopeIsAcceptedAndNormalized(): void
    {
        $payload = $this->validPayload();
        $payload['metrics'] = [];
        $payload['services'] = [];
        $payload['process_snapshot'] = null;
        $payload['probe_results'] = [[
            'website_id' => 12,
            'endpoint_id' => 34,
            'observed_at' => '2026-07-30T11:59:30Z',
            'available' => false,
            'status_code' => null,
            'total_ms' => 123.5,
            'error_kind' => 'timeout',
            'safe_message' => 'Request timed out.',
        ]];

        $envelope = $this->validator->validate($payload, $this->now);
        self::assertSame([], $envelope->metrics);
        self::assertCount(1, $envelope->probeResults);
        self::assertSame(12, $envelope->probeResults[0]['website_id']);
        self::assertFalse($envelope->probeResults[0]['available']);
        self::assertSame('timeout', $envelope->probeResults[0]['error_kind']);
    }

    public function testProbeResultRejectsUnknownFields(): void
    {
        $payload = $this->validPayload();
        $payload['probe_results'] = [[
            'website_id' => 12,
            'endpoint_id' => 34,
            'observed_at' => '2026-07-30T11:59:30Z',
            'available' => true,
            'status_code' => 200,
            'total_ms' => 50.0,
            'error_kind' => '',
            'safe_message' => 'OK',
            'response_body' => 'secret',
        ]];

        $this->expectException(MetricsValidationException::class);
        $this->validator->validate($payload, $this->now);
    }

    public function testAgentVersionIsOptionalAndBounded(): void
    {
        $validator = new MetricsValidator();
        $payload = [
            'version' => 2,
            'sample_id' => '20000000-0000-4000-8000-000000000001',
            'sample_time' => (new DateTimeImmutable())->format('Y-m-d\\TH:i:s\\Z'),
            'token' => str_repeat('t', 64),
            'metrics' => ['cpu_load' => 1.0],
        ];

        // An agent released before this field keeps being accepted.
        self::assertNull($validator->validate($payload)->agentVersion);

        $payload['agent_version'] = '2.0.0';
        self::assertSame('2.0.0', $validator->validate($payload)->agentVersion);

        $payload['agent_version'] = "2.0.0\nrm -rf";
        $this->expectException(MetricsValidationException::class);
        $validator->validate($payload);
    }

    public function testAgentUpdateIdentityIsOptionalStrictAndBounded(): void
    {
        $payload = $this->validPayload();
        $envelope = $this->validator->validate($payload, $this->now);
        self::assertNull($envelope->agentArtifact);
        self::assertSame([], $envelope->agentCapabilities);

        $payload['agent_artifact'] = 'windows-legacy-amd64';
        $payload['agent_capabilities'] = ['self_update_v1'];
        $envelope = $this->validator->validate($payload, $this->now);
        self::assertSame('windows-legacy-amd64', $envelope->agentArtifact);
        self::assertSame(['self_update_v1'], $envelope->agentCapabilities);

        foreach ([
            ['artifact' => '../linux', 'capabilities' => ['self_update_v1']],
            ['artifact' => 'linux-amd64', 'capabilities' => ['self_update_v1', 'self_update_v1']],
            ['artifact' => 'linux-amd64', 'capabilities' => ['BAD']],
        ] as $invalid) {
            $payload['agent_artifact'] = $invalid['artifact'];
            $payload['agent_capabilities'] = $invalid['capabilities'];
            try {
                $this->validator->validate($payload, $this->now);
                self::fail('Expected invalid agent update identity.');
            } catch (MetricsValidationException $exception) {
                self::assertContains($exception->errorCode, [
                    'invalid_agent_artifact',
                    'invalid_agent_capabilities',
                ]);
            }
        }
    }

    public function testOperatingSystemVersionIsOptionalNormalizedAndBounded(): void
    {
        $payload = $this->validPayload();
        self::assertNull($this->validator->validate($payload, $this->now)->osVersion);

        $payload['os_version'] = '  Windows Server 2008 R2 SP1 (build 7601)  ';
        self::assertSame(
            'Windows Server 2008 R2 SP1 (build 7601)',
            $this->validator->validate($payload, $this->now)->osVersion
        );

        foreach (["Windows 7\nsecret", '', str_repeat('x', 256)] as $invalid) {
            $payload['os_version'] = $invalid;
            try {
                $this->validator->validate($payload, $this->now);
                self::fail('Expected invalid_os_version.');
            } catch (MetricsValidationException $exception) {
                self::assertSame('invalid_os_version', $exception->errorCode);
            }
        }
    }
}
