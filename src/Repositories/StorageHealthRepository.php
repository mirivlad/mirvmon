<?php

declare(strict_types=1);

namespace App\Repositories;

use DateTimeInterface;
use JsonException;
use PDO;

final class StorageHealthRepository
{
    private ?bool $available = null;
    private ?bool $identityAvailable = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function tablesAvailable(PDO $pdo): bool
    {
        $statement = $pdo->query(
            "SELECT to_regclass('public.storage_health_current') IS NOT NULL
                AND to_regclass('public.storage_health_samples') IS NOT NULL"
        );

        return $statement !== false && (bool) $statement->fetchColumn();
    }

    public static function ready(PDO $pdo): bool
    {
        return self::tablesAvailable($pdo)
            && self::agentConfigColumnAvailable($pdo)
            && self::identityTrackingAvailable($pdo);
    }

    public static function identityTrackingAvailable(PDO $pdo): bool
    {
        $statement = $pdo->query(
            "SELECT count(*) = 5
             FROM information_schema.columns
             WHERE table_schema = current_schema()
               AND (
                   (table_name = 'servers' AND column_name IN (
                       'agent_identity_report_at',
                       'agent_identity_sample_id',
                       'storage_identity_epoch',
                       'storage_identity_changed_at'
                   ))
                   OR (table_name = 'storage_health_current' AND column_name = 'agent_epoch')
               )"
        );

        return $statement !== false && (bool) $statement->fetchColumn();
    }

    public static function identityTransitionSampleAvailable(PDO $pdo): bool
    {
        $statement = $pdo->query(
            "SELECT count(*) = 1
             FROM information_schema.columns
             WHERE table_schema = current_schema()
               AND table_name = 'servers'
               AND column_name = 'storage_identity_changed_sample_id'"
        );

        return $statement !== false && (bool) $statement->fetchColumn();
    }

    public static function agentConfigColumnAvailable(PDO $pdo): bool
    {
        $statement = $pdo->query(
            "SELECT EXISTS (
                SELECT 1
                FROM information_schema.columns
                WHERE table_schema = current_schema()
                  AND table_name = 'agent_configs'
                  AND column_name = 'storage_poll_interval_seconds'
            )"
        );

        return $statement !== false && (bool) $statement->fetchColumn();
    }

    /** @return array{sample_time: string, sample_id: string, agent_epoch: int, health: array<string, mixed>}|null */
    public function current(int $serverId): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $epochSelect = $this->identityAvailable()
            ? 'agent_epoch'
            : '0::bigint AS agent_epoch';
        $statement = $this->pdo->prepare(
            'SELECT sample_time, sample_id, health, ' . $epochSelect . '
             FROM storage_health_current
             WHERE server_id = :server_id'
        );
        $statement->execute(['server_id' => $serverId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $health = $this->decode($row['health'] ?? null);
        if ($health === null) {
            return null;
        }

        return [
            'sample_time' => (string) $row['sample_time'],
            'sample_id' => (string) $row['sample_id'],
            'agent_epoch' => (int) ($row['agent_epoch'] ?? 0),
            'health' => $health,
        ];
    }

    /**
     * @return list<array{sample_time: string, health: array<string, mixed>}>
     */
    public function history(
        int $serverId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        int $limit = 25
    ): array {
        if (!$this->available()) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $statement = $this->pdo->prepare(
            'SELECT sample_time, health
             FROM storage_health_samples
             WHERE server_id = :server_id
               AND sample_time >= :range_start
               AND sample_time <= :range_end
             ORDER BY sample_time DESC, sample_id DESC
             LIMIT ' . $limit
        );
        $statement->execute([
            'server_id' => $serverId,
            'range_start' => $start->format('Y-m-d H:i:s.uP'),
            'range_end' => $end->format('Y-m-d H:i:s.uP'),
        ]);
        $items = [];
        foreach ($statement->fetchAll() as $row) {
            $health = $this->decode($row['health'] ?? null);
            if ($health === null) {
                continue;
            }
            $items[] = [
                'sample_time' => (string) $row['sample_time'],
                'health' => $health,
            ];
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function decode(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function available(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        $this->available = self::tablesAvailable($this->pdo);

        return $this->available;
    }

    private function identityAvailable(): bool
    {
        if ($this->identityAvailable !== null) {
            return $this->identityAvailable;
        }
        $this->identityAvailable = self::identityTrackingAvailable($this->pdo);

        return $this->identityAvailable;
    }
}
