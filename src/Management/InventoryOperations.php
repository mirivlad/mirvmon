<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\AuditLogRepository;
use App\Services\InventoryService;
use PDO;
use Throwable;

final class InventoryOperations
{
    public function __construct(private readonly PDO $pdo, private readonly InventoryService $inventory, private readonly AgentOperations $agents)
    {
    }

    /** @return array<string,array{scope:string,global:bool,write:bool,properties:array<string,array<string,mixed>>,required:list<string>,resource?:string}> */
    public static function definitions(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $name = ['type' => 'string', 'minLength' => 1, 'maxLength' => 100];
        $server = ['name' => $name, 'address' => ['type' => ['string','null'], 'maxLength' => 255],
            'description' => ['type' => ['string','null'], 'maxLength' => 5000], 'group_id' => ['type' => ['integer','null'], 'minimum' => 1]];
        $group = ['name' => $name, 'description' => $server['description'],
            'icon' => ['type' => 'string', 'pattern' => '^fa-[a-z0-9-]{1,47}$'],
            'color' => ['type' => 'string', 'pattern' => '^#[0-9a-fA-F]{6}$']];
        $key = ['request_key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{1,128}$']];
        $confirmed = ['confirmed' => ['type' => 'boolean', 'const' => true]];
        $page = ['limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100], 'after_name'=>['type'=>'string','maxLength'=>255]];
        $read = static fn (string $scope, array $properties, array $required = ['id']): array => [
            'scope'=>$scope,'global'=>false,'write'=>false,'properties'=>$properties,'required'=>$required];
        $write = static fn(string $scope,array $properties,array $required): array => [
            'scope'=>$scope,'global'=>false,'write'=>true,'properties'=>$properties,'required'=>$required];
        $metric = ['type'=>'string','minLength'=>1,'maxLength'=>100];
        $service = ['type'=>'string','minLength'=>1,'maxLength'=>255];
        $seconds = ['type'=>'integer','minimum'=>0,'maximum'=>86400];
        $sitePage = ['after'=>['type'=>'integer','minimum'=>0],'limit'=>$page['limit']];
        $siteRead = static fn(string $scope,array $properties,array $required): array => [
            'scope'=>$scope,'global'=>false,'write'=>false,'properties'=>$properties,'required'=>$required,'resource'=>'website'];
        return [
            'list_websites' => $siteRead('websites:read',$sitePage,[]),
            'get_website' => $siteRead('websites:read',['id'=>$id],['id']),
            'list_website_endpoints' => $siteRead('websites:read',['id'=>$id]+$sitePage,['id']),
            'list_certificates' => $siteRead('certificates:read',['id'=>$id]+$sitePage,[]),
            'update_agent_config' => $write('agents:configure',['id'=>$id,'interval_seconds'=>['type'=>'integer','minimum'=>10,'maximum'=>86400],
                'enabled'=>['type'=>'boolean'],'monitor_services'=>['type'=>'array','items'=>$service,'maxItems'=>500]]+$key,['id','request_key']),
            'list_monitored_services' => $read('agents:read',['id'=>$id]),
            'add_monitored_service' => $write('agents:configure',['id'=>$id,'service'=>$service]+$key,['id','service','request_key']),
            'remove_monitored_service' => $write('agents:configure',['id'=>$id,'service'=>$service]+$confirmed+$key,['id','service','confirmed','request_key']),
            'set_metric_threshold' => $write('thresholds:write',['id'=>$id,'metric'=>$metric,'warning'=>['type'=>'number'],'critical'=>['type'=>'number'],
                'duration'=>$seconds,'recovery'=>$seconds]+$key,['id','metric','warning','critical','request_key']),
            'delete_metric_threshold' => $write('thresholds:write',['id'=>$id,'metric'=>$metric]+$confirmed+$key,['id','metric','confirmed','request_key']),
            'update_agent' => $write('agents:update',['id'=>$id]+$confirmed+$key,['id','confirmed','request_key']),
            'get_agent_update_status' => $read('agents:read',['id'=>$id]),
            'list_metric_types' => $read('diagnostics:read', ['id'=>$id,'after'=>['type'=>'integer','minimum'=>0],'limit'=>$page['limit']]),
            'get_metrics' => $read('diagnostics:read', ['id'=>$id,'metric'=>['type'=>'string','pattern'=>'^[A-Za-z0-9_.:-]{1,100}$'],'period'=>['type'=>'string','pattern'=>'^(1h|6h|24h|7d|30d|90d|1y)$']], ['id','metric']),
            'get_latest_metrics' => $read('diagnostics:read', ['id'=>$id]+$page),
            'get_services' => $read('diagnostics:read', ['id'=>$id]+$page),
            'get_processes' => $read('diagnostics:read', ['id'=>$id,'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100]]),
            'get_agent_config' => $read('agents:read', ['id'=>$id]),
            'get_agent_status' => $read('agents:read', ['id'=>$id]),
            'list_metric_thresholds' => $read('diagnostics:read', ['id'=>$id]+$page),
            'list_groups' => ['scope'=>'groups:read','global'=>true,'write'=>false,'properties'=>[
                'after'=>['type'=>'integer','minimum'=>0], 'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100]],'required'=>[]],
            'get_group' => ['scope'=>'groups:read','global'=>true,'write'=>false,'properties'=>['id'=>$id],'required'=>['id']],
            'create_server' => ['scope'=>'servers:write','global'=>true,'write'=>true,'properties'=>$server+$key,'required'=>['name','request_key']],
            'update_server' => ['scope'=>'servers:write','global'=>false,'write'=>true,'properties'=>['id'=>$id]+$server+$key,'required'=>['id','request_key']],
            'delete_server' => ['scope'=>'servers:delete','global'=>false,'write'=>true,'properties'=>['id'=>$id]+$confirmed+$key,'required'=>['id','confirmed','request_key']],
            'create_group' => ['scope'=>'groups:write','global'=>true,'write'=>true,'properties'=>$group+$key,'required'=>['name','request_key']],
            'update_group' => ['scope'=>'groups:write','global'=>true,'write'=>true,'properties'=>['id'=>$id]+$group+$key,'required'=>['id','request_key']],
            'delete_group' => ['scope'=>'groups:delete','global'=>true,'write'=>true,'properties'=>['id'=>$id]+$confirmed+$key,'required'=>['id','confirmed','request_key']],
        ];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function execute(ManagementPrincipal $principal, string $operation, array $input): array
    {
        $definition = self::definitions()[$operation] ?? null;
        if ($definition === null) {
            throw new OperationException(404, 'Operation not found.');
        }
        if (!$principal->allows($definition['scope']) || ($definition['global'] && ($principal->serverIds !== null || $principal->websiteIds !== null))) {
            throw new OperationException(403, 'Access denied.');
        }
        if (array_diff_key($input, $definition['properties']) !== [] || array_diff($definition['required'], array_keys($input)) !== []) {
            throw new OperationException(400, 'Invalid operation arguments.');
        }
        foreach ($input as $field => $value) {
            $schema = $definition['properties'][$field];
            $types = (array) $schema['type'];
            $type = match (true) {is_int($value) => 'integer', is_float($value) => 'number', is_array($value) && array_is_list($value) => 'array', is_string($value) => 'string', is_bool($value) => 'boolean', $value === null => 'null', default => 'invalid'};
            if ((!in_array($type, $types, true) && !($type === 'integer' && in_array('number',$types,true)))
                || (is_float($value) && !is_finite($value))
                || (is_array($value) && (count($value) > ($schema['maxItems'] ?? 0) || array_filter($value,static fn(mixed $v):bool => !is_string($v) || trim($v)==='' || strlen($v)>255 || str_contains($v,"\0")) !== []))
                || (is_int($value) && ($value < ($schema['minimum'] ?? PHP_INT_MIN) || $value > ($schema['maximum'] ?? PHP_INT_MAX)))
                || (is_string($value) && (strlen($value) < ($schema['minLength'] ?? 0) || strlen($value) > ($schema['maxLength'] ?? 10000)
                    || (isset($schema['pattern']) && preg_match('~'.$schema['pattern'].'~D', $value) !== 1)))
                || (array_key_exists('const', $schema) && $schema['const'] !== $value)) {
                throw new OperationException(400, 'Invalid field: ' . $field);
            }
        }
        if (!$definition['global'] && isset($input['id'])) {
            $allowed = ($definition['resource'] ?? 'server') === 'website'
                ? $principal->allowsWebsite((int)$input['id'])
                : $principal->allowsServer((int)$input['id']);
            if (!$allowed) {
                throw new OperationException(404,'Resource not found.');
            }
        }
        if (($definition['resource'] ?? 'server') === 'website') {
            return (new WebsiteReadService($this->pdo))->read($principal,$operation,$input);
        }
        if (!$definition['write']) {
            return $this->read($operation, $input);
        }

        $key = (string) $input['request_key'];
        unset($input['request_key']);
        ksort($input);
        $hash = hash('sha256', json_encode([$operation, $input], JSON_THROW_ON_ERROR));
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT management_operation');
        }
        try {
            $claim = $this->pdo->prepare('INSERT INTO management_requests (token_id,request_key,request_hash)
                VALUES (:token,:key,:hash) ON CONFLICT DO NOTHING');
            $claim->execute(['token'=>$principal->tokenId,'key'=>$key,'hash'=>$hash]);
            $query = $this->pdo->prepare('SELECT request_hash,result FROM management_requests WHERE token_id=:token AND request_key=:key FOR UPDATE');
            $query->execute(['token'=>$principal->tokenId,'key'=>$key]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !hash_equals((string) $row['request_hash'], $hash)) {
                throw new OperationException(409, 'Request key already used with different arguments.');
            }
            if ($row['result'] !== null) {
                $result = json_decode((string) $row['result'], true, 512, JSON_THROW_ON_ERROR);
            } else {
                $result = $this->mutate($principal, $operation, $input);
                $username = $this->pdo->prepare('SELECT username FROM users WHERE id=:id');
                $username->execute(['id'=>$principal->userId]);
                (new AuditLogRepository($this->pdo))->append($principal->userId, (string) $username->fetchColumn(), 'admin',
                    'management.' . $operation, str_ends_with($operation,'_group') ? 'group' : 'server',
                    (string) $result['id'], null, $operation, ['credential_id'=>$principal->tokenId]);
                $this->pdo->prepare('UPDATE management_requests SET result=CAST(:result AS jsonb) WHERE token_id=:token AND request_key=:key')
                    ->execute(['result'=>json_encode($result,JSON_THROW_ON_ERROR),'token'=>$principal->tokenId,'key'=>$key]);
            }
            if ($owns) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT management_operation');
            }
            return $result;
        } catch (Throwable $e) {
            if ($owns) {
                $this->pdo->rollBack();
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT management_operation');
                $this->pdo->exec('RELEASE SAVEPOINT management_operation');
            }
            if ($e instanceof \InvalidArgumentException) {
                throw new OperationException(400, 'Invalid profile.');
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function read(string $operation, array $input): array
    {
        if ($operation === 'get_agent_update_status') {
            return $this->agents->updateStatus((int)$input['id']);
        }
        if (!in_array($operation, ['get_group','list_groups'], true)) {
            return (new ServerDiagnostics($this->pdo))->read($operation, (int)$input['id'], $input);
        }
        if ($operation === 'get_group') {
            return $this->profile('monitoring_groups', (int)$input['id'], false);
        }
        $limit = (int)($input['limit'] ?? 50);
        $stmt = $this->pdo->prepare('SELECT id,name,description,icon,color FROM monitoring_groups WHERE id>:after ORDER BY id LIMIT '.$limit);
        $stmt->execute(['after'=>(int)($input['after'] ?? 0)]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'next_after'=>count($items)===$limit ? (int)$items[array_key_last($items)]['id'] : null];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function mutate(ManagementPrincipal $principal, string $operation, array $input): array
    {
        $id = (int)($input['id'] ?? 0);
        unset($input['id'], $input['confirmed']);
        switch ($operation) {
            case 'create_server':
                $id = $this->inventory->createServer($input);
                break;
            case 'create_group':
                $id = $this->inventory->createGroup($input);
                break;
            case 'update_server':
                if ($input === []) {
                    throw new OperationException(400, 'No changes supplied.');
                }
                $old = $this->profile('servers', $id, true);
                if ($principal->serverIds !== null && array_key_exists('group_id', $input) && $input['group_id'] !== $old['group_id']) {
                    throw new OperationException(403, 'Moving groups requires unrestricted server access.');
                }
                $this->inventory->updateServerProfile($id, array_replace($old, $input));
                break;
            case 'update_group':
                if ($input === []) {
                    throw new OperationException(400, 'No changes supplied.');
                }
                $this->inventory->updateGroup($id, array_replace($this->profile('monitoring_groups',$id,true),$input));
                break;
            case 'delete_server':
                $this->profile('servers',$id,true);
                if ($principal->websiteIds !== null) {
                    $stmt = $this->pdo->prepare('SELECT website_id FROM website_probe_agents WHERE server_id=:id');
                    $stmt->execute(['id'=>$id]);
                    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $websiteId) {
                        if (!$principal->allowsWebsite((int)$websiteId)) {
                            throw new OperationException(403,'Server is assigned to a website outside token access.');
                        }
                    }
                }
                $this->inventory->deleteServer($id);
                return ['id'=>$id,'deleted'=>true];
            case 'delete_group':
                $this->profile('monitoring_groups',$id,true);
                $this->inventory->deleteGroup($id);
                return ['id'=>$id,'deleted'=>true];
            default:
                $this->profile('servers',$id,true);
                return $this->agents->mutate($principal,$operation,$id,$input);
        }
        return $this->profile(str_ends_with($operation,'_server') ? 'servers' : 'monitoring_groups',$id,false);
    }

    /** @return array<string,mixed> */
    private function profile(string $table, int $id, bool $lock): array
    {
        $sql = $table === 'servers' ? 'SELECT id,name,address,description,group_id FROM servers' :
            'SELECT id,name,description,icon,color FROM monitoring_groups';
        $stmt = $this->pdo->prepare($sql.' WHERE id=:id'.($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new OperationException(404, 'Resource not found.');
        }
        $row['id'] = (int)$row['id'];
        if (isset($row['group_id'])) {
            $row['group_id'] = (int)$row['group_id'];
        }
        return $row;
    }
}
