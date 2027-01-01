<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Metrics\MetricsEnvelope;
use App\Repositories\NotificationOutboxRepository;
use App\Repositories\StorageHealthRepository;
use DateTimeImmutable;
use JsonException;
use PDO;
use RuntimeException;

final class StorageHealthProcessor
{
    private ?bool $schemaAvailable = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly NotificationOutboxRepository $outbox
    ) {
    }

    /** @param array{id: int, name: string} $server */
    public function process(
        array $server,
        MetricsEnvelope $envelope,
        bool $identityAccepted = true
    ): void {
        $health = $envelope->storageHealth;
        if ($health === null || !$this->schemaAvailable()) {
            return;
        }
        try {
            $encoded = json_encode($health, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Cannot encode storage health.', 0, $exception);
        }
        $sampleTime = $envelope->sampleTime->format('Y-m-d H:i:s.uP');

        $this->pdo->prepare(
            'INSERT INTO storage_health_samples (sample_time, server_id, sample_id, health)
             VALUES (:sample_time, :server_id, :sample_id, CAST(:health AS jsonb))'
        )->execute([
            'sample_time' => $sampleTime,
            'server_id' => $server['id'],
            'sample_id' => $envelope->sampleId,
            'health' => $encoded,
        ]);
        if (!$identityAccepted) {
            return;
        }

        $current = $this->pdo->prepare(
            'SELECT sample_time, sample_id
             FROM storage_health_current
             WHERE server_id = :server_id
             FOR UPDATE'
        );
        $current->execute(['server_id' => $server['id']]);
        $existing = $current->fetch();
        if (is_array($existing) && !$this->isNewer($envelope, $existing)) {
            return;
        }

        $identityTracking = StorageHealthRepository::identityTrackingAvailable($this->pdo);
        $parameters = [
            'server_id' => $server['id'],
            'sample_time' => $sampleTime,
            'sample_id' => $envelope->sampleId,
            'health' => $encoded,
        ];
        $columns = 'server_id, sample_time, sample_id, health';
        $values = ':server_id, :sample_time, :sample_id, CAST(:health AS jsonb)';
        $updates = 'sample_time = EXCLUDED.sample_time,
                    sample_id = EXCLUDED.sample_id,
                    health = EXCLUDED.health';
        if ($identityTracking) {
            $epochStatement = $this->pdo->prepare(
                'SELECT storage_identity_epoch FROM servers WHERE id = :server_id'
            );
            $epochStatement->execute(['server_id' => $server['id']]);
            $parameters['agent_epoch'] = (int) $epochStatement->fetchColumn();
            $columns .= ', agent_epoch';
            $values .= ', :agent_epoch';
            $updates .= ', agent_epoch = EXCLUDED.agent_epoch';
        }
        $this->pdo->prepare(
            'INSERT INTO storage_health_current (' . $columns . ')
             VALUES (' . $values . ')
             ON CONFLICT (server_id) DO UPDATE SET ' . $updates
        )->execute($parameters);

        $fresh = StorageHealthFreshness::isFresh(
            $envelope->sampleTime,
            new DateTimeImmutable(),
            StorageHealthFreshness::intervalSeconds($this->pdo, $server['id'])
        );
        $this->evaluateAlerts($server, $envelope, $health, $fresh);
    }

    /** @param array<string, mixed> $existing */
    private function isNewer(MetricsEnvelope $envelope, array $existing): bool
    {
        $existingTime = new DateTimeImmutable((string) $existing['sample_time']);
        if ($envelope->sampleTime > $existingTime) {
            return true;
        }
        if ($envelope->sampleTime < $existingTime) {
            return false;
        }

        return strcmp($envelope->sampleId, (string) $existing['sample_id']) > 0;
    }

    /**
     * @param array{id: int, name: string} $server
     * @param array<string, mixed> $health
     */
    private function evaluateAlerts(
        array $server,
        MetricsEnvelope $envelope,
        array $health,
        bool $fresh
    ): void {
        $observed = [];
        foreach ($health['md_raid']['arrays'] ?? [] as $array) {
            if (!is_array($array)) {
                continue;
            }
            $id = is_string($array['id'] ?? null) ? trim($array['id']) : '';
            $subject = $this->subjectKey('array', (string) $array['name'], $id);
            $observed[$subject] = [
                'subject' => $subject,
                'target' => 'array',
                'id' => $id,
                'name' => (string) $array['name'],
                'health' => (string) $array['health'],
                'reason' => '',
                'details' => $array,
            ];
        }
        foreach ($health['smart']['devices'] ?? [] as $device) {
            if (!is_array($device)) {
                continue;
            }
            $id = is_string($device['id'] ?? null) ? trim($device['id']) : '';
            $subject = $this->subjectKey('device', (string) $device['device'], $id);
            $observed[$subject] = [
                'subject' => $subject,
                'target' => 'device',
                'id' => $id,
                'name' => (string) $device['device'],
                'health' => (string) $device['status'],
                'reason' => (string) $device['reason'],
                'details' => $device,
            ];
        }

        foreach ($observed as $subject => $item) {
            $bad = $item['health'] === 'degraded' || $item['health'] === 'failed';
            if (!$bad) {
                continue;
            }
            $severity = $item['health'] === 'failed' ? 'critical' : 'warning';
            $active = $this->activeAlert($server['id'], $subject);
            $details = json_encode([
                'target' => $item['target'],
                'id' => $item['id'],
                'name' => $item['name'],
                'health' => $item['health'],
                'reason' => $item['reason'],
                'item' => $item['details'],
            ], JSON_THROW_ON_ERROR);
            if ($active === null) {
                $insert = $this->pdo->prepare(
                    "INSERT INTO alerts (
                        server_id, kind, subject, severity, details
                     ) VALUES (
                        :server_id, 'storage', :subject, :severity, CAST(:details AS jsonb)
                     ) RETURNING id"
                );
                $insert->execute([
                    'server_id' => $server['id'],
                    'subject' => $subject,
                    'severity' => $severity,
                    'details' => $details,
                ]);
                $alertId = (int) $insert->fetchColumn();
                $this->enqueue(
                    $server,
                    $alertId,
                    'storage_triggered',
                    'triggered',
                    $item,
                    $severity,
                    $envelope
                );
                continue;
            }
            $previous = (string) $active['severity'];
            $this->pdo->prepare(
                'UPDATE alerts SET severity = :severity, details = CAST(:details AS jsonb)
                 WHERE id = :id'
            )->execute([
                'severity' => $severity,
                'details' => $details,
                'id' => (int) $active['id'],
            ]);
            if ($previous === 'warning' && $severity === 'critical') {
                $this->enqueue(
                    $server,
                    (int) $active['id'],
                    'storage_escalated',
                    'escalated',
                    $item,
                    $severity,
                    $envelope
                );
            }
        }

        $active = $this->pdo->prepare(
            "SELECT id, subject, severity
             FROM alerts
             WHERE server_id = :server_id
               AND kind = 'storage'
               AND resolved = FALSE
             FOR UPDATE"
        );
        $active->execute(['server_id' => $server['id']]);
        $arraySubsystemUsable = $this->subsystemUsable($health, 'array');
        $deviceSubsystemUsable = $this->subsystemUsable($health, 'device');
        foreach ($active->fetchAll() as $alert) {
            if (!$fresh) {
                continue;
            }
            $subject = (string) $alert['subject'];
            $item = $observed[$subject] ?? null;
            if ($item === null || $item['health'] !== 'healthy') {
                continue;
            }
            if (
                ($item['target'] === 'array' && !$arraySubsystemUsable)
                || ($item['target'] === 'device' && !$deviceSubsystemUsable)
            ) {
                continue;
            }
            $this->pdo->prepare(
                "UPDATE alerts
                 SET resolved = TRUE,
                     resolved_at = CURRENT_TIMESTAMP,
                     resolution_reason = 'confirmed_recovery',
                     details = CAST(:details AS jsonb)
                 WHERE id = :id"
            )->execute([
                'id' => (int) $alert['id'],
                'details' => json_encode([
                    'target' => $item['target'],
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'health' => 'healthy',
                    'reason' => '',
                ], JSON_THROW_ON_ERROR),
            ]);
            $this->enqueue(
                $server,
                (int) $alert['id'],
                'storage_recovered',
                'recovered',
                $item,
                (string) $alert['severity'],
                $envelope
            );
        }
    }

    /**
     * A recovery decision is only reliable when the target subsystem itself
     * reported complete telemetry, regardless of the aggregate health status.
     *
     * @param array<string, mixed> $health
     */
    private function subsystemUsable(array $health, string $target): bool
    {
        if ($target === 'array') {
            $md = $health['md_raid'] ?? null;
            if (!is_array($md) || !in_array($md['status'] ?? null, ['ok', 'degraded', 'failed'], true)) {
                return false;
            }
            $arrays = $md['arrays'] ?? null;
            if (!is_array($arrays)) {
                return false;
            }
            foreach ($arrays as $array) {
                if (
                    !is_array($array)
                    || !in_array($array['health'] ?? null, ['healthy', 'degraded', 'failed'], true)
                ) {
                    return false;
                }
            }
            return true;
        }
        if ($target === 'device') {
            $smart = $health['smart'] ?? null;
            if (!is_array($smart) || !in_array($smart['status'] ?? null, ['ok', 'degraded', 'failed'], true)) {
                return false;
            }
            $devices = $smart['devices'] ?? null;
            if (!is_array($devices)) {
                return false;
            }
            foreach ($devices as $device) {
                if (
                    !is_array($device)
                    || !in_array($device['status'] ?? null, ['healthy', 'degraded', 'failed'], true)
                ) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function activeAlert(int $serverId, string $subject): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, severity
             FROM alerts
             WHERE server_id = :server_id
               AND kind = 'storage'
               AND subject = :subject
               AND resolved = FALSE
             FOR UPDATE"
        );
        $statement->execute(['server_id' => $serverId, 'subject' => $subject]);
        $alert = $statement->fetch();

        return is_array($alert) ? $alert : null;
    }

    /**
     * @param array{id: int, name: string} $server
     * @param array{subject: string, target: string, id: string, name: string, health: string, reason: string, details: array<string, mixed>} $item
     */
    private function enqueue(
        array $server,
        int $alertId,
        string $eventType,
        string $event,
        array $item,
        string $severity,
        MetricsEnvelope $envelope
    ): void {
        $payload = [
            'type' => 'storage',
            'event' => $event,
            'server_id' => $server['id'],
            'server_name' => $server['name'],
            'subject' => $item['subject'],
            'target' => $item['target'],
            'name' => $item['name'],
            'health' => $event === 'recovered' ? 'healthy' : $item['health'],
            'reason' => $event === 'recovered' ? '' : $item['reason'],
            'severity' => $severity,
            'details' => $item['details'],
            'sample_time' => $envelope->sampleTime->format(DATE_ATOM),
        ];
        $this->outbox->enqueueConfigured(
            $server['id'],
            $alertId,
            $eventType,
            $payload,
            implode(':', [
                'storage',
                (string) $server['id'],
                (string) $alertId,
                $eventType,
                $envelope->sampleId,
            ])
        );
    }

    private function subjectKey(string $target, string $name, string $id): string
    {
        return $target . ':' . ($id !== '' ? $id : $name);
    }

    private function schemaAvailable(): bool
    {
        if ($this->schemaAvailable !== null) {
            return $this->schemaAvailable;
        }
        $statement = $this->pdo->query(
            "SELECT to_regclass('public.storage_health_current') IS NOT NULL
                AND to_regclass('public.storage_health_samples') IS NOT NULL"
        );
        $this->schemaAvailable = $statement !== false && (bool) $statement->fetchColumn();

        return $this->schemaAvailable;
    }
}
