<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Metrics;

use App\Domain\Metrics\ServiceStateClassifier;
use PHPUnit\Framework\TestCase;

final class ServiceStateClassifierTest extends TestCase
{
    private ServiceStateClassifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new ServiceStateClassifier();
    }

    public function testLegacyAgentsKeepExistingSemanticsAndUnknownIsNotHealthy(): void
    {
        self::assertSame(
            ['status' => 'running', 'reason' => null],
            $this->classifier->classify($this->service('running', null, 'active', 'loaded', 'running'))
        );
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'legacy_stopped'],
            $this->classifier->classify($this->service('stopped', null, 'inactive', 'loaded', 'dead'))
        );
        self::assertSame(
            ['status' => 'unknown', 'reason' => 'metadata_missing'],
            $this->classifier->classify($this->service('unknown', null, '', '', ''))
        );
    }

    public function testActiveAndFailedServicesUseImmediateState(): void
    {
        self::assertSame(
            ['status' => 'running', 'reason' => null],
            $this->classifier->classify($this->service('stopped', $this->systemd(), 'active', 'loaded', 'running'))
        );
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'failed'],
            $this->classifier->classify($this->service('stopped', $this->systemd(), 'failed', 'loaded', 'failed'))
        );
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'result_failed'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd(['result' => 'exit-code', 'exec_main_status' => '1'])
            ))
        );
    }

    public function testSuccessfulResultWithNonZeroSuccessExitStatusIsNotFailure(): void
    {
        self::assertSame(
            ['status' => 'waiting', 'reason' => 'oneshot_completed'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd([
                    'unit_type' => 'oneshot',
                    'result' => 'success',
                    'exec_main_code' => '1',
                    'exec_main_status' => '2',
                ])
            ))
        );
    }

    public function testAlwaysOnServiceStoppedCleanlyStillAlerts(): void
    {
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'service_inactive'],
            $this->classifier->classify($this->service('stopped', $this->systemd()))
        );
    }

    public function testCleanOneshotCompletionIsWaitingNotFailure(): void
    {
        self::assertSame(
            ['status' => 'waiting', 'reason' => 'oneshot_completed'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd(['unit_type' => 'oneshot', 'exec_main_code' => '1', 'exec_main_status' => '0'])
            ))
        );
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'result_failed'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd(['unit_type' => 'oneshot', 'result' => 'exit-code', 'exec_main_status' => '1'])
            ))
        );
    }

    public function testSocketTimerAndPathActivationWaitOnlyWhenActivatorHealthy(): void
    {
        foreach ([
            'socket' => ['waiting_socket', 'backup.socket'],
            'timer' => ['waiting_timer', 'backup.timer'],
            'path' => ['waiting_path', 'backup.path'],
        ] as $kind => [$reason, $name]) {
            $systemd = $this->systemd([
                'unit_type' => 'oneshot',
                'triggered_by' => [$name],
                'activators' => [$this->activator($name, 'active', 'loaded', 'enabled', $kind === 'socket' ? 'listening' : 'waiting')],
            ]);
            self::assertSame(
                ['status' => 'waiting', 'reason' => $reason],
                $this->classifier->classify($this->service('stopped', $systemd)),
                $kind
            );
        }
    }

    public function testBackupHubScenarioIsWaitingActivation(): void
    {
        foreach (['backuphub-remote', 'backuphub-storage'] as $unit) {
            $service = $this->service('stopped', $this->systemd([
                'unit_type' => 'oneshot',
                'triggered_by' => [$unit . '.socket'],
                'activators' => [$this->activator($unit . '.socket', 'active', 'loaded', 'enabled', 'listening')],
            ]));
            self::assertSame(
                ['status' => 'waiting', 'reason' => 'waiting_socket'],
                $this->classifier->classify($service),
                $unit
            );
        }
    }

    public function testMultipleActivatorsDoNotMaskBrokenOrInactiveActivator(): void
    {
        $healthyAndBroken = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['first.socket', 'second.timer'],
            'activators' => [
                $this->activator('first.socket', 'active', 'loaded', 'enabled', 'listening'),
                $this->activator('second.timer', 'failed', 'loaded', 'enabled', 'failed'),
            ],
        ]);
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'activator_failed'],
            $this->classifier->classify($this->service('stopped', $healthyAndBroken))
        );

        $healthyAndInactive = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['first.socket', 'second.path'],
            'activators' => [
                $this->activator('first.socket', 'active', 'loaded', 'enabled', 'listening'),
                $this->activator('second.path', 'inactive', 'loaded', 'enabled', 'dead'),
            ],
        ]);
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'activator_inactive'],
            $this->classifier->classify($this->service('stopped', $healthyAndInactive))
        );

        $multipleHealthy = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['first.socket', 'second.timer'],
            'activators' => [
                $this->activator('first.socket', 'active', 'loaded', 'enabled', 'listening'),
                $this->activator('second.timer', 'active', 'loaded', 'enabled', 'waiting'),
            ],
        ]);
        self::assertSame(
            ['status' => 'waiting', 'reason' => 'waiting_activation'],
            $this->classifier->classify($this->service('stopped', $multipleHealthy))
        );
    }

    public function testDisabledOrMaskedActivatorIsExplicitlyNotAnEmergency(): void
    {
        $disabled = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['backup.socket'],
            'activators' => [$this->activator('backup.socket', 'inactive', 'loaded', 'disabled', 'dead')],
        ]);
        self::assertSame(
            ['status' => 'disabled', 'reason' => 'activator_disabled'],
            $this->classifier->classify($this->service('stopped', $disabled))
        );

        $masked = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['backup.socket'],
            'activators' => [$this->activator('backup.socket', 'inactive', 'masked', 'masked', 'dead')],
        ]);
        self::assertSame(
            ['status' => 'disabled', 'reason' => 'activator_disabled'],
            $this->classifier->classify($this->service('stopped', $masked))
        );
    }

    public function testMissingActivationOrResultIsUnknownNotHealthyOrWaiting(): void
    {
        $missing = $this->systemd([
            'unit_type' => 'oneshot',
            'triggered_by' => ['ghost.socket'],
            'activators' => [$this->activator('ghost.socket', 'inactive', 'not-found', '', 'dead')],
        ]);
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'activator_missing'],
            $this->classifier->classify($this->service('stopped', $missing))
        );

        $missingResult = $this->systemd([
            'unit_type' => 'oneshot',
            'result' => '',
            'triggered_by' => ['backup.socket'],
            'activators' => [$this->activator('backup.socket', 'active', 'loaded', 'enabled', 'listening')],
        ]);
        self::assertSame(
            ['status' => 'unknown', 'reason' => 'missing_result'],
            $this->classifier->classify($this->service('stopped', $missingResult))
        );

        $missingActivatorState = $this->systemd([
            'unit_type' => 'simple',
            'triggered_by' => ['backup.socket'],
            'activators' => [],
        ]);
        self::assertSame(
            ['status' => 'unknown', 'reason' => 'activator_unknown'],
            $this->classifier->classify($this->service('stopped', $missingActivatorState))
        );
    }

    public function testTransitionalStatesAndActiveServiceWithFailedActivator(): void
    {
        $socket = [$this->activator('backup.socket', 'active', 'loaded', 'enabled', 'listening')];
        self::assertSame(
            ['status' => 'waiting', 'reason' => 'transitional'],
            $this->classifier->classify($this->service(
                'unknown',
                $this->systemd(['unit_type' => 'oneshot', 'activators' => $socket]),
                'activating'
            ))
        );
        self::assertSame(
            ['status' => 'waiting', 'reason' => 'transitional'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd(['unit_type' => 'oneshot', 'activators' => $socket]),
                'deactivating'
            ))
        );
        self::assertSame(
            ['status' => 'unknown', 'reason' => 'transitional'],
            $this->classifier->classify($this->service(
                'unknown',
                $this->systemd(),
                'activating'
            ))
        );
        self::assertSame(
            ['status' => 'stopped', 'reason' => 'transitional'],
            $this->classifier->classify($this->service(
                'stopped',
                $this->systemd(),
                'deactivating'
            ))
        );
        self::assertSame(
            ['status' => 'unknown', 'reason' => 'activator_failed'],
            $this->classifier->classify($this->service(
                'running',
                $this->systemd(['activators' => [$this->activator('backup.socket', 'failed', 'loaded', 'enabled', 'failed')]]),
                'active',
                'loaded',
                'running'
            ))
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function systemd(array $overrides = []): array
    {
        return array_merge([
            'unit_type' => 'simple',
            'result' => 'success',
            'exec_main_code' => '1',
            'exec_main_status' => '0',
            'unit_file_state' => 'enabled',
            'triggered_by' => [],
            'activators' => [],
        ], $overrides);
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

    /**
     * @param array<string, mixed>|null $systemd
     * @return array<string, mixed>
     */
    private function service(
        string $status,
        ?array $systemd,
        string $activeState = 'inactive',
        string $loadState = 'loaded',
        string $subState = 'dead'
    ): array {
        return [
            'name' => 'backup.service',
            'status' => $status,
            'load_state' => $loadState,
            'active_state' => $activeState,
            'sub_state' => $subState,
            'systemd' => $systemd,
        ];
    }
}
