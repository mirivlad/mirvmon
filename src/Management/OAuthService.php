<?php
declare(strict_types=1);

namespace App\Management;

use App\Repositories\AuditLogRepository;
use PDO;

final class OAuthService
{
    public const LEVELS = ['mirvmon:read','mirvmon:write','mirvmon:delete'];
    public readonly string $issuer;
    public readonly string $resource;

    public function __construct(private readonly PDO $pdo, string $base)
    {
        $this->issuer = rtrim($base,'/');
        $this->resource = $this->issuer.'/mcp';
    }

    public function enabled(): bool
    {
        $u = parse_url($this->issuer);
        return is_array($u) && isset($u['host'],$u['scheme'])
            && !isset($u['user']) && !isset($u['pass'])
            && !isset($u['query']) && !isset($u['fragment']) && empty($u['path'])
            && ($u['scheme']==='https' || ($u['scheme']==='http' && in_array($u['host'],['127.0.0.1','[::1]'],true)));
    }

    /** @return array<string,mixed> */
    public function metadata(bool $resource): array
    {
        $this->requireEnabled();
        if ($resource) {
            return ['resource'=>$this->resource,'authorization_servers'=>[$this->issuer],
                'scopes_supported'=>[...self::LEVELS,'offline_access'],'bearer_methods_supported'=>['header'],'resource_name'=>'MirvMon'];
        }
        return ['issuer'=>$this->issuer,'authorization_endpoint'=>$this->issuer.'/oauth/authorize',
            'token_endpoint'=>$this->issuer.'/oauth/token','registration_endpoint'=>$this->issuer.'/oauth/register',
            'revocation_endpoint'=>$this->issuer.'/oauth/revoke','scopes_supported'=>[...self::LEVELS,'offline_access'],
            'response_types_supported'=>['code'],'response_modes_supported'=>['query'],
            'grant_types_supported'=>['authorization_code','refresh_token'],
            'token_endpoint_auth_methods_supported'=>['none','client_secret_basic','client_secret_post'],
            'revocation_endpoint_auth_methods_supported'=>['none','client_secret_basic','client_secret_post'],
            'code_challenge_methods_supported'=>['S256'],'authorization_response_iss_parameter_supported'=>true,
            'client_id_metadata_document_supported'=>false];
    }

    public function challenge(): string
    {
        return $this->enabled() ? 'Bearer resource_metadata="'.$this->issuer.'/.well-known/oauth-protected-resource/mcp", scope="mirvmon:read"' : 'Bearer';
    }

    private function requireEnabled(): void
    {
        if (!$this->enabled()) throw new OAuthFailure('server_error',404);
    }

    /** @param array<string,mixed> $input */
    public static function param(array $input,string $name,string $default=''): string
    {
        $v=$input[$name]??$default;
        if (!is_string($v) || strlen($v)>8192) throw new OAuthFailure('invalid_request');
        return $v;
    }

    private static function secret(string $prefix): string
    {
        return $prefix.bin2hex(random_bytes(32));
    }

    private function scope(string $value): string
    {
        $requested = $value==='' ? [self::LEVELS[0]] : explode(' ',$value);
        if (array_diff($requested,[...self::LEVELS,'offline_access'])!==[]) throw new OAuthFailure('invalid_scope');
        $count = in_array(self::LEVELS[2],$requested,true)?3:(in_array(self::LEVELS[1],$requested,true)?2:1);
        return implode(' ',array_slice(self::LEVELS,0,$count)).(in_array('offline_access',$requested,true)?' offline_access':'');
    }

    /** @return list<string> */
    private function permissions(string $scope): array
    {
        $values=explode(' ',$scope);
        $level=in_array(self::LEVELS[2],$values,true)?3:(in_array(self::LEVELS[1],$values,true)?2:1);
        return array_values(array_filter(ManagementTokenStore::SCOPES,static fn(string $p):bool =>
            $level===3 || ($level===2 && !str_ends_with($p,':delete')) || str_ends_with($p,':read')));
    }

    private function target(string $value): void
    {
        if ($value!==$this->resource) throw new OAuthFailure('invalid_target');
    }

    private function validRedirect(string $uri): bool
    {
        if (strlen($uri)>2048 || preg_match('/[\x00-\x20\x7f\\\\]/',$uri) || filter_var($uri,FILTER_VALIDATE_URL)===false) return false;
        $u=parse_url($uri);
        if (!is_array($u) || isset($u['fragment']) || isset($u['user']) || isset($u['pass'])) return false;
        if ($u['scheme']!=='https' && !($u['scheme']==='http' && in_array($u['host'],['127.0.0.1','[::1]'],true))) return false;
        parse_str($u['query']??'',$query);
        return array_intersect(array_keys($query),['code','state','error','iss','error_description'])===[];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function register(array $input): array
    {
        $this->requireEnabled();
        $name=trim(self::param($input,'client_name','MCP client'));
        $method=self::param($input,'token_endpoint_auth_method','client_secret_basic');
        $uris=$input['redirect_uris']??null;
        $grants=$input['grant_types']??['authorization_code','refresh_token'];
        if ($name==='' || strlen($name)>100 || preg_match('/[\x00-\x1f\x7f]/',$name)
            || !in_array($method,['none','client_secret_basic','client_secret_post'],true)
            || !is_array($uris) || !array_is_list($uris) || count($uris)<1 || count($uris)>10
            || !is_array($grants) || !array_is_list($grants) || array_filter($grants,'is_string')!==$grants
            || !in_array('authorization_code',$grants,true) || array_diff($grants,['authorization_code','refresh_token'])!==[]
            || ($input['response_types']??['code'])!==['code']) throw new OAuthFailure('invalid_client_metadata');
        foreach ($uris as $uri) if (!is_string($uri)||!$this->validRedirect($uri)) throw new OAuthFailure('invalid_redirect_uri');
        $this->scope(self::param($input,'scope'));
        $this->pdo->beginTransaction();
        try {
            $this->pdo->query("SELECT pg_advisory_xact_lock(781913040)");
            if ((int)$this->pdo->query("SELECT count(*) FROM management_oauth_clients WHERE created_at > CURRENT_TIMESTAMP-INTERVAL '1 day'")->fetchColumn()>=1000)
                throw new OAuthFailure('temporarily_unavailable',429);
            $id=self::secret('mvc_');
            $secret=$method==='none'?null:self::secret('mvs_');
            $this->pdo->prepare('INSERT INTO management_oauth_clients(id,name,redirects,auth_method,secret_hash) VALUES(?,?,CAST(? AS jsonb),?,?)')
                ->execute([$id,$name,json_encode($uris,JSON_THROW_ON_ERROR),$method,$secret===null?null:hash('sha256',$secret)]);
            $this->pdo->commit();
        } catch (\Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
        $result=['client_id'=>$id,'client_id_issued_at'=>time(),'client_name'=>$name,'redirect_uris'=>$uris,
            'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code'],'token_endpoint_auth_method'=>$method];
        if ($secret!==null) $result+=['client_secret'=>$secret,'client_secret_expires_at'=>0];
        return $result;
    }

    /** @return array<string,mixed> */
    private function client(string $id): array
    {
        $q=$this->pdo->prepare('SELECT * FROM management_oauth_clients WHERE id=?');
        $q->execute([$id]); $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new OAuthFailure('invalid_client',401);
        return $row;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function authorize(array $input): array
    {
        $this->requireEnabled();
        $client=$this->client(self::param($input,'client_id'));
        $uri=self::param($input,'redirect_uri');
        $uris=json_decode((string)$client['redirects'],true,16,JSON_THROW_ON_ERROR);
        $challenge=self::param($input,'code_challenge');
        $state=self::param($input,'state');
        if (!in_array($uri,$uris,true) || self::param($input,'response_type')!=='code'
            || self::param($input,'code_challenge_method')!=='S256'
            || preg_match('/^[A-Za-z0-9_-]{43}$/D',$challenge)!==1 || strlen($state)>2048 || preg_match('/[\x00-\x1f\x7f]/',$state))
            throw new OAuthFailure('invalid_request');
        $this->target(self::param($input,'resource',$this->resource));
        return ['client_id'=>$client['id'],'client_name'=>$client['name'],'redirect_uri'=>$uri,'challenge'=>$challenge,
            'state'=>$state,'scope'=>$this->scope(self::param($input,'scope'))];
    }

    /** @param array<string,mixed> $request */
    public function grant(int $owner,array $request): string
    {
        $this->requireEnabled();
        $code=self::secret('mva_');
        $q=$this->pdo->prepare("INSERT INTO management_oauth_codes(hash,client_id,owner_id,redirect_uri,resource,scope,challenge,expires_at)
            SELECT ?,?,id,?,?,?,?,CURRENT_TIMESTAMP+INTERVAL '5 minutes' FROM users WHERE id=? AND is_active=TRUE AND role='admin'");
        $q->execute([hash('sha256',$code),$request['client_id'],$request['redirect_uri'],$this->resource,$request['scope'],$request['challenge'],$owner]);
        if ($q->rowCount()!==1) throw new OAuthFailure('access_denied',403);
        return $code;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function authenticatedClient(array $input,string $header): array
    {
        $id=self::param($input,'client_id'); $secret=self::param($input,'client_secret');
        $method=$secret===''?'none':'client_secret_post';
        if ($header!=='') {
            if ($secret!=='' || !preg_match('/^Basic ([A-Za-z0-9+\/=]+)$/Di',$header,$m)) throw new OAuthFailure('invalid_client',401);
            $raw=base64_decode($m[1],true);
            if ($raw===false||!str_contains($raw,':')) throw new OAuthFailure('invalid_client',401);
            [$bid,$secret]=array_map('urldecode',explode(':',$raw,2));
            if ($id!==''&&$id!==$bid) throw new OAuthFailure('invalid_client',401);
            $id=$bid; $method='client_secret_basic';
        }
        $client=$this->client($id);
        if ($client['auth_method']!==$method || ($method!=='none'&&!hash_equals((string)$client['secret_hash'],hash('sha256',$secret))))
            throw new OAuthFailure('invalid_client',401);
        return $client;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function token(array $input,string $header): array
    {
        $this->requireEnabled();
        $client=$this->authenticatedClient($input,$header);
        $this->target(self::param($input,'resource',$this->resource));
        $this->pdo->beginTransaction();
        try {
            $result=match(self::param($input,'grant_type')) {
                'authorization_code'=>$this->exchange($client,$input),
                'refresh_token'=>$this->rotate($client,$input),
                default=>throw new OAuthFailure('unsupported_grant_type'),
            };
            $this->pdo->commit(); return $result;
        } catch (\Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }

    /**
     * @param array<string,mixed> $client
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function exchange(array $client,array $input): array
    {
        $hash=hash('sha256',self::param($input,'code'));
        $verifier=self::param($input,'code_verifier');
        $q=$this->pdo->prepare("SELECT c.*,u.username FROM management_oauth_codes c JOIN users u ON u.id=c.owner_id
            WHERE c.hash=? AND c.expires_at>CURRENT_TIMESTAMP AND u.is_active=TRUE AND u.role='admin' FOR UPDATE OF c");
        $q->execute([$hash]); $r=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)||$r['client_id']!==$client['id']||$r['resource']!==$this->resource||$r['redirect_uri']!==self::param($input,'redirect_uri')
            ||!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$verifier)
            ||!hash_equals((string)$r['challenge'],rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=')))
            throw new OAuthFailure('invalid_grant');
        if ($r['token_id']!==null) {
            $this->invalidate((int)$r['token_id']); $this->pdo->commit(); throw new OAuthFailure('invalid_grant');
        }
        $scope=(string)$r['scope']; $access=self::secret('mvo_'); $refresh=self::secret('mvr_');
        $q=$this->pdo->prepare("INSERT INTO management_tokens(owner_user_id,name,token_hash,scopes,expires_at,
            oauth_client_id,oauth_scope,oauth_resource,oauth_refresh_hash,oauth_refresh_expires_at)
            VALUES(?,?,?,CAST(? AS jsonb),CURRENT_TIMESTAMP+INTERVAL '1 hour',?,?,?,?,CURRENT_TIMESTAMP+INTERVAL '30 days') RETURNING id");
        $q->execute([$r['owner_id'],mb_strcut('OAuth: '.$client['name'],0,100),hash('sha256',$access),
            json_encode($this->permissions($scope),JSON_THROW_ON_ERROR),$client['id'],$scope,$this->resource,hash('sha256',$refresh)]);
        $id=(int)$q->fetchColumn();
        $this->pdo->prepare('UPDATE management_oauth_codes SET token_id=? WHERE hash=?')->execute([$id,$hash]);
        (new AuditLogRepository($this->pdo))->append((int)$r['owner_id'],(string)$r['username'],'admin','management_oauth.grant','management_token',(string)$id,(string)$client['name'],'OAuth connection authorized',['scope'=>$scope]);
        return $this->result($access,$refresh,$scope);
    }

    /**
     * @param array<string,mixed> $client
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function rotate(array $client,array $input): array
    {
        $hash=hash('sha256',self::param($input,'refresh_token'));
        $q=$this->pdo->prepare("SELECT t.* FROM management_tokens t JOIN users u ON u.id=t.owner_user_id
            WHERE t.oauth_refresh_hash=? AND t.oauth_client_id=? AND t.oauth_resource=? AND t.revoked_at IS NULL
            AND t.oauth_refresh_expires_at>CURRENT_TIMESTAMP AND u.is_active=TRUE AND u.role='admin' FOR UPDATE OF t");
        $q->execute([$hash,$client['id'],$this->resource]); $r=$q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            $q=$this->pdo->prepare('SELECT t.id FROM management_oauth_used_refresh x JOIN management_tokens t ON t.id=x.token_id WHERE x.hash=? AND t.oauth_client_id=? AND t.oauth_resource=? AND x.expires_at>CURRENT_TIMESTAMP FOR UPDATE OF t');
            $q->execute([$hash,$client['id'],$this->resource]); $id=$q->fetchColumn();
            if ($id!==false) { $this->invalidate((int)$id); $this->pdo->commit(); }
            throw new OAuthFailure('invalid_grant');
        }
        $scope=array_key_exists('scope',$input)?$this->scope(self::param($input,'scope')):(string)$r['oauth_scope'];
        if (array_diff(explode(' ',$scope),explode(' ',(string)$r['oauth_scope']))!==[]) throw new OAuthFailure('invalid_scope');
        $access=self::secret('mvo_'); $refresh=self::secret('mvr_');
        $this->pdo->prepare('INSERT INTO management_oauth_used_refresh(hash,token_id,expires_at) VALUES(?,?,?)')->execute([$hash,$r['id'],$r['oauth_refresh_expires_at']]);
        $this->pdo->prepare("UPDATE management_tokens SET token_hash=?,oauth_refresh_hash=?,oauth_scope=?,scopes=CAST(? AS jsonb),expires_at=LEAST(CURRENT_TIMESTAMP+INTERVAL '1 hour',oauth_refresh_expires_at) WHERE id=?")
            ->execute([hash('sha256',$access),hash('sha256',$refresh),$scope,json_encode($this->permissions($scope),JSON_THROW_ON_ERROR),$r['id']]);
        return $this->result($access,$refresh,$scope,max(0,min(3600,strtotime((string)$r['oauth_refresh_expires_at'])-time())));
    }

    private function invalidate(int $id): void
    {
        $this->pdo->prepare('UPDATE management_tokens SET revoked_at=COALESCE(revoked_at,CURRENT_TIMESTAMP),oauth_refresh_hash=NULL WHERE id=?')->execute([$id]);
    }

    /** @param array<string,mixed> $input */
    public function revoke(array $input,string $header): void
    {
        $this->requireEnabled();
        $client=$this->authenticatedClient($input,$header);
        $hash=hash('sha256',self::param($input,'token'));
        $this->pdo->prepare('UPDATE management_tokens SET revoked_at=COALESCE(revoked_at,CURRENT_TIMESTAMP),oauth_refresh_hash=NULL WHERE oauth_client_id=? AND oauth_resource=? AND (token_hash=? OR oauth_refresh_hash=?)')
            ->execute([$client['id'],$this->resource,$hash,$hash]);
    }

    /** @return array<string,mixed> */
    private function result(string $access,string $refresh,string $scope,int $expires=3600): array
    {
        return ['access_token'=>$access,'token_type'=>'Bearer','expires_in'=>$expires,'refresh_token'=>$refresh,'scope'=>$scope];
    }
}
