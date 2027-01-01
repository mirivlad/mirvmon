<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\ServerRepository;
use App\Services\AgentSettingsService;
use App\Services\AgentUpdateService;
use InvalidArgumentException;
use PDO;

final class AgentOperations
{
    /** @param \Closure():AgentUpdateService $updates */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $updates)
    {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function mutate(ManagementPrincipal $principal, string $operation, int $id, array $input): array
    {
        $settings = new AgentSettingsService($this->pdo);
        $repo = new ServerRepository($this->pdo);
        switch ($operation) {
            case 'set_agent_probe_enabled':
                if (!$input['enabled']) {
                    $this->checkAssignedSites($principal,$id);
                }
                try {
                    return ['id'=>$id,...$settings->toggleWebsiteProbe($id,(bool)$input['enabled'])];
                } catch (InvalidArgumentException $e) {
                    throw new OperationException(409,$e->getMessage());
                }
            case 'update_agent_config':
                if (($input['enabled'] ?? true) === false) {
                    $this->checkAssignedSites($principal,$id);
                }
                if ($input === []) {
                    throw new OperationException(400,'No changes supplied.');
                }
                $config = array_replace($settings->get($id),$input);
                $settings->save(
                    $id,
                    $config['interval_seconds'],
                    $config['monitor_services'],
                    $config['enabled'],
                    null,
                    $config['storage_poll_interval_seconds'] ?? null
                );
                return ['id'=>$id,...$settings->get($id)];
            case 'add_monitored_service':
            case 'remove_monitored_service':
                $config = $settings->get($id);
                $services = $config['monitor_services'];
                $name = (string)$input['service'];
                if (trim($name) === '' || str_contains($name,"\0")) {
                    throw new OperationException(400,'Invalid service name.');
                }
                if ($operation === 'add_monitored_service') {
                    if (!in_array($name,$services,true)) {
                        $services[] = $name;
                    }
                } else {
                    $services = array_values(array_filter($services,static fn(string $s):bool => $s !== $name));
                }
                if (count($services) > 500) {
                    throw new OperationException(400,'Too many monitored services.');
                }
                $repo->saveMonitoredServices($id,$services);
                return ['id'=>$id,'monitor_services'=>$services];
            case 'set_metric_threshold':
            case 'delete_metric_threshold':
                $metric = (string)$input['metric'];
                $stmt = $this->pdo->prepare('SELECT id FROM metric_names WHERE name=:name');
                $stmt->execute(['name'=>$metric]);
                $metricId = $stmt->fetchColumn();
                if ($metricId === false) {
                    throw new OperationException(404,'Metric not found.');
                }
                if ($operation === 'delete_metric_threshold') {
                    return ['id'=>$id,'metric'=>$metric,'deleted'=>$repo->deleteThreshold($id,(int)$metricId)];
                }
                $defaults = $repo->thresholdDefaults();
                $current = $repo->thresholds($id)[$metric] ?? [];
                $values = array_replace($defaults,$current,array_intersect_key($input,$defaults));
                $repo->setThreshold($id,(int)$metricId,(float)$values['warning'],(float)$values['critical'],(int)$values['duration'],(int)$values['recovery']);
                return ['id'=>$id,'metric'=>$metric,...$values];
            case 'update_agent':
                try {
                    $command = ($this->updates)()->request($id,$principal->userId);
                } catch (InvalidArgumentException) {
                    throw new OperationException(409,'Agent update is not available.');
                }
                return ['id'=>$id,'command_id'=>$command['id'],'target_version'=>$command['target_version'],'state'=>$command['state']];
            default:
                throw new OperationException(404,'Operation not found.');
        }
    }

    private function checkAssignedSites(ManagementPrincipal $principal,int $id): void
    {
        if ($principal->websiteIds === null) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT website_id FROM website_probe_agents WHERE server_id=:id');
        $stmt->execute(['id'=>$id]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $websiteId) {
            if (!$principal->allowsWebsite((int)$websiteId)) {
                throw new OperationException(403,'Probe is assigned to a website outside token access.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function updateStatus(int $id): array
    {
        try {
            $status = ($this->updates)()->statusForServer($id);
        } catch (InvalidArgumentException) {
            throw new OperationException(404,'Resource not found.');
        }
        if (is_array($status['command'] ?? null)) {
            $status['command'] = array_intersect_key($status['command'],array_flip(['id','target_version','target_artifact','state','error_code','created_at','updated_at','completed_at']));
        }
        return $status;
    }
}
