<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\StorageHealthRepository;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use PDO;
use Throwable;

final class StorageHealthService
{
    private readonly StorageHealthRepository $repository;

    public function __construct(private readonly PDO $pdo, ?StorageHealthRepository $repository = null)
    {
        $this->repository = $repository ?? new StorageHealthRepository($pdo);
    }

    /** @return array<string, mixed>|null */
    public function current(int $serverId, ?DateTimeImmutable $now = null): ?array
    {
        $storageColumn = StorageHealthRepository::agentConfigColumnAvailable($this->pdo);
        $intervalSelect = $storageColumn
            ? 'COALESCE(agent_configs.storage_poll_interval_seconds, 300)'
            : '300';
        $identityTracking = StorageHealthRepository::identityTrackingAvailable($this->pdo);
        $epochSelect = $identityTracking
            ? 'servers.storage_identity_epoch'
            : '0::bigint AS storage_identity_epoch';
        $statement = $this->pdo->prepare(
            'SELECT
                servers.agent_capabilities,
                servers.is_active,
                servers.offline_timeout_seconds,
                servers.last_metrics_at,
                agent_tokens.last_used_at AS last_contact_at,
                COALESCE(availability.state, \'online\') AS availability_state,
                ' . $intervalSelect . ' AS storage_poll_interval_seconds,
                ' . $epochSelect . '
             FROM servers
             LEFT JOIN agent_tokens ON agent_tokens.server_id = servers.id
             LEFT JOIN agent_configs ON agent_configs.server_id = servers.id
             LEFT JOIN server_availability_state AS availability
               ON availability.server_id = servers.id
             WHERE servers.id = :server_id'
        );
        $statement->execute(['server_id' => $serverId]);
        $server = $statement->fetch();
        if (!is_array($server)) {
            return null;
        }
        $now ??= new DateTimeImmutable();
        $capabilities = $this->decodeStringList($server['agent_capabilities'] ?? '[]');
        $supported = in_array('storage_health_v1', $capabilities, true);
        $snapshot = $this->repository->current($serverId);
        $interval = StorageHealthFreshness::clampInterval(
            (int) ($server['storage_poll_interval_seconds'] ?? StorageHealthFreshness::DEFAULT_INTERVAL_SECONDS)
        );
        $staleAfter = StorageHealthFreshness::staleAfterSeconds($interval);
        $reported = $snapshot !== null;
        $lastKnown = null;
        $freshness = 'awaiting_data';
        $status = 'unknown';
        $reason = 'awaiting_data';

        if ($snapshot !== null) {
            $health = $snapshot['health'];
            $md = is_array($health['md_raid'] ?? null) ? $health['md_raid'] : [];
            $smart = is_array($health['smart'] ?? null) ? $health['smart'] : [];
            $lastKnown = [
                'sample_time' => (string) $snapshot['sample_time'],
                'status' => (string) ($health['status'] ?? 'unknown'),
                'md_raid' => [
                    'status' => (string) ($md['status'] ?? 'unknown'),
                    'reason' => (string) ($md['reason'] ?? ''),
                    'arrays' => is_array($md['arrays'] ?? null) ? $md['arrays'] : [],
                ],
                'smart' => [
                    'status' => (string) ($smart['status'] ?? 'unknown'),
                    'reason' => (string) ($smart['reason'] ?? ''),
                    'devices' => is_array($smart['devices'] ?? null) ? $smart['devices'] : [],
                ],
            ];
        }

        if (!$supported) {
            $freshness = 'unsupported';
            $status = 'unsupported';
            $reason = 'agent_unsupported';
        } elseif (!$reported) {
            $freshness = 'awaiting_data';
            $status = 'unknown';
            $reason = 'awaiting_data';
        } else {
            $sampleTime = new DateTimeImmutable((string) $snapshot['sample_time']);
            if (!$this->boolValue($server['is_active'] ?? true)) {
                $freshness = 'stale';
                $reason = 'server_inactive';
            } elseif ($this->serverOffline($server, $now)) {
                $freshness = 'stale';
                $reason = 'server_offline';
            } elseif (StorageHealthFreshness::isTooFarFuture($sampleTime, $now)) {
                $freshness = 'stale';
                $reason = 'future_timestamp';
            } elseif (!StorageHealthFreshness::isFresh($sampleTime, $now, $interval)) {
                $freshness = 'stale';
                $reason = 'stale_data';
            } elseif (
                $identityTracking
                && (int) ($snapshot['agent_epoch'] ?? 0) !== (int) ($server['storage_identity_epoch'] ?? 0)
            ) {
                $freshness = 'stale';
                $reason = 'capability_changed';
            } else {
                $freshness = 'fresh';
                $reason = '';
                $status = (string) ($snapshot['health']['status'] ?? 'unknown');

                return [
                    'server_id' => $serverId,
                    'reported' => true,
                    'fresh' => true,
                    'stale' => false,
                    'freshness' => 'fresh',
                    'reason' => '',
                    'stale_after_seconds' => $staleAfter,
                    'sample_time' => (string) $snapshot['sample_time'],
                    'status' => $status,
                    'md_raid' => $lastKnown['md_raid'],
                    'smart' => $lastKnown['smart'],
                    'last_known' => null,
                ];
            }
            $status = 'unknown';
        }

        return [
            'server_id' => $serverId,
            'reported' => $reported,
            'fresh' => false,
            'stale' => $reported,
            'freshness' => $freshness,
            'reason' => $reason,
            'stale_after_seconds' => $staleAfter,
            'sample_time' => $snapshot === null ? null : (string) $snapshot['sample_time'],
            'status' => $status,
            'md_raid' => [
                'status' => $status,
                'reason' => $reason,
                'arrays' => [],
            ],
            'smart' => [
                'status' => $status,
                'reason' => $reason,
                'devices' => [],
            ],
            'last_known' => $lastKnown,
        ];
    }

    /** @param array<string, mixed> $server */
    private function serverOffline(array $server, DateTimeImmutable $now): bool
    {
        if ((string) ($server['availability_state'] ?? 'online') === 'offline') {
            return true;
        }
        $contactTimestamp = null;
        foreach ([$server['last_contact_at'] ?? null, $server['last_metrics_at'] ?? null] as $lastContact) {
            if (!is_string($lastContact) || $lastContact === '') {
                continue;
            }
            try {
                $contactAt = new DateTimeImmutable($lastContact);
            } catch (Throwable) {
                continue;
            }
            $timestamp = $contactAt->getTimestamp();
            if ($contactTimestamp === null || $timestamp > $contactTimestamp) {
                $contactTimestamp = $timestamp;
            }
        }
        if ($contactTimestamp === null) {
            return true;
        }
        $timeout = max(0, (int) ($server['offline_timeout_seconds'] ?? 300));

        return $timeout > 0 && $now->getTimestamp() - $contactTimestamp > $timeout;
    }

    private function boolValue(mixed $value): bool
    {
        return $value === true || $value === 1 || in_array($value, ['1', 't', 'true'], true);
    }

    /** @return array{server_id: int, start: string, end: string, items: list<array<string, mixed>>} */
    public function history(
        int $serverId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        int $limit = 25
    ): array {
        $rows = $this->repository->history($serverId, $start, $end, $limit);
        $items = [];
        foreach ($rows as $row) {
            $health = $row['health'];
            $md = is_array($health['md_raid'] ?? null) ? $health['md_raid'] : [];
            $smart = is_array($health['smart'] ?? null) ? $health['smart'] : [];
            $degraded = [];
            $syncing = [];
            foreach (is_array($md['arrays'] ?? null) ? $md['arrays'] : [] as $array) {
                if (!is_array($array)) {
                    continue;
                }
                $name = (string) ($array['name'] ?? '');
                $arrayHealth = (string) ($array['health'] ?? 'unknown');
                if ($arrayHealth === 'degraded' || $arrayHealth === 'failed') {
                    $degraded[] = $name . ' (' . $arrayHealth . ')';
                }
                $syncAction = (string) ($array['sync_action'] ?? 'idle');
                if ($syncAction !== 'idle' && $syncAction !== '') {
                    $syncing[] = [
                        'name' => $name,
                        'action' => $syncAction,
                        'progress' => $array['sync_progress'] ?? null,
                    ];
                }
            }
            $problems = [];
            $devices = is_array($smart['devices'] ?? null) ? $smart['devices'] : [];
            foreach ($devices as $device) {
                if (!is_array($device)) {
                    continue;
                }
                $status = (string) ($device['status'] ?? 'unknown');
                if ($status !== 'healthy') {
                    $problems[] = [
                        'device' => (string) ($device['device'] ?? ''),
                        'status' => $status,
                    ];
                }
            }
            $items[] = [
                'sample_time' => $row['sample_time'],
                'status' => (string) ($health['status'] ?? 'unknown'),
                'md_raid' => [
                    'status' => (string) ($md['status'] ?? 'unknown'),
                    'arrays' => count(is_array($md['arrays'] ?? null) ? $md['arrays'] : []),
                    'degraded' => $degraded,
                    'syncing' => $syncing,
                ],
                'smart' => [
                    'status' => (string) ($smart['status'] ?? 'unknown'),
                    'devices' => count($devices),
                    'problems' => $problems,
                ],
            ];
        }

        return [
            'server_id' => $serverId,
            'start' => $start->format(DATE_ATOM),
            'end' => $end->format(DATE_ATOM),
            'items' => $items,
        ];
    }

    /** @return list<string> */
    private function decodeStringList(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
