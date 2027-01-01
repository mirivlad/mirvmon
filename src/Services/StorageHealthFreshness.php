<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\StorageHealthRepository;
use DateTimeImmutable;
use PDO;

final class StorageHealthFreshness
{
    public const DEFAULT_INTERVAL_SECONDS = 300;
    public const MAX_FUTURE_SECONDS = 300;

    public static function clampInterval(int $interval): int
    {
        return max(60, min(86400, $interval));
    }

    public static function staleAfterSeconds(int $interval): int
    {
        return max(120, self::clampInterval($interval) * 3);
    }

    public static function isFresh(
        DateTimeImmutable $sampleTime,
        DateTimeImmutable $now,
        int $interval
    ): bool {
        $age = $now->getTimestamp() - $sampleTime->getTimestamp();
        if ($age < -self::MAX_FUTURE_SECONDS) {
            return false;
        }

        return $age <= self::staleAfterSeconds($interval);
    }

    public static function isTooFarFuture(
        DateTimeImmutable $sampleTime,
        DateTimeImmutable $now
    ): bool {
        return $sampleTime->getTimestamp() - $now->getTimestamp() > self::MAX_FUTURE_SECONDS;
    }

    public static function intervalSeconds(PDO $pdo, int $serverId): int
    {
        if (!StorageHealthRepository::agentConfigColumnAvailable($pdo)) {
            return self::DEFAULT_INTERVAL_SECONDS;
        }
        $statement = $pdo->prepare(
            'SELECT storage_poll_interval_seconds
             FROM agent_configs
             WHERE server_id = :server_id'
        );
        $statement->execute(['server_id' => $serverId]);
        $value = $statement->fetchColumn();

        return $value === false
            ? self::DEFAULT_INTERVAL_SECONDS
            : self::clampInterval((int) $value);
    }
}
