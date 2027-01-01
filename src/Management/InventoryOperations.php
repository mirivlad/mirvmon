<?php

declare(strict_types=1);

namespace App\Management;

use App\Repositories\AuditLogRepository;
use App\Services\InventoryService;
use PDO;
use Throwable;

final class InventoryOperations
{
    public function __construct(private readonly PDO $pdo, private readonly InventoryService $inventory, private readonly AgentOperations $agents, private readonly WebsiteOperations $websites, private readonly string $requestHashKey)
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
        $siteWrite = static fn(string $scope,array $properties,array $required): array => [
            'scope'=>$scope,'global'=>false,'write'=>true,'properties'=>$properties,'required'=>$required,'resource'=>'website'];
        $site = ['name'=>$name,'description'=>['type'=>['string','null'],'maxLength'=>10000],'group_id'=>$server['group_id'],
            'registration_domain'=>['type'=>['string','null'],'maxLength'=>253],'domain_check_enabled'=>['type'=>'boolean'],
            'default_interval_seconds'=>['type'=>'integer','minimum'=>10,'maximum'=>86400],
            'tls_warning_days'=>['type'=>'integer','minimum'=>1,'maximum'=>3650],'tls_critical_days'=>['type'=>'integer','minimum'=>0,'maximum'=>3650],
            'domain_warning_days'=>['type'=>'integer','minimum'=>1,'maximum'=>3650],'domain_critical_days'=>['type'=>'integer','minimum'=>0,'maximum'=>3650]];
        $header = ['type'=>'object','properties'=>[
            'name'=>['type'=>'string','minLength'=>1,'maxLength'=>200],
            'value'=>['type'=>'string','maxLength'=>8192]],'required'=>['name','value'],'additionalProperties'=>false];
        $assertion = ['type'=>'object','properties'=>[
            'kind'=>['type'=>'string','pattern'=>'^(page_text|css)$'],
            'selector'=>['type'=>['string','null'],'maxLength'=>4000],
            'needle'=>['type'=>'string','maxLength'=>8000]],'required'=>['kind','needle'],'additionalProperties'=>false];
        $httpSettings = [
            'auth_type'=>['type'=>'string','pattern'=>'^(none|basic|bearer)$'],
            'auth_username'=>['type'=>'string','maxLength'=>1020],
            'auth_secret'=>['type'=>'string','minLength'=>1,'maxLength'=>8192],
            'headers'=>['type'=>'array','items'=>$header,'maxItems'=>20],
            'credential_redirect_hosts'=>['type'=>'array','items'=>['type'=>'string','minLength'=>1,'maxLength'=>1024],'maxItems'=>20],
            'content_checks'=>['type'=>'array','items'=>$assertion,'maxItems'=>20]];
        $endpoint = ['url'=>['type'=>'string','minLength'=>1,'maxLength'=>8192],
            'method'=>['type'=>'string','pattern'=>'^(GET|HEAD)$'],
            'interval_seconds'=>['type'=>'integer','minimum'=>10,'maximum'=>86400],
            'timeout_seconds'=>['type'=>'integer','minimum'=>1,'maximum'=>60],
            'follow_redirects'=>['type'=>'boolean'],'max_redirects'=>['type'=>'integer','minimum'=>0,'maximum'=>10],
            'status_check_enabled'=>['type'=>'boolean'],'expected_statuses'=>['type'=>'string','maxLength'=>500],
            'warning_total_ms'=>['type'=>['integer','null'],'minimum'=>1,'maximum'=>60000],
            'critical_total_ms'=>['type'=>['integer','null'],'minimum'=>1,'maximum'=>60000],
            'allow_self_signed'=>['type'=>'boolean'],'tls_expiry_enabled'=>['type'=>'boolean']]+$httpSettings;
        $ops = static fn(string $scope,bool $write,array $properties,array $required): array => [
            'scope'=>$scope,'global'=>false,'write'=>$write,'properties'=>$properties,'required'=>$required,'resource'=>'operational'];
        $sourceType = ['type'=>'string','pattern'=>'^(server|website)$'];
        $incidentPage = ['limit'=>$page['limit'],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>100000]];
        $recurrence = ['id'=>$id,'recurrence_count'=>$id];
        $maintenanceSource = ['source_type'=>$sourceType,'source_id'=>$id];
        return [
            'send_notification' => $ops('notifications:send',true,[
                'title'=>['type'=>'string','minLength'=>1,'maxLength'=>180],
                'message'=>['type'=>'string','minLength'=>1,'maxLength'=>3000],
                'channel'=>['type'=>'string','pattern'=>'^(all|email|telegram|chimeport)$']]+$key,['title','message','request_key']),
            'get_overview' => $ops('monitoring:read',false,[],[]),
            'get_reliability_report' => $ops('monitoring:read',false,$incidentPage+['source_type'=>$sourceType,
                'period'=>['type'=>'string','pattern'=>'^(7|30)$']],[]),
            'list_incidents' => $ops('incidents:read',false,$incidentPage+['source_type'=>$sourceType,'server_id'=>$id,'website_id'=>$id,
                'view'=>['type'=>'string','pattern'=>'^(active|history)$'],'severity'=>['type'=>'string','pattern'=>'^(warning|critical)$']],[]),
            'get_incident' => $ops('incidents:read',false,['id'=>$id],['id']),
            'resolve_incident' => $ops('incidents:manage',true,['id'=>$id]+$confirmed+$key,['id','confirmed','request_key']),
            'list_observations' => $ops('observations:read',false,$sitePage+['server_id'=>$id,'view'=>['type'=>'string','pattern'=>'^(active|history|normal)$']],[]),
            'get_observation' => $ops('observations:read',false,['id'=>$id],['id']),
            'handle_observation' => $ops('observations:manage',true,$recurrence+$key,['id','recurrence_count','request_key']),
            'accept_observation_as_normal' => $ops('observations:manage',true,$recurrence+$confirmed+$key,['id','recurrence_count','confirmed','request_key']),
            'reset_observation_normal' => $ops('observations:manage',true,$recurrence+$key,['id','recurrence_count','request_key']),
            'assess_observation' => $ops('observations:manage',true,$recurrence+['outcome'=>['type'=>'string','pattern'=>'^(actionable|normal|intervention|uncertain|clear)$']]+$key,['id','recurrence_count','outcome','request_key']),
            'list_maintenance_windows' => $ops('maintenance:read',false,$sitePage+['server_id'=>$id,'website_id'=>$id,'view'=>['type'=>'string','pattern'=>'^(active|all)$']],[]),
            'start_maintenance' => $ops('maintenance:manage',true,$maintenanceSource+['duration_minutes'=>['type'=>'integer','minimum'=>1,'maximum'=>10080],
                'reason'=>['type'=>'string','maxLength'=>255]]+$confirmed+$key,['source_type','source_id','duration_minutes','confirmed','request_key']),
            'cancel_maintenance' => $ops('maintenance:manage',true,$maintenanceSource+$key,['source_type','source_id','request_key']),
            'list_probe_agents' => $siteRead('probes:read',$sitePage,[]),
            'get_website_probe_config' => $siteRead('probes:read',['id'=>$id],['id']),
            'update_website_probe_config' => $siteWrite('probes:write',['id'=>$id,'agent_ids'=>['type'=>'array','items'=>$id,'maxItems'=>100],
                'quorum'=>['type'=>'integer','minimum'=>1,'maximum'=>101]]+$key,['id','agent_ids','quorum','request_key']),
            'set_agent_probe_enabled' => $write('probes:write',['id'=>$id,'enabled'=>['type'=>'boolean']]+$confirmed+$key,['id','enabled','confirmed','request_key']),
            'create_website' => $siteWrite('websites:write',$site+$endpoint+$key,['name','url','request_key']),
            'update_website' => $siteWrite('websites:write',['id'=>$id]+$site+$key,['id','request_key']),
            'delete_website' => $siteWrite('websites:delete',['id'=>$id]+$confirmed+$key,['id','confirmed','request_key']),
            'pause_website' => $siteWrite('websites:write',['id'=>$id]+$confirmed+$key,['id','confirmed','request_key']),
            'resume_website' => $siteWrite('websites:write',['id'=>$id]+$key,['id','request_key']),
            'run_website_check' => $siteWrite('checks:execute',['id'=>$id]+$key,['id','request_key']),
            'create_endpoint' => $siteWrite('websites:write',['id'=>$id,'name'=>$name,'is_primary'=>['type'=>'boolean']]+$endpoint+$key,['id','name','url','request_key']),
            'update_endpoint' => $siteWrite('websites:write',['id'=>$id,'endpoint_id'=>$id,'name'=>$name,'is_primary'=>['type'=>'boolean'],'clear_credentials'=>['type'=>'boolean']]+$endpoint+$key,['id','endpoint_id','request_key']),
            'delete_endpoint' => $siteWrite('websites:delete',['id'=>$id,'endpoint_id'=>$id]+$confirmed+$key,['id','endpoint_id','confirmed','request_key']),
            'list_websites' => $siteRead('websites:read',$sitePage,[]),
            'get_website' => $siteRead('websites:read',['id'=>$id],['id']),
            'list_website_endpoints' => $siteRead('websites:read',['id'=>$id]+$sitePage,['id']),
            'list_certificates' => $siteRead('certificates:read',['id'=>$id]+$sitePage,[]),
            'update_agent_config' => $write('agents:configure',['id'=>$id,'interval_seconds'=>['type'=>'integer','minimum'=>10,'maximum'=>86400],
                'storage_poll_interval_seconds'=>['type'=>'integer','minimum'=>60,'maximum'=>86400],
                'enabled'=>['type'=>'boolean'],'monitor_services'=>['type'=>'array','items'=>$service+['pattern'=>'[^\s]'],'maxItems'=>500]]+$key,['id','request_key']),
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
            'get_storage_health' => $read('diagnostics:read', ['id'=>$id]),
            'get_storage_health_history' => $read('diagnostics:read', [
                'id'=>$id,
                'period'=>['type'=>'string','pattern'=>'^(1h|6h|24h|7d|30d)$'],
                'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100],
            ]),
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
            if (!$this->validValue($value,$schema)) {
                throw new OperationException(400, 'Invalid field: ' . $field);
            }
        }
        if (!$definition['global'] && isset($input['id']) && ($definition['resource'] ?? 'server') !== 'operational') {
            $allowed = ($definition['resource'] ?? 'server') === 'website'
                ? $principal->allowsWebsite((int)$input['id'])
                : $principal->allowsServer((int)$input['id']);
            if (!$allowed) {
                throw new OperationException(404,'Resource not found.');
            }
        }
        if ($operation === 'create_website' && $principal->websiteIds !== null) {
            throw new OperationException(403,'Creating websites requires unrestricted website access.');
        }
        if (!$definition['write'] && ($definition['resource'] ?? 'server') === 'website') {
            return (new WebsiteReadService($this->pdo))->read($principal,$operation,$input);
        }
        if (!$definition['write'] && ($definition['resource'] ?? 'server') === 'operational') {
            return (new OperationalService($this->pdo))->execute($principal,$operation,$input,false);
        }
        if (!$definition['write']) {
            return $this->read($operation, $input);
        }

        $key = (string) $input['request_key'];
        unset($input['request_key']);
        ksort($input);
        $encoded = json_encode([$operation, $input], JSON_THROW_ON_ERROR);
        // New HTTP credential-bearing operations must not leave a password-guessing
        // oracle in the replay table. Preserve hashes of old, non-secret requests.
        $sensitive = array_intersect_key($input,array_flip(['auth_username','auth_secret','headers','content_checks','credential_redirect_hosts'])) !== [];
        $hash = $sensitive ? hash_hmac('sha256',$encoded,$this->requestHashKey) : hash('sha256',$encoded);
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
                $result = match ($definition['resource'] ?? 'server') {
                    'website'=>$this->websites->mutate($principal,$operation,$input),
                    'operational'=>(new OperationalService($this->pdo))->execute($principal,$operation,$input,true),
                    default=>$this->mutate($principal,$operation,$input),
                };
                $username = $this->pdo->prepare('SELECT username FROM users WHERE id=:id');
                $username->execute(['id'=>$principal->userId]);
                (new AuditLogRepository($this->pdo))->append($principal->userId, (string) $username->fetchColumn(), 'admin',
                    'management.' . $operation, match ($definition['resource'] ?? 'server') {
                        'website'=>'website', 'operational'=>$operation === 'send_notification' ? 'management_token' : (str_contains($operation,'observation') ? 'observation' : (str_contains($operation,'incident') ? 'alert' : (string)($result['source_type'] ?? 'maintenance'))),
                        default=>str_ends_with($operation,'_group') ? 'group' : 'server',
                    },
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

    /** @param array<string,mixed> $schema */
    private function validValue(mixed $value,array $schema): bool
    {
        $types = (array)$schema['type'];
        $type = match (true) {
            is_int($value)=>'integer', is_float($value)=>'number', is_string($value)=>'string',
            is_bool($value)=>'boolean', $value===null=>'null',
            is_array($value)=>array_is_list($value)?'array':'object', default=>'invalid'
        };
        if (!in_array($type,$types,true) && !($type==='integer' && in_array('number',$types,true))) {
            return false;
        }
        if (array_key_exists('const',$schema) && $schema['const']!==$value) {
            return false;
        }
        if (is_float($value) && !is_finite($value)) {
            return false;
        }
        if (is_int($value) && ($value<($schema['minimum']??PHP_INT_MIN) || $value>($schema['maximum']??PHP_INT_MAX))) {
            return false;
        }
        if (is_string($value) && (str_contains($value,"\0") || strlen($value)<($schema['minLength']??0)
            || strlen($value)>($schema['maxLength']??10000)
            || (isset($schema['pattern']) && preg_match('~'.$schema['pattern'].'~D',$value)!==1))) {
            return false;
        }
        if ($type==='array') {
            if (count($value)>($schema['maxItems']??0)) {
                return false;
            }
            foreach ($value as $item) {
                if (!$this->validValue($item,$schema['items'])) {
                    return false;
                }
            }
        }
        if ($type==='object') {
            $properties = $schema['properties']??[];
            if (array_diff_key($value,$properties)!==[] || array_diff($schema['required']??[],array_keys($value))!==[]) {
                return false;
            }
            foreach ($value as $name=>$item) {
                if (!$this->validValue($item,$properties[$name])) {
                    return false;
                }
            }
        }
        return true;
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
