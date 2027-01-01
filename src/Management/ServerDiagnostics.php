<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\MetricRepository;
use App\Repositories\ServerRepository;
use DateTimeImmutable;
use PDO;

final class ServerDiagnostics
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function read(string $operation, int $id, array $input): array
    {
        $exists = $this->pdo->prepare('SELECT id FROM servers WHERE id=:id');
        $exists->execute(['id'=>$id]);
        if ($exists->fetchColumn() === false) {
            throw new OperationException(404, 'Resource not found.');
        }
        return match ($operation) {
            'list_metric_types' => $this->metricTypes($id, (int)($input['after'] ?? 0), (int)($input['limit'] ?? 50)),
            'get_metrics' => $this->metrics($id, (string)$input['metric'], (string)($input['period'] ?? '24h')),
            'get_latest_metrics' => $this->latest($id, (string)($input['after_name'] ?? ''), (int)($input['limit'] ?? 50)),
            'get_services' => $this->services($id, (string)($input['after_name'] ?? ''), (int)($input['limit'] ?? 50)),
            'get_processes' => $this->processes($id, (int)($input['limit'] ?? 20)),
            'get_storage_health' => $this->storageHealth($id),
            'get_storage_health_history' => $this->storageHealthHistory(
                $id,
                (string)($input['period'] ?? '24h'),
                (int)($input['limit'] ?? 25)
            ),
            'list_monitored_services' => ['items'=>(new ServerRepository($this->pdo))->monitoredServices($id)],
            'get_agent_config' => $this->config($id),
            'get_agent_status' => $this->agentStatus($id),
            'list_metric_thresholds' => $this->thresholds($id, (string)($input['after_name'] ?? ''), (int)($input['limit'] ?? 50)),
            default => throw new OperationException(404, 'Operation not found.'),
        };
    }

    /** @return array<string,mixed> */
    private function metricTypes(int $id, int $after, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT n.id,n.name,n.unit FROM current_metric_values v JOIN metric_names n ON n.id=v.metric_id WHERE v.server_id=:id AND n.id>:after ORDER BY n.id LIMIT '.$limit);
        $stmt->execute(['id'=>$id,'after'=>$after]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'next_after'=>count($items)===$limit ? (int)$items[array_key_last($items)]['id'] : null];
    }

    /** @return array<string,mixed> */
    private function metrics(int $id, string $metric, string $period): array
    {
        $interval = match ($period) {
            '1h'=>'-1 hour','6h'=>'-6 hours','24h'=>'-24 hours','7d'=>'-7 days','30d'=>'-30 days','90d'=>'-90 days','1y'=>'-1 year',
            default=>throw new OperationException(400,'Invalid period.'),
        };
        $end = new DateTimeImmutable();
        $start = $end->modify($interval);
        return ['server_id'=>$id,'metric'=>$metric,'start'=>$start->format(DATE_ATOM),'end'=>$end->format(DATE_ATOM),
            ...(new MetricRepository($this->pdo))->series($id,$start,$end,[$metric])];
    }

    /** @return array<string,mixed> */
    private function latest(int $id, string $after, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT n.name,n.unit,v.value,v.sample_time FROM current_metric_values v JOIN metric_names n ON n.id=v.metric_id WHERE v.server_id=:id AND n.name>:after ORDER BY n.name LIMIT '.$limit);
        $stmt->execute(['id'=>$id,'after'=>$after]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'next_after_name'=>count($items)===$limit ? $items[array_key_last($items)]['name'] : null];
    }

    /** @return array<string,mixed> */
    private function services(int $id, string $after, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT service_name,status,state_reason,load_state,active_state,sub_state,unit_type,unit_result,exec_main_code,exec_main_status,unit_file_state,triggered_by,activators,updated_at FROM service_status WHERE server_id=:id AND service_name>:after ORDER BY service_name LIMIT '.$limit);
        $stmt->execute(['id'=>$id,'after'=>$after]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            foreach (['triggered_by', 'activators'] as $field) {
                $decoded = is_string($item[$field] ?? null)
                    ? json_decode((string)$item[$field], true)
                    : [];
                $item[$field] = is_array($decoded) ? array_values($decoded) : [];
            }
        }
        unset($item);
        return ['items'=>$items,'next_after_name'=>count($items)===$limit ? $items[array_key_last($items)]['service_name'] : null];
    }

    /** @return array<string,mixed> */
    private function processes(int $id, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT sample_time,processes FROM process_snapshots WHERE server_id=:id ORDER BY sample_time DESC,sample_id DESC LIMIT 1');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['sample_time'=>null,'top_cpu'=>[],'top_memory'=>[]];
        }
        $data = json_decode((string)$row['processes'],true,512,JSON_THROW_ON_ERROR);
        $result = ['sample_time'=>$row['sample_time'],'top_cpu'=>[],'top_memory'=>[]];
        foreach (['top_cpu','top_memory'] as $key) {
            if (!is_array($data[$key] ?? null)) {
                continue;
            }
            foreach (array_slice($data[$key],0,$limit) as $process) {
                if (is_array($process)) {
                    // Command lines and all unrecognized fields are excluded deliberately.
                    $result[$key][] = array_intersect_key($process,array_flip(['pid','name','value']));
                }
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function storageHealth(int $id): array
    {
        $health = (new \App\Services\StorageHealthService($this->pdo))->current($id);
        if ($health === null) {
            throw new OperationException(404, 'Resource not found.');
        }
        return $health;
    }

    /** @return array<string,mixed> */
    private function storageHealthHistory(int $id, string $period, int $limit): array
    {
        $interval = match ($period) {
            '1h' => '-1 hour',
            '6h' => '-6 hours',
            '24h' => '-24 hours',
            '7d' => '-7 days',
            '30d' => '-30 days',
            default => throw new OperationException(400, 'Invalid period.'),
        };
        $end = new DateTimeImmutable();
        $start = $end->modify($interval);
        return [
            ...['period' => $period],
            ...(new \App\Services\StorageHealthService($this->pdo))->history($id, $start, $end, $limit),
        ];
    }

    /** @return array<string,mixed> */
    private function config(int $id): array
    {
        $storageColumn = \App\Repositories\StorageHealthRepository::agentConfigColumnAvailable($this->pdo);
        $select = 'interval_seconds,enabled,website_probe_enabled'
            . ($storageColumn ? ',storage_poll_interval_seconds' : '');
        $stmt = $this->pdo->prepare('SELECT ' . $select . ' FROM agent_configs WHERE server_id=:id');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['configured'=>false];
        }
        $row['storage_poll_interval_seconds'] = (int) ($row['storage_poll_interval_seconds'] ?? 300);
        return ['configured'=>true,...$row,'monitor_services'=>(new ServerRepository($this->pdo))->monitoredServices($id)];
    }

    /** @return array<string,mixed> */
    private function agentStatus(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT s.agent_version,s.agent_artifact,s.os_version,s.last_metrics_at,s.last_service_check_at,
            t.last_used_at AS last_contact_at,COALESCE(c.enabled,TRUE) AS enabled
            FROM servers s LEFT JOIN agent_tokens t ON t.server_id=s.id LEFT JOIN agent_configs c ON c.server_id=s.id WHERE s.id=:id');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new OperationException(404,'Resource not found.');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function thresholds(int $id, string $after, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT n.name,t.warning_threshold,t.critical_threshold,t.duration_seconds,t.recovery_duration_seconds FROM metric_thresholds t JOIN metric_names n ON n.id=t.metric_id WHERE t.server_id=:id AND n.name>:after ORDER BY n.name LIMIT '.$limit);
        $stmt->execute(['id'=>$id,'after'=>$after]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'next_after_name'=>count($items)===$limit ? $items[array_key_last($items)]['name'] : null];
    }
}
