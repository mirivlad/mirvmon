<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\StorageHealthRepository;
use DateTimeInterface;
use JsonException;
use PDO;

final class StorageHealthService
{
    private readonly StorageHealthRepository $repository;

    public function __construct(private readonly PDO $pdo, ?StorageHealthRepository $repository = null)
    {
        $this->repository = $repository ?? new StorageHealthRepository($pdo);
    }

    /** @return array<string, mixed>|null */
    public function current(int $serverId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT agent_capabilities FROM servers WHERE id = :server_id'
        );
        $statement->execute(['server_id' => $serverId]);
        $encodedCapabilities = $statement->fetchColumn();
        if ($encodedCapabilities === false) {
            return null;
        }
        $capabilities = $this->decodeStringList($encodedCapabilities);
        $reported = $this->repository->current($serverId);
        if ($reported !== null) {
            $health = $reported['health'];
            $md = is_array($health['md_raid'] ?? null) ? $health['md_raid'] : [];
            $smart = is_array($health['smart'] ?? null) ? $health['smart'] : [];

            return [
                'server_id' => $serverId,
                'reported' => true,
                'sample_time' => $reported['sample_time'],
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

        $supported = in_array('storage_health_v1', $capabilities, true);
        $status = $supported ? 'unknown' : 'unsupported';
        $reason = $supported ? 'awaiting_data' : 'agent_unsupported';

        return [
            'server_id' => $serverId,
            'reported' => false,
            'sample_time' => null,
            'status' => $status,
            'reason' => $reason,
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
        ];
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
