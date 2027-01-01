<?php

declare(strict_types=1);

namespace App\Domain\Metrics;

use JsonException;

final class StorageHealthValidator
{
    public const MAX_ARRAYS = 64;
    public const MAX_DEVICES = 64;
    private const MAX_BYTES = 32768;

    private const STATUSES = [
        'ok', 'degraded', 'failed', 'unknown', 'unsupported',
        'no_access', 'not_present', 'partial',
    ];
    private const HEALTH_STATES = ['healthy', 'degraded', 'failed', 'unknown'];
    private const DEVICE_STATES = [
        'healthy', 'degraded', 'failed', 'unknown', 'unsupported', 'no_access',
    ];
    private const ARRAY_STATES = ['active', 'inactive', 'unknown'];
    private const SYNC_ACTIONS = [
        'idle', 'resync', 'recovery', 'reshape', 'check', 'repair', 'unknown',
    ];
    private const DEVICE_KINDS = ['sata', 'sas', 'nvme', 'unknown'];
    private const COLLECTOR_FIELDS = ['status', 'reason', 'arrays'];
    private const SMART_FIELDS = ['status', 'reason', 'devices'];
    private const ARRAY_FIELDS = [
        'name', 'id', 'level', 'state', 'health', 'devices_total', 'devices_active',
        'devices_failed', 'devices_spare', 'sync_action', 'sync_progress',
    ];
    private const DEVICE_FIELDS = [
        'device', 'id', 'kind', 'model', 'status', 'reason', 'temperature_c',
        'smart_status_passed', 'reallocated_sectors', 'pending_sectors',
        'uncorrectable_sectors', 'nvme_media_errors', 'nvme_critical_warning',
        'nvme_percentage_used',
    ];

    /** @return array<string, mixed> */
    public function validate(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $this->rejectUnknown($value, ['status', 'md_raid', 'smart']);
        if (!is_string($value['status'] ?? null) || !in_array($value['status'], self::STATUSES, true)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $mdRaid = $this->mdRaid($value['md_raid'] ?? null);
        $smart = $this->smart($value['smart'] ?? null);
        $normalized = [
            'status' => $value['status'],
            'md_raid' => $mdRaid,
            'smart' => $smart,
        ];
        try {
            $encoded = json_encode($normalized, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        if (strlen($encoded) > self::MAX_BYTES) {
            throw new MetricsValidationException('storage_health_too_large');
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    private function mdRaid(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $this->rejectUnknown($value, self::COLLECTOR_FIELDS);
        $status = $this->status($value['status'] ?? null);
        $reason = $this->reason($value['reason'] ?? null);
        $arrays = $value['arrays'] ?? null;
        if (!is_array($arrays) || !array_is_list($arrays) || count($arrays) > self::MAX_ARRAYS) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $normalized = [];
        foreach ($arrays as $array) {
            $normalized[] = $this->arrayHealth($array);
        }

        return ['status' => $status, 'reason' => $reason, 'arrays' => $normalized];
    }

    /** @return array<string, mixed> */
    private function smart(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $this->rejectUnknown($value, self::SMART_FIELDS);
        $status = $this->status($value['status'] ?? null);
        $reason = $this->reason($value['reason'] ?? null);
        $devices = $value['devices'] ?? null;
        if (!is_array($devices) || !array_is_list($devices) || count($devices) > self::MAX_DEVICES) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $normalized = [];
        foreach ($devices as $device) {
            $normalized[] = $this->device($device);
        }

        return ['status' => $status, 'reason' => $reason, 'devices' => $normalized];
    }

    /** @return array<string, mixed> */
    private function arrayHealth(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $this->rejectUnknown($value, self::ARRAY_FIELDS);
        $name = $value['name'] ?? null;
        $level = $value['level'] ?? null;
        if (
            !is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $name) !== 1
            || !is_string($level) || preg_match('/^[a-z0-9][a-z0-9_-]{0,15}$/', $level) !== 1
        ) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $state = $value['state'] ?? null;
        $health = $value['health'] ?? null;
        $syncAction = $value['sync_action'] ?? null;
        if (
            !is_string($state) || !in_array($state, self::ARRAY_STATES, true)
            || !is_string($health) || !in_array($health, self::HEALTH_STATES, true)
            || !is_string($syncAction) || !in_array($syncAction, self::SYNC_ACTIONS, true)
        ) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $syncProgress = $value['sync_progress'] ?? null;
        if (
            $syncProgress !== null
            && (
                (!is_int($syncProgress) && !is_float($syncProgress))
                || !is_finite((float) $syncProgress)
                || (float) $syncProgress < 0
                || (float) $syncProgress > 100
            )
        ) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return [
            'name' => $name,
            'id' => $this->identity($value['id'] ?? ''),
            'level' => $level,
            'state' => $state,
            'health' => $health,
            'devices_total' => $this->boundedInt($value['devices_total'] ?? null, 0, 65535),
            'devices_active' => $this->boundedInt($value['devices_active'] ?? null, 0, 65535),
            'devices_failed' => $this->boundedInt($value['devices_failed'] ?? null, 0, 65535),
            'devices_spare' => $this->boundedInt($value['devices_spare'] ?? null, 0, 65535),
            'sync_action' => $syncAction,
            'sync_progress' => $syncProgress === null ? null : (float) $syncProgress,
        ];
    }

    /** @return array<string, mixed> */
    private function device(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $this->rejectUnknown($value, self::DEVICE_FIELDS);
        $device = $value['device'] ?? null;
        $kind = $value['kind'] ?? null;
        $model = $value['model'] ?? null;
        $status = $value['status'] ?? null;
        if (
            !is_string($device) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $device) !== 1
            || !is_string($kind) || !in_array($kind, self::DEVICE_KINDS, true)
            || !is_string($model) || strlen($model) > 128 || preg_match('//u', $model) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $model) === 1
            || !is_string($status) || !in_array($status, self::DEVICE_STATES, true)
        ) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $reason = $this->reason($value['reason'] ?? null);
        $passed = $value['smart_status_passed'] ?? null;
        if ($passed !== null && !is_bool($passed)) {
            throw new MetricsValidationException('invalid_storage_health');
        }
        $temperature = $value['temperature_c'] ?? null;
        if ($temperature !== null) {
            $temperature = $this->boundedInt($temperature, -100, 200);
        }

        return [
            'device' => $device,
            'id' => $this->identity($value['id'] ?? ''),
            'kind' => $kind,
            'model' => $model,
            'status' => $status,
            'reason' => $reason,
            'temperature_c' => $temperature,
            'smart_status_passed' => $passed,
            'reallocated_sectors' => $this->optionalCounter($value['reallocated_sectors'] ?? null),
            'pending_sectors' => $this->optionalCounter($value['pending_sectors'] ?? null),
            'uncorrectable_sectors' => $this->optionalCounter($value['uncorrectable_sectors'] ?? null),
            'nvme_media_errors' => $this->optionalCounter($value['nvme_media_errors'] ?? null),
            'nvme_critical_warning' => $this->optionalRange($value['nvme_critical_warning'] ?? null, 0, 65535),
            'nvme_percentage_used' => $this->optionalRange($value['nvme_percentage_used'] ?? null, 0, 65535),
        ];
    }

    private function identity(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (
            !is_string($value)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $value) !== 1
        ) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return $value;
    }

    private function status(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::STATUSES, true)) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return $value;
    }

    private function reason(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $value) !== 1)) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return $value;
    }

    private function boundedInt(mixed $value, int $minimum, int $maximum): int
    {
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return $value;
    }

    private function optionalCounter(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0 || $value > 1000000000000) {
            throw new MetricsValidationException('invalid_storage_health');
        }

        return $value;
    }

    private function optionalRange(mixed $value, int $minimum, int $maximum): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->boundedInt($value, $minimum, $maximum);
    }

    /** @param array<string, mixed> $value
     *  @param list<string> $allowed */
    private function rejectUnknown(array $value, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) {
            throw new MetricsValidationException('invalid_storage_health');
        }
    }
}
