<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ServerRepository;
use App\Repositories\StorageHealthRepository;
use InvalidArgumentException;
use PDO;
use Throwable;

final class AgentSettingsService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param list<string> $services */
    public function save(
        int $id,
        int $interval,
        array $services,
        bool $enabled,
        ?bool $probeEnabled = null,
        ?int $storageInterval = null
    ): void {
        if (
            $interval < 10 || $interval > 86400 || !array_is_list($services) || count($services) > 500
            || ($storageInterval !== null && ($storageInterval < 60 || $storageInterval > 86400))
        ) {
            throw new InvalidArgumentException('Invalid agent configuration.');
        }
        foreach ($services as $service) {
            if (!is_string($service) || trim($service) === '' || strlen($service) > 255 || str_contains($service, "\0")) {
                throw new InvalidArgumentException('Invalid monitored service.');
            }
        }
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }
        try {
            $lock = $this->pdo->prepare('SELECT id FROM servers WHERE id=:id FOR UPDATE');
            $lock->execute(['id'=>$id]);
            if ($lock->fetchColumn() === false) {
                throw new InvalidArgumentException('Server not found.');
            }
            $storageColumn = StorageHealthRepository::agentConfigColumnAvailable($this->pdo);
            $parameters = [
                'id' => $id,
                'interval' => $interval,
                'services' => json_encode(array_values(array_unique($services)), JSON_THROW_ON_ERROR),
                'enabled' => $enabled ? 1 : 0,
            ];
            if ($storageColumn && $storageInterval !== null) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO agent_configs (
                        server_id, interval_seconds, monitor_services, enabled, storage_poll_interval_seconds
                     ) VALUES (
                        :id, :interval, CAST(:services AS jsonb), :enabled, :storage_interval
                     )
                     ON CONFLICT (server_id) DO UPDATE SET
                        interval_seconds = EXCLUDED.interval_seconds,
                        monitor_services = EXCLUDED.monitor_services,
                        enabled = EXCLUDED.enabled,
                        storage_poll_interval_seconds = EXCLUDED.storage_poll_interval_seconds,
                        updated_at = CURRENT_TIMESTAMP'
                );
                $parameters['storage_interval'] = $storageInterval;
            } else {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO agent_configs (server_id,interval_seconds,monitor_services,enabled)
                     VALUES (:id,:interval,CAST(:services AS jsonb),:enabled)
                     ON CONFLICT (server_id) DO UPDATE SET interval_seconds=EXCLUDED.interval_seconds,
                        monitor_services=EXCLUDED.monitor_services,enabled=EXCLUDED.enabled,updated_at=CURRENT_TIMESTAMP'
                );
            }
            $stmt->execute($parameters);
            if ($probeEnabled !== null) {
                $this->pdo->prepare('UPDATE agent_configs SET website_probe_enabled=:enabled WHERE server_id=:id')
                    ->execute(['id'=>$id,'enabled'=>$probeEnabled ? 1 : 0]);
                if (!$probeEnabled) {
                    (new InventoryService($this->pdo))->detachWebsiteProbeAssignments($id);
                }
            }
            $this->pdo->prepare('UPDATE servers SET service_check_enabled=:enabled WHERE id=:id')
                ->execute(['id'=>$id,'enabled'=>$enabled ? 1 : 0]);
            if ($owns) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{enabled:bool,removed_assignments:int} */
    public function toggleWebsiteProbe(int $id,bool $enabled): array
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare("SELECT jsonb_exists(COALESCE(agent_capabilities,'[]'::jsonb),'website_probe_v1')
                FROM servers WHERE id=:id FOR UPDATE");
            $stmt->execute(['id'=>$id]);
            $row = $stmt->fetch(PDO::FETCH_NUM);
            if (!is_array($row)) {
                throw new InvalidArgumentException('not_found');
            }
            if ($enabled && !in_array($row[0],[true,1,'1','t','true'],true)) {
                throw new InvalidArgumentException('probe_not_supported');
            }
            $update = $this->pdo->prepare('UPDATE agent_configs SET website_probe_enabled=:enabled,updated_at=CURRENT_TIMESTAMP WHERE server_id=:id');
            $update->execute(['id'=>$id,'enabled'=>$enabled ? 1 : 0]);
            if ($update->rowCount() === 0) {
                throw new InvalidArgumentException('agent_not_configured');
            }
            $removed = 0;
            if (!$enabled) {
                $count = $this->pdo->prepare('SELECT count(*) FROM website_probe_agents WHERE server_id=:id');
                $count->execute(['id'=>$id]);
                $removed = (int)$count->fetchColumn();
                (new InventoryService($this->pdo))->detachWebsiteProbeAssignments($id);
            }
            if ($owns) {
                $this->pdo->commit();
            }
            return ['enabled'=>$enabled,'removed_assignments'=>$removed];
        } catch (Throwable $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{interval_seconds:int,enabled:bool,website_probe_enabled:bool,storage_poll_interval_seconds:int,monitor_services:list<string>} */
    public function get(int $id): array
    {
        $storageColumn = StorageHealthRepository::agentConfigColumnAvailable($this->pdo);
        $select = 'interval_seconds,enabled,website_probe_enabled'
            . ($storageColumn ? ',storage_poll_interval_seconds' : '');
        $stmt = $this->pdo->prepare('SELECT ' . $select . ' FROM agent_configs WHERE server_id=:id');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $row = is_array($row) ? $row : [];
        return [
            'interval_seconds'=>(int)($row['interval_seconds'] ?? 60),
            'enabled'=>in_array($row['enabled'] ?? true,[true,1,'1','t','true'],true),
            'website_probe_enabled'=>in_array($row['website_probe_enabled'] ?? false,[true,1,'1','t','true'],true),
            'storage_poll_interval_seconds'=>(int)($row['storage_poll_interval_seconds'] ?? 300),
            'monitor_services'=>(new ServerRepository($this->pdo))->monitoredServices($id),
        ];
    }
}
