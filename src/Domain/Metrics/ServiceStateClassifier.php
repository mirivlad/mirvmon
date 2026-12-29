<?php

declare(strict_types=1);

namespace App\Domain\Metrics;

/**
 * Classifies a reported service using systemd metadata while keeping old
 * agents on their pre-existing status semantics.
 */
final class ServiceStateClassifier
{
    /**
     * @param array{
     *     status: string,
     *     load_state?: string,
     *     active_state?: string,
     *     sub_state?: string,
     *     systemd?: array<string, mixed>|null
     * } $service
     * @return array{status: string, reason: string|null}
     */
    public function classify(array $service): array
    {
        $legacyStatus = (string) ($service['status'] ?? 'unknown');
        $systemd = $service['systemd'] ?? null;
        if (!is_array($systemd)) {
            return [
                'status' => $legacyStatus,
                'reason' => match ($legacyStatus) {
                    'stopped' => 'legacy_stopped',
                    'unknown' => 'metadata_missing',
                    default => null,
                },
            ];
        }

        $load = strtolower(trim((string) ($service['load_state'] ?? '')));
        $active = strtolower(trim((string) ($service['active_state'] ?? '')));
        $sub = strtolower(trim((string) ($service['sub_state'] ?? '')));
        $type = strtolower(trim((string) ($systemd['unit_type'] ?? '')));
        $result = strtolower(trim((string) ($systemd['result'] ?? '')));
        $execCode = trim((string) ($systemd['exec_main_code'] ?? ''));
        $execStatus = trim((string) ($systemd['exec_main_status'] ?? ''));

        $failure = $this->serviceFailure($load, $active, $sub, $result, $execCode, $execStatus);
        if ($failure !== null) {
            return ['status' => 'stopped', 'reason' => $failure];
        }

        $activators = $this->evaluateActivators($systemd['activators'] ?? []);
        if ($activators['state'] === 'none' && $this->hasActivationTrigger($systemd['triggered_by'] ?? [])) {
            $activators = ['state' => 'unknown', 'reason' => 'activator_unknown', 'kinds' => []];
        }
        $hasActivators = $activators['state'] !== 'none';
        $isOneshot = $type === 'oneshot';

        if ($active === 'active') {
            if ($activators['state'] === 'broken') {
                return ['status' => 'unknown', 'reason' => $activators['reason'] ?? 'activator_failed'];
            }
            return ['status' => 'running', 'reason' => null];
        }

        if (in_array($active, ['activating', 'reloading', 'refreshing', 'deactivating', 'maintenance'], true)) {
            if ($activators['state'] === 'broken') {
                return ['status' => 'stopped', 'reason' => $activators['reason'] ?? 'activator_failed'];
            }
            if ($isOneshot || $hasActivators) {
                return ['status' => 'waiting', 'reason' => 'transitional'];
            }
            return [
                'status' => $active === 'deactivating' ? 'stopped' : 'unknown',
                'reason' => 'transitional',
            ];
        }

        if ($active === 'inactive') {
            if ($result === '') {
                if ($isOneshot || $hasActivators) {
                    return ['status' => 'unknown', 'reason' => 'missing_result'];
                }
                return ['status' => 'stopped', 'reason' => 'service_inactive'];
            }
            if ($result !== 'success') {
                return ['status' => 'stopped', 'reason' => 'result_failed'];
            }
            if ($hasActivators) {
                return match ($activators['state']) {
                    'broken' => ['status' => 'stopped', 'reason' => $activators['reason'] ?? 'activator_failed'],
                    'healthy' => ['status' => 'waiting', 'reason' => $this->waitingReason($activators['kinds'])],
                    'disabled' => ['status' => 'disabled', 'reason' => 'activator_disabled'],
                    'transitional' => ['status' => 'unknown', 'reason' => 'activator_transitional'],
                    default => ['status' => 'unknown', 'reason' => 'activator_unknown'],
                };
            }
            if ($isOneshot) {
                return ['status' => 'waiting', 'reason' => 'oneshot_completed'];
            }
            return ['status' => 'stopped', 'reason' => 'service_inactive'];
        }

        if ($active === '') {
            return ['status' => 'unknown', 'reason' => 'unknown_state'];
        }

        if ($activators['state'] === 'broken') {
            return ['status' => 'stopped', 'reason' => $activators['reason'] ?? 'activator_failed'];
        }

        return ['status' => 'unknown', 'reason' => 'unknown_state'];
    }

    private function serviceFailure(
        string $load,
        string $active,
        string $sub,
        string $result,
        string $execCode,
        string $execStatus
    ): ?string {
        if (in_array($load, ['error', 'bad-setting'], true) || $active === 'failed' || $sub === 'failed') {
            return 'failed';
        }
        if ($result !== '' && $result !== 'success') {
            return 'result_failed';
        }
        if ($result === 'success' && $execCode === '1' && $execStatus !== '' && $execStatus !== '0') {
            return 'unexpected_exit';
        }
        return null;
    }

    /**
     * @param mixed $value
     * @return array{state: string, reason: string|null, kinds: list<string>}
     */
    private function evaluateActivators(mixed $value): array
    {
        if (!is_array($value)) {
            return ['state' => 'none', 'reason' => null, 'kinds' => []];
        }

        $healthyKinds = [];
        $brokenReason = null;
        $disabled = false;
        $transitional = false;
        $unknown = false;
        $recognized = 0;

        foreach ($value as $activator) {
            if (!is_array($activator)) {
                continue;
            }
            $name = strtolower(trim((string) ($activator['name'] ?? '')));
            $kind = match (true) {
                str_ends_with($name, '.socket') => 'socket',
                str_ends_with($name, '.timer') => 'timer',
                str_ends_with($name, '.path') => 'path',
                default => null,
            };
            if ($kind === null || $name === '') {
                continue;
            }
            $recognized++;
            $load = strtolower(trim((string) ($activator['load_state'] ?? '')));
            $active = strtolower(trim((string) ($activator['active_state'] ?? '')));
            $sub = strtolower(trim((string) ($activator['sub_state'] ?? '')));
            $unitFileState = strtolower(trim((string) ($activator['unit_file_state'] ?? '')));
            $result = strtolower(trim((string) ($activator['result'] ?? '')));

            if (in_array($load, ['not-found', 'error', 'bad-setting'], true)) {
                $brokenReason ??= $load === 'not-found' ? 'activator_missing' : 'activator_failed';
                continue;
            }
            if ($active === 'failed' || $sub === 'failed') {
                $brokenReason ??= 'activator_failed';
                continue;
            }
            if ($result !== '' && $result !== 'success' && $active !== 'active') {
                $brokenReason ??= 'activator_failed';
                continue;
            }
            if ($active === 'active') {
                $healthyKinds[] = $kind;
                continue;
            }
            if (in_array($active, ['activating', 'reloading', 'deactivating'], true)) {
                $transitional = true;
                continue;
            }
            if ($load === 'masked' || in_array($unitFileState, ['disabled', 'masked'], true)) {
                $disabled = true;
                continue;
            }
            if ($active === 'inactive' || $active === '') {
                if ($active === '' && $load === '') {
                    $unknown = true;
                } else {
                    $brokenReason ??= 'activator_inactive';
                }
                continue;
            }
            $unknown = true;
        }

        if ($recognized === 0) {
            return ['state' => 'none', 'reason' => null, 'kinds' => []];
        }
        if ($brokenReason !== null) {
            return ['state' => 'broken', 'reason' => $brokenReason, 'kinds' => []];
        }
        if ($healthyKinds !== []) {
            return [
                'state' => 'healthy',
                'reason' => null,
                'kinds' => array_values(array_unique($healthyKinds)),
            ];
        }
        if ($disabled) {
            return ['state' => 'disabled', 'reason' => 'activator_disabled', 'kinds' => []];
        }
        if ($transitional) {
            return ['state' => 'transitional', 'reason' => 'activator_transitional', 'kinds' => []];
        }
        if ($unknown) {
            return ['state' => 'unknown', 'reason' => 'activator_unknown', 'kinds' => []];
        }
        return ['state' => 'none', 'reason' => null, 'kinds' => []];
    }

    private function hasActivationTrigger(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $name) {
            if (!is_string($name)) {
                continue;
            }
            $name = strtolower($name);
            if (str_ends_with($name, '.socket') || str_ends_with($name, '.timer') || str_ends_with($name, '.path')) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $kinds */
    private function waitingReason(array $kinds): string
    {
        if (count($kinds) === 1) {
            return 'waiting_' . $kinds[0];
        }
        return 'waiting_activation';
    }
}
