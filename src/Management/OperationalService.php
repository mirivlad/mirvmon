<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\IncidentRepository;
use App\Repositories\MaintenanceWindowRepository;
use App\Repositories\NotificationOutboxRepository;
use App\Repositories\ObservationRepository;
use App\Services\ManualIncidentResolution;
use PDO;
use DateTimeImmutable;

final class OperationalService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function execute(ManagementPrincipal $principal,string $operation,array $input,bool $write): array
    {
        $id = (int)($input['id'] ?? 0);
        $limit = (int)($input['limit'] ?? 50);
        $after = (int)($input['after'] ?? 0);
        $offset = (int)($input['offset'] ?? 0);
        $username = null;
        if ($write) {
            $stmt = $this->pdo->prepare('SELECT username FROM users WHERE id=:id');
            $stmt->execute(['id'=>$principal->userId]);
            $username = (string)$stmt->fetchColumn();
        }
        if ($operation === 'send_notification') {
            $title = trim((string)$input['title']);
            $message = trim((string)$input['message']);
            if ($title === '' || $message === '' || preg_match('/[\x00-\x1f\x7f]/', $title) === 1 || str_contains($message,"\0")) {
                throw new OperationException(400,'Invalid notification text.');
            }
            $count = (new NotificationOutboxRepository($this->pdo))->enqueueSystemConfigured(
                'management_message',
                ['title'=>$title,'message'=>$message,'sender'=>$username,'event_time'=>(new DateTimeImmutable())->format(DATE_ATOM)],
                'management:'.bin2hex(random_bytes(16)),
                ($input['channel'] ?? 'all') === 'all' ? null : (string)$input['channel']
            );
            if ($count === 0) {
                throw new OperationException(409,'No enabled notification destinations for this channel.');
            }
            return ['id'=>$principal->tokenId,'queued'=>$count,'channel'=>$input['channel'] ?? 'all'];
        }
        if ($operation === 'get_overview' || $operation === 'get_reliability_report') {
            $reports = new InfrastructureReadService($this->pdo);
            return $operation === 'get_overview'
                ? $reports->overview($principal)
                : $reports->reliability($principal,(string)($input['period'] ?? '7'),(string)($input['source_type'] ?? 'server'),$offset,$limit);
        }
        if ($operation === 'list_incidents') {
            $filters = [];
            foreach (['source_type','server_id','website_id','severity'] as $field) {
                if (isset($input[$field])) {
                    $filters[$field] = $input[$field];
                }
            }
            if ($principal->serverIds !== null) {
                $filters['allowed_servers'] = $principal->serverIds;
            }
            if ($principal->websiteIds !== null) {
                $filters['allowed_websites'] = $principal->websiteIds;
            }
            $repo = new IncidentRepository($this->pdo);
            $rows = ($input['view'] ?? 'active') === 'history' ? $repo->history($filters,$limit,$offset) : $repo->active($filters,$limit,$offset);
            return ['items'=>$rows,'next_offset'=>count($rows)===$limit ? $offset+$limit : null];
        }
        if (in_array($operation,['get_incident','resolve_incident'],true)) {
            $row = $this->ownedRow($principal,'alerts',$id,$write);
            if (!$write) {
                return array_intersect_key($row,array_flip(['id','server_id','website_id','endpoint_id','metric_id','kind','subject','value','severity','resolved','created_at','resolved_at','resolved_by_username','resolution_reason']));
            }
            return ['id'=>$id,'changed'=>(new ManualIncidentResolution($this->pdo,new NotificationOutboxRepository($this->pdo)))
                ->resolve($id,$principal->userId,$username)];
        }
        if ($operation === 'list_observations') {
            $params = ['after'=>$after];
            $where = 'o.id>:after';
            $where .= $this->scopeFilter($principal,'o',$params,false);
            if (isset($input['server_id'])) {
                $where .= ' AND o.server_id=:server_id';
                $params['server_id']=$input['server_id'];
            }
            $view = $input['view'] ?? 'active';
            $where .= match ($view) {'history'=>" AND o.status IN ('handled','resolved')",'normal'=>" AND o.status='accepted_normal'",default=>" AND o.status='active'"};
            $stmt = $this->pdo->prepare($this->observationSelect().' WHERE '.$where.' ORDER BY o.id LIMIT '.$limit);
            $stmt->execute($params);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($items as &$item) {
                $item['details'] = json_decode((string)$item['details'],true,512,JSON_THROW_ON_ERROR);
            }
            unset($item);
            return $this->page($items,$limit);
        }
        if (in_array($operation,['get_observation','handle_observation','accept_observation_as_normal','reset_observation_normal','assess_observation'],true)) {
            $row = $this->ownedRow($principal,'observations',$id,$write);
            if (!$write) {
                $stmt = $this->pdo->prepare($this->observationSelect().' WHERE o.id=:id');
                $stmt->execute(['id'=>$id]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($result)) {
                    throw new OperationException(404,'Resource not found.');
                }
                $result['details'] = json_decode((string)$result['details'],true,512,JSON_THROW_ON_ERROR);
                return $result;
            }
            if ((int)$row['recurrence_count'] !== (int)$input['recurrence_count']) {
                throw new OperationException(409,'Observation recurrence has changed.');
            }
            $repo = new ObservationRepository($this->pdo);
            $changed = match ($operation) {
                'handle_observation'=>$repo->handle($id,$principal->userId,$username),
                'accept_observation_as_normal'=>$repo->acceptNormal($id,$principal->userId,$username),
                'reset_observation_normal'=>$repo->resetAcceptedNormal($id),
                'assess_observation'=>$repo->assess($id,(int)$input['recurrence_count'],(string)$input['outcome'],$principal->userId,$username),
                default=>false,
            };
            return ['id'=>$id,'changed'=>$changed];
        }
        if ($operation === 'list_maintenance_windows') {
            $params = ['after'=>$after];
            $where = 'w.id>:after'.$this->scopeFilter($principal,'w',$params,true);
            if (($input['view'] ?? 'active') === 'active') {
                $where .= ' AND w.starts_at<=CURRENT_TIMESTAMP AND w.ends_at>CURRENT_TIMESTAMP';
            }
            foreach (['server_id','website_id'] as $field) {
                if (isset($input[$field])) {
                    $where .= ' AND w.'.$field.'=:'.$field;
                    $params[$field]=$input[$field];
                }
            }
            $stmt = $this->pdo->prepare('SELECT w.id,w.server_id,w.website_id,w.starts_at,w.ends_at,w.reason,w.created_by
                FROM maintenance_windows w WHERE '.$where.' ORDER BY w.id LIMIT '.$limit);
            $stmt->execute($params);
            return $this->page($stmt->fetchAll(PDO::FETCH_ASSOC),$limit);
        }
        if (in_array($operation,['start_maintenance','cancel_maintenance'],true)) {
            $type = (string)$input['source_type'];
            $sourceId = (int)$input['source_id'];
            $isWebsite = $type === 'website';
            if (!($isWebsite ? $principal->allowsWebsite($sourceId) : $principal->allowsServer($sourceId))) {
                throw new OperationException(404,'Resource not found.');
            }
            $table = $isWebsite ? 'websites' : 'servers';
            $stmt = $this->pdo->prepare('SELECT id FROM '.$table.' WHERE id=:id FOR UPDATE');
            $stmt->execute(['id'=>$sourceId]);
            if ($stmt->fetchColumn() === false) {
                throw new OperationException(404,'Resource not found.');
            }
            $repo = new MaintenanceWindowRepository($this->pdo);
            if ($operation === 'cancel_maintenance') {
                $count = $isWebsite ? $repo->cancelWebsite($sourceId) : $repo->cancel($sourceId);
                return ['id'=>$sourceId,'source_type'=>$type,'closed'=>$count];
            }
            $minutes = (int)$input['duration_minutes'];
            $reason = $input['reason'] ?? null;
            if ($isWebsite) {
                $repo->startWebsite($sourceId,$minutes*60,$reason,$username);
            } else {
                $repo->start($sourceId,$minutes*60,$reason,$username);
            }
            return ['id'=>$sourceId,'source_type'=>$type,'active_window'=>$isWebsite ? $repo->activeWebsite($sourceId) : $repo->active($sourceId)];
        }
        throw new OperationException(404,'Operation not found.');
    }

    /** @return array<string,mixed> */
    private function ownedRow(ManagementPrincipal $principal,string $table,int $id,bool $lock): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM '.$table.' WHERE id=:id'.($lock?' FOR UPDATE':''));
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (isset($row['server_id']) && !$principal->allowsServer((int)$row['server_id']))
            || (isset($row['website_id']) && !$principal->allowsWebsite((int)$row['website_id']))) {
            throw new OperationException(404,'Resource not found.');
        }
        return $row;
    }

    /** @param array<string,mixed> $params */
    private function scopeFilter(ManagementPrincipal $principal,string $alias,array &$params,bool $websites): string
    {
        $sql = '';
        foreach (['server_id'=>$principal->serverIds,'website_id'=>$websites?$principal->websiteIds:null] as $column=>$ids) {
            if ($ids !== null) {
                $key = 'scope_'.$column;
                $sql .= ' AND ('.$alias.'.'.$column.' IS NULL OR '.$alias.'.'.$column.' IN (SELECT CAST(value AS bigint)
                    FROM jsonb_array_elements_text(CAST(:'.$key.' AS jsonb))))';
                $params[$key] = json_encode($ids,JSON_THROW_ON_ERROR);
            }
        }
        return $sql;
    }

    private function observationSelect(): string
    {
        return 'SELECT o.id,o.server_id,s.name AS server_name,m.name AS metric_name,m.unit AS metric_unit,
            o.kind,o.detector,o.status,o.current_value,o.baseline_value,o.confidence,o.forecast_at,o.details,
            o.recurrence_count,o.first_seen_at,o.last_seen_at,o.handled_at,o.accepted_at,o.resolved_at,
            a.outcome AS assessment_outcome FROM observations o JOIN servers s ON s.id=o.server_id
            LEFT JOIN metric_names m ON m.id=o.metric_id LEFT JOIN observation_assessments a
            ON a.observation_id=o.id AND a.recurrence_count=o.recurrence_count';
    }

    /** @param list<array<string,mixed>> $items
     * @return array<string,mixed> */
    private function page(array $items,int $limit): array
    {
        return ['items'=>$items,'next_after'=>count($items)===$limit ? (int)$items[array_key_last($items)]['id'] : null];
    }
}
