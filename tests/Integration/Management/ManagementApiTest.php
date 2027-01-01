<?php

declare(strict_types=1);

namespace Tests\Integration\Management;

use App\Application\AppFactory;
use App\Application\Bootstrap;
use App\Database\ConnectionFactory;
use App\Database\Migrator;
use App\Management\ManagementTokenStore;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ManagementApiTest extends TestCase
{
    private static PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (getenv('TEST_DB_HOST') === false) {
            self::markTestSkipped('Set TEST_DB_* to run the TimescaleDB integration suite.');
        }
        self::$pdo = ConnectionFactory::connect([
            'DB_HOST' => (string) getenv('TEST_DB_HOST'),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME' => (string) getenv('TEST_DB_NAME'),
            'DB_USERNAME' => (string) getenv('TEST_DB_USERNAME'),
            'DB_PASSWORD' => (string) getenv('TEST_DB_PASSWORD'),
            'DB_SSLMODE' => (string) (getenv('TEST_DB_SSLMODE') ?: 'disable'),
        ]);
        (new Migrator(self::$pdo, dirname(__DIR__, 3) . '/migrations'))->migrate();
    }

    protected function setUp(): void
    {
        self::$pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (self::$pdo->inTransaction()) {
            self::$pdo->rollBack();
        }
    }

    public function testServerScopeAndTokenLifecycle(): void
    {
        $owner = (int) self::$pdo->query("INSERT INTO users (username, password_hash, role) VALUES ('management-test-admin', 'not-used', 'admin') RETURNING id")->fetchColumn();
        $allowed = (int) self::$pdo->query("INSERT INTO servers (name) VALUES ('allowed-server') RETURNING id")->fetchColumn();
        $denied = (int) self::$pdo->query("INSERT INTO servers (name) VALUES ('denied-server') RETURNING id")->fetchColumn();
        $store = new ManagementTokenStore(self::$pdo, new \App\Security\SecretCipher(str_repeat('k',32)));
        $token = $store->issue($owner, 'test', ['servers:read'], [$allowed], new DateTimeImmutable('+1 day'))['token'];
        $principal = $store->authenticate('Bearer ' . $token);
        self::assertNotNull($principal);
        self::assertTrue($principal->allowsServer($allowed));
        self::assertFalse($principal->allowsServer($denied));
        self::assertSame(hash('sha256', $token), self::$pdo->query('SELECT token_hash FROM management_tokens WHERE id = ' . $principal->tokenId)->fetchColumn());

        $app = AppFactory::create(Bootstrap::createContainer([
            'app_env' => 'test',
            'app_debug' => false,
            'public_base_url' => 'https://monitor.example.test',
            'app_key' => base64_encode(str_repeat('k', 32)),
            'setup_token' => str_repeat('s', 32),
            'timezone' => 'UTC',
            'trusted_proxies' => [],
            'session_name' => 'mirvmon_management_test',
            'session_secure' => false,
            'max_request_bytes' => 4096,
            'templates_path' => dirname(__DIR__, 3) . '/templates',
            'twig_cache' => false,
        ], self::$pdo));
        $factory = new ServerRequestFactory();
        $base = '/api/v1/management/servers';
        $request = fn (string $path) => $factory->createServerRequest('GET', $path)->withHeader('Authorization', 'Bearer ' . $token);
        self::assertSame(401, $app->handle($factory->createServerRequest('GET', $base))->getStatusCode());
        self::assertSame(401, $app->handle($factory->createServerRequest('GET', $base)->withHeader('Authorization', 'Bearer invalid'))->getStatusCode());

        $response = $app->handle($request($base));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$allowed], array_column($data['items'], 'id'));
        self::assertArrayNotHasKey('token_hash', $data['items'][0]);
        self::assertSame(200, $app->handle($request($base . '/' . $allowed))->getStatusCode());
        self::assertSame(404, $app->handle($request($base . '/' . $denied))->getStatusCode());
        self::assertSame(400, $app->handle($request($base)->withQueryParams(['limit' => '101']))->getStatusCode());
        self::assertSame(200, $app->handle($request($base)->withQueryParams(['after' => (string) $allowed]))->getStatusCode());
        $rpc = function (string $method, array $params = [], string $origin = '') use ($factory, $token, $app) {
            $request = $factory->createServerRequest('POST', 'https://monitor.example.test/mcp')
                ->withHeader('Authorization', 'Bearer ' . $token)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Accept', 'application/json, text/event-stream')
                ->withHeader('MCP-Protocol-Version', '2025-11-25');
            $request->getBody()->write(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR));
            if ($origin !== '') {
                $request = $request->withHeader('Origin', $origin);
            }
            return $app->handle($request);
        };
        $init = $rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        self::assertSame(200, $init->getStatusCode(), (string) $init->getBody());
        self::assertSame('', $init->getHeaderLine('Mcp-Session-Id'));
        $discovery = $rpc('tools/list');
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $tools = json_decode((string) $discovery->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['list_servers', 'get_server'], array_column($tools['result']['tools'], 'name'));
        $result = $rpc('tools/call', ['name' => 'list_servers', 'arguments' => (object) []]);
        self::assertSame(200, $result->getStatusCode(), (string) $result->getBody());
        self::assertStringContainsString('allowed-server', (string) $result->getBody());
        self::assertStringNotContainsString('denied-server', (string) $result->getBody());
        $deniedResult = $rpc('tools/call', ['name' => 'get_server', 'arguments' => ['server_id' => $denied]]);
        $deniedData = json_decode((string) $deniedResult->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($deniedData['result']['isError']);

        $modern = function (string $method,array $params=[]) use ($factory,$token,$app) {
            $request=$factory->createServerRequest('POST','https://monitor.example.test/mcp')
                ->withHeader('Authorization','Bearer '.$token)
                ->withHeader('Content-Type','application/json')
                ->withHeader('Accept','application/json, text/event-stream')
                ->withHeader('MCP-Protocol-Version','2026-07-28')->withHeader('Mcp-Method',$method);
            if (isset($params['name'])) $request=$request->withHeader('Mcp-Name',$params['name']);
            $params['_meta']=['io.modelcontextprotocol/protocolVersion'=>'2026-07-28',
                'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
            $request->getBody()->write(json_encode(['jsonrpc'=>'2.0','id'=>2,'method'=>$method,'params'=>$params],JSON_THROW_ON_ERROR));
            return $app->handle($request);
        };
        $modernTools=$modern('tools/list');
        self::assertSame(200,$modernTools->getStatusCode(),(string)$modernTools->getBody());
        $modernData=json_decode((string)$modernTools->getBody(),true,512,JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['list_servers','get_server'],array_column($modernData['result']['tools'],'name'));
        $modernResult=$modern('tools/call',['name'=>'list_servers','arguments'=>(object)[]]);
        self::assertSame(200,$modernResult->getStatusCode(),(string)$modernResult->getBody());
        self::assertStringContainsString('allowed-server',(string)$modernResult->getBody());
        self::assertStringNotContainsString('denied-server',(string)$modernResult->getBody());

        self::assertSame(403, $rpc('tools/list', [], 'https://untrusted.example.test')->getStatusCode());
        self::$pdo->exec("UPDATE management_tokens SET rate_count = 120, rate_window = date_trunc('minute', statement_timestamp()) WHERE id = " . $principal->tokenId);
        self::assertSame(429, $app->handle($request($base))->getStatusCode());
        self::assertSame(429, $rpc('tools/list')->getStatusCode());
        self::$pdo->exec("UPDATE management_tokens SET rate_count = 0 WHERE id = " . $principal->tokenId);
        self::$pdo->exec("UPDATE users SET role = 'user' WHERE id = " . $owner);
        self::assertSame(401, $app->handle($request($base))->getStatusCode());
        self::$pdo->exec("UPDATE users SET role = 'admin' WHERE id = " . $owner);
        self::$pdo->exec("UPDATE management_tokens SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 day' WHERE id = " . $principal->tokenId);
        self::assertSame(401, $app->handle($request($base))->getStatusCode());
        self::$pdo->exec("UPDATE management_tokens SET expires_at = CURRENT_TIMESTAMP + INTERVAL '1 day' WHERE id = " . $principal->tokenId);
        self::assertTrue($store->revoke($principal->tokenId, $owner));
        self::assertSame(401, $app->handle($request($base))->getStatusCode());
    }
    public function testPermanentTokensAndExplicitOwnerReveal(): void
    {
        $owner=(int)self::$pdo->query("INSERT INTO users(username,password_hash,role) VALUES('reveal-owner','not-used','admin') RETURNING id")->fetchColumn();
        $other=(int)self::$pdo->query("INSERT INTO users(username,password_hash,role) VALUES('reveal-other','not-used','admin') RETURNING id")->fetchColumn();
        $cipher=new \App\Security\SecretCipher(str_repeat('k',32));
        $store=new ManagementTokenStore(self::$pdo,$cipher);
        $issued=$store->issue($owner,'permanent fixture',['servers:read'],null,null);
        $id=$issued['id'];
        $token=$issued['token'];
        $row=self::$pdo->query('SELECT token_hash,token_encrypted,expires_at FROM management_tokens WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
        self::assertNull($row['expires_at']);
        self::assertSame(hash('sha256',$token),$row['token_hash']);
        self::assertNotSame($token,$row['token_encrypted']);
        self::assertSame($token,$cipher->decrypt($row['token_encrypted']));
        self::assertSame($token,$store->reveal($id,$owner));
        self::assertNull($store->reveal($id,$other));
        $principal=$store->authenticate('Bearer '.$token);
        self::assertNotNull($principal);
        self::assertTrue($store->consumeRequest($principal));
        $legacy=$store->issue($owner,'legacy fixture',['servers:read'],null,new DateTimeImmutable('+1 day'));
        self::$pdo->exec('UPDATE management_tokens SET token_encrypted=NULL WHERE id='.$legacy['id']);
        self::assertNotNull($store->authenticate('Bearer '.$legacy['token']));
        self::assertNull($store->reveal($legacy['id'],$owner));
        $expired=$store->issue($owner,'expired fixture',['servers:read'],null,new DateTimeImmutable('+1 day'));
        self::$pdo->exec("UPDATE management_tokens SET expires_at=CURRENT_TIMESTAMP-INTERVAL '1 day' WHERE id=".$expired['id']);
        self::assertNull($store->reveal($expired['id'],$owner));
        self::assertNull($store->authenticate('Bearer '.$expired['token']));

        $container=Bootstrap::createContainer([
            'app_env'=>'test','app_debug'=>false,'public_base_url'=>'https://monitor.example.test',
            'app_key'=>base64_encode(str_repeat('k',32)),'setup_token'=>str_repeat('s',32),
            'timezone'=>'UTC','trusted_proxies'=>[],'session_name'=>'mirvmon_management_test',
            'session_secure'=>false,'max_request_bytes'=>4096,
            'templates_path'=>dirname(__DIR__,3).'/templates','twig_cache'=>false,
        ],self::$pdo);
        $twig=$container->get(\Slim\Views\Twig::class);
        $previous=$_SESSION??[];
        $_SESSION=['user_id'=>$owner,'username'=>'reveal-owner','role'=>'admin'];
        $twig->getEnvironment()->addGlobal('session',$_SESSION);
        $twig->getEnvironment()->addGlobal('csrf',['name_key'=>'csrf_name','value_key'=>'csrf_value','name'=>'fixture','value'=>'fixture']);
        $controller=new \App\Management\TokenAdminController(self::$pdo,$store,$twig,
            $container->get(\App\I18n\Translator::class),$container->get(\App\Services\PublicUrlResolver::class));
        $factory=new ServerRequestFactory();
        $responseFactory=new \Slim\Psr7\Factory\ResponseFactory();
        try {
            $page=$controller->index($factory->createServerRequest('GET','https://monitor.example.test/admin/api-tokens'),$responseFactory->createResponse());
            $html=(string)$page->getBody();
            self::assertSame(200,$page->getStatusCode());
            self::assertSame('no-store',$page->getHeaderLine('Cache-Control'));
            self::assertStringContainsString('data-bs-target="#management-create-modal"',$html);
            self::assertStringContainsString('data-bs-target="#management-instructions-modal"',$html);
            self::assertStringContainsString('min="0" max="365"',$html);
            self::assertStringContainsString('https://monitor.example.test/mcp',$html);
            self::assertStringContainsString('YOUR_MIRVMON_TOKEN',$html);
            self::assertStringContainsString('/admin/api-tokens/'.$id.'/reveal',$html);
            self::assertStringNotContainsString('/admin/api-tokens/'.$legacy['id'].'/reveal',$html);
            self::assertStringNotContainsString($token,$html);
            self::assertStringNotContainsString($row['token_encrypted'],$html);
            $request=$factory->createServerRequest('POST','https://monitor.example.test/admin/api-tokens/'.$id.'/reveal');
            $reveal=$controller->reveal($request,$responseFactory->createResponse(),(string)$id);
            self::assertSame(200,$reveal->getStatusCode());
            self::assertSame('no-store',$reveal->getHeaderLine('Cache-Control'));
            self::assertStringContainsString($token,(string)$reveal->getBody());
            self::assertStringContainsString('id="management-credential-modal"',(string)$reveal->getBody());
            self::assertSame(1,(int)self::$pdo->query("SELECT count(*) FROM audit_log WHERE action='management_token.reveal' AND object_id='".$id."'")->fetchColumn());
            $_SESSION['user_id']=$other;
            $denied=$controller->reveal($request,$responseFactory->createResponse(),(string)$id);
            self::assertSame(404,$denied->getStatusCode());
            self::assertStringNotContainsString($token,(string)$denied->getBody());
        } finally {
            $_SESSION=$previous;
        }
        self::assertTrue($store->revoke($id,$owner));
        self::assertNull($store->authenticate('Bearer '.$token));
        self::assertNull($store->reveal($id,$owner));
        self::assertNull(self::$pdo->query('SELECT token_encrypted FROM management_tokens WHERE id='.$id)->fetchColumn());
    }

    public function testInventoryWritesShareAuthorizationIdempotencyAndAudit(): void
    {
        $owner = (int) self::$pdo->query("INSERT INTO users (username,password_hash,role) VALUES ('inventory-admin','not-used','admin') RETURNING id")->fetchColumn();
        $store = new ManagementTokenStore(self::$pdo, new \App\Security\SecretCipher(str_repeat('k',32)));
        $token = $store->issue($owner, 'inventory', ManagementTokenStore::SCOPES, null, new DateTimeImmutable('+1 day'))['token'];
        $container = Bootstrap::createContainer([
            'app_env'=>'test','app_debug'=>false,'public_base_url'=>'https://monitor.example.test',
            'app_key'=>base64_encode(str_repeat('k',32)),'setup_token'=>str_repeat('s',32),
            'timezone'=>'UTC','trusted_proxies'=>[],'session_name'=>'mirvmon_management_test',
            'session_secure'=>false,'max_request_bytes'=>4096,
            'templates_path'=>dirname(__DIR__,3).'/templates','twig_cache'=>false,
        ], self::$pdo);
        $artifactDir = sys_get_temp_dir().'/mirvmon-management-fixture-'.bin2hex(random_bytes(6));
        mkdir($artifactDir,0700);
        $manifest = ['version'=>'v0.4.3','artifacts'=>[]];
        foreach (['linux-amd64'=>'mirvmon-agent-linux-amd64','windows-amd64'=>'mirvmon-agent-windows-amd64.exe','windows-legacy-amd64'=>'mirvmon-agent-windows-legacy-amd64.exe'] as $key=>$filename) {
            file_put_contents($artifactDir.'/'.$filename,'test-artifact');
            $manifest['artifacts'][$key]=['filename'=>$filename,'sha256'=>hash('sha256','test-artifact'),'size'=>13,'content_type'=>'application/octet-stream'];
        }
        file_put_contents($artifactDir.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
        $catalog = \App\Services\AgentArtifactCatalog::load($artifactDir);
        $container->set(\App\Services\AgentArtifactCatalog::class, static fn() => $catalog);
        $app = AppFactory::create($container);
        try {
        $factory = new ServerRequestFactory();
        $send = function (string $method, string $path, array $body = [], ?string $credential = null) use ($app,$factory,$token) {
            $r = $factory->createServerRequest($method,'https://monitor.example.test/api/v1/management'.$path)
                ->withHeader('Authorization','Bearer '.($credential ?? $token))->withHeader('Content-Type','application/json');
            $r->getBody()->write(json_encode($body,JSON_THROW_ON_ERROR));
            return $app->handle($r);
        };
        $decode = static fn ($response) => json_decode((string)$response->getBody(),true,512,JSON_THROW_ON_ERROR);
        $group = $send('POST','/groups',['name'=>'Fixture group','request_key'=>'create-group']);
        self::assertSame(201,$group->getStatusCode(),(string)$group->getBody());
        $groupId = $decode($group)['id'];
        $payload = ['name'=>'Fixture server','group_id'=>$groupId,'address'=>'fixture.example.test','request_key'=>'create-server'];
        $created = $send('POST','/servers',$payload);
        self::assertSame(201,$created->getStatusCode(),(string)$created->getBody());
        $id = $decode($created)['id'];
        self::assertSame($id,$decode($send('POST','/servers',$payload))['id']);
        self::assertSame(409,$send('POST','/servers',array_replace($payload,['name'=>'different']))->getStatusCode());
        self::assertSame(1,(int)self::$pdo->query('SELECT count(*) FROM agent_configs WHERE server_id='.$id)->fetchColumn());
        self::assertSame(1,(int)self::$pdo->query("SELECT count(*) FROM audit_log WHERE action='management.create_server' AND object_id='".$id."'")->fetchColumn());
        $restricted = $store->issue($owner,'limited',['servers:read','servers:write','servers:delete'],[$id],new DateTimeImmutable('+1 day'))['token'];
        $other = (int) self::$pdo->query("INSERT INTO servers (name) VALUES ('another fixture') RETURNING id")->fetchColumn();
        self::assertSame(404,$send('PATCH','/servers/'.$other,['name'=>'blocked','request_key'=>'block'],$restricted)->getStatusCode());
        self::assertSame(403,$send('POST','/servers',['name'=>'blocked','request_key'=>'block'],$restricted)->getStatusCode());
        self::assertSame(403,$send('GET','/groups',[],$restricted)->getStatusCode());
        self::assertSame(403,$send('PATCH','/servers/'.$id,['group_id'=>null,'request_key'=>'move'],$restricted)->getStatusCode());
        $patch = $send('PATCH','/servers/'.$id,['description'=>'new description','request_key'=>'patch'],$restricted);
        self::assertSame(200,$patch->getStatusCode(),(string)$patch->getBody());
        self::assertSame('Fixture server',$decode($patch)['name']);
        self::assertSame('fixture.example.test',$decode($patch)['address']);
        self::assertSame('new description',$decode($patch)['description']);
        $rpc = function (string $method, array $params = []) use ($app,$factory,$token) {
            $r = $factory->createServerRequest('POST','https://monitor.example.test/mcp')
                ->withHeader('Authorization','Bearer '.$token)->withHeader('Content-Type','application/json')
                ->withHeader('Accept','application/json, text/event-stream')->withHeader('MCP-Protocol-Version','2025-11-25');
            $r->getBody()->write(json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params],JSON_THROW_ON_ERROR));
            return $app->handle($r);
        };
        $toolNames = [];
        $cursor = null;
        do {
            $tools = $decode($rpc('tools/list',$cursor === null ? [] : ['cursor'=>$cursor]));
            array_push($toolNames,...array_column($tools['result']['tools'],'name'));
            $cursor = $tools['result']['nextCursor'] ?? null;
        } while ($cursor !== null && count($toolNames) <= 100);
        self::assertCount(60,array_unique($toolNames));
        self::assertContains('create_server',$toolNames);
        self::assertContains('send_notification',$toolNames);
        $replay = $decode($rpc('tools/call',['name'=>'create_server','arguments'=>$payload]));
        self::assertFalse($replay['result']['isError'],json_encode($replay));
        self::assertSame($id,$replay['result']['structuredContent']['id']);
        $mcpPatch = $decode($rpc('tools/call',['name'=>'update_group','arguments'=>['id'=>$groupId,'name'=>'Renamed','request_key'=>'patch-group']]));
        self::assertFalse($mcpPatch['result']['isError'],json_encode($mcpPatch));
        self::assertSame('Renamed',$mcpPatch['result']['structuredContent']['name']);
        $snapshot = self::$pdo->prepare("INSERT INTO process_snapshots(sample_time,server_id,sample_id,processes)
            VALUES(CURRENT_TIMESTAMP,:id,'00000000-0000-4000-8000-000000000031',CAST(:processes AS jsonb))");
        $snapshot->execute(['id'=>$id,'processes'=>json_encode(['top_cpu'=>[['pid'=>42,'name'=>'fixture','command'=>'fixture-private-argument','value'=>12.5]],'top_memory'=>[]],JSON_THROW_ON_ERROR)]);
        self::$pdo->exec("INSERT INTO service_status(server_id,service_name,status) VALUES (".$id.",'nginx','running')");
        $processes = $send('GET','/servers/'.$id.'/processes');
        self::assertSame(200,$processes->getStatusCode(),(string)$processes->getBody());
        self::assertSame(42,$decode($processes)['top_cpu'][0]['pid']);
        self::assertStringNotContainsString('fixture-private-argument',(string)$processes->getBody());
        self::assertArrayNotHasKey('command',$decode($processes)['top_cpu'][0]);
        self::assertSame(403,$send('GET','/servers/'.$id.'/processes',[],$restricted)->getStatusCode());
        $diagnostic = $store->issue($owner,'diagnostic',['diagnostics:read','agents:read'],[$id],new DateTimeImmutable('+1 day'))['token'];
        self::assertSame(404,$send('GET','/servers/'.$other.'/processes',[],$diagnostic)->getStatusCode());
        self::assertSame('nginx',$decode($send('GET','/servers/'.$id.'/services',[],$diagnostic))['items'][0]['service_name']);
        self::assertSame(60,$decode($send('GET','/servers/'.$id.'/agent/config',[],$diagnostic))['interval_seconds']);
        self::assertArrayNotHasKey('token_hash',$decode($send('GET','/servers/'.$id.'/agent/status',[],$diagnostic)));
        $metricRequest = $factory->createServerRequest('GET','https://monitor.example.test/api/v1/management/servers/'.$id.'/metrics')
            ->withHeader('Authorization','Bearer '.$diagnostic)->withQueryParams(['metric'=>'cpu_load','period'=>'1h']);
        $metricResponse = $app->handle($metricRequest);
        self::assertSame(200,$metricResponse->getStatusCode(),(string)$metricResponse->getBody());
        self::assertSame('raw',$decode($metricResponse)['source']);
        self::assertSame(400,$app->handle($metricRequest->withQueryParams(['metric'=>'cpu_load','period'=>'invalid']))->getStatusCode());
        $mcpProcesses = $decode($rpc('tools/call',['name'=>'get_processes','arguments'=>['id'=>$id]]));
        self::assertFalse($mcpProcesses['result']['isError'],json_encode($mcpProcesses));
        self::assertSame(42,$mcpProcesses['result']['structuredContent']['top_cpu'][0]['pid']);
        self::assertStringNotContainsString('fixture-private-argument',json_encode($mcpProcesses));
        $configPath = '/servers/'.$id.'/agent/config';
        $configToken = $store->issue($owner,'config',['agents:configure','thresholds:write','agents:update'],[$id],new DateTimeImmutable('+1 day'))['token'];
        self::assertSame(403,$send('PATCH',$configPath,['interval_seconds'=>120,'request_key'=>'cfg'],$diagnostic)->getStatusCode());
        self::assertSame(404,$send('PATCH','/servers/'.$other.'/agent/config',['interval_seconds'=>120,'request_key'=>'cfg'],$configToken)->getStatusCode());
        self::assertSame(400,$send('PATCH',$configPath,['interval_seconds'=>2,'request_key'=>'cfg'],$configToken)->getStatusCode());
        $cfg = $send('PATCH',$configPath,['interval_seconds'=>120,'monitor_services'=>['nginx','postgresql'],'request_key'=>'cfg'],$configToken);
        self::assertSame(200,$cfg->getStatusCode(),(string)$cfg->getBody());
        self::assertSame(120,$decode($cfg)['interval_seconds']);
        self::assertSame(['nginx','postgresql'],$decode($cfg)['monitor_services']);
        self::assertSame(400,$send('PATCH',$configPath,['website_probe_enabled'=>true,'request_key'=>'unsafe'],$configToken)->getStatusCode());
        $servicesPath = '/servers/'.$id.'/agent/services';
        self::assertSame(200,$send('POST',$servicesPath,['service'=>'ssh','request_key'=>'add-service'],$configToken)->getStatusCode());
        self::assertSame(400,$send('DELETE',$servicesPath,['service'=>'nginx','request_key'=>'remove-service'],$configToken)->getStatusCode());
        self::assertSame(200,$send('DELETE',$servicesPath,['service'=>'nginx','confirmed'=>true,'request_key'=>'remove-service'],$configToken)->getStatusCode());
        self::assertSame(['postgresql','ssh'],$decode($send('GET',$servicesPath))['items']);
        self::assertSame(120,$decode($send('GET',$configPath))['interval_seconds']);
        $thresholdPath = '/servers/'.$id.'/thresholds';
        self::assertSame(400,$send('PUT',$thresholdPath,['metric'=>'cpu_load','warning'=>95,'critical'=>80,'request_key'=>'bad-threshold'],$configToken)->getStatusCode());
        $set = $send('PUT',$thresholdPath,['metric'=>'cpu_load','warning'=>72.5,'critical'=>90,'duration'=>60,'request_key'=>'threshold'],$configToken);
        self::assertSame(200,$set->getStatusCode(),(string)$set->getBody());
        self::assertSame(72.5,$decode($set)['warning']);
        self::assertSame(200,$send('PUT',$thresholdPath,['metric'=>'ram_used','warning'=>75,'critical'=>95,'request_key'=>'ram-threshold'],$configToken)->getStatusCode());
        self::assertSame(2,count($decode($send('GET',$thresholdPath))['items']));
        self::assertSame(400,$send('DELETE',$thresholdPath,['metric'=>'cpu_load','request_key'=>'delete-threshold'],$configToken)->getStatusCode());
        self::assertSame(200,$send('DELETE',$thresholdPath,['metric'=>'cpu_load','confirmed'=>true,'request_key'=>'delete-threshold'],$configToken)->getStatusCode());
        self::assertSame('ram_used',$decode($send('GET',$thresholdPath))['items'][0]['name']);
        $mcpCfg = $decode($rpc('tools/call',['name'=>'update_agent_config','arguments'=>['id'=>$id,'enabled'=>false,'request_key'=>'disable-agent']]));
        self::assertFalse($mcpCfg['result']['isError'],json_encode($mcpCfg));
        self::assertFalse($mcpCfg['result']['structuredContent']['enabled']);
        self::assertSame(120,$mcpCfg['result']['structuredContent']['interval_seconds']);
        $updatePath = '/servers/'.$id.'/agent/update';
        self::assertSame(400,$send('POST',$updatePath,['request_key'=>'update'],$configToken)->getStatusCode());
        self::assertSame(409,$send('POST',$updatePath,['confirmed'=>true,'request_key'=>'update'],$configToken)->getStatusCode());
        $fixture = self::$pdo->prepare("UPDATE servers SET agent_version='v0.4.2',agent_artifact='linux-amd64',agent_capabilities=CAST(:capabilities AS jsonb) WHERE id=:id");
        $fixture->execute(['id'=>$id,'capabilities'=>'["self_update_v1"]']);
        $queued = $send('POST',$updatePath,['confirmed'=>true,'request_key'=>'update'],$configToken);
        self::assertSame(200,$queued->getStatusCode(),(string)$queued->getBody());
        self::assertSame('v0.4.3',$decode($queued)['target_version']);
        self::assertSame($decode($queued)['command_id'],$decode($send('POST',$updatePath,['confirmed'=>true,'request_key'=>'update'],$configToken))['command_id']);
        self::assertSame(409,$send('POST',$updatePath,['confirmed'=>true,'request_key'=>'another-update'],$configToken)->getStatusCode());
        self::assertSame('pending',$decode($send('GET',$updatePath))['state']);
        $siteId = (int)self::$pdo->query("INSERT INTO websites(name) VALUES ('visible site') RETURNING id")->fetchColumn();
        $hiddenSite = (int)self::$pdo->query("INSERT INTO websites(name) VALUES ('hidden site') RETURNING id")->fetchColumn();
        $endpoint = self::$pdo->prepare("INSERT INTO website_endpoints(website_id,name,url,is_primary,tls_expiry_enabled)
            VALUES(:id,'main',:url,TRUE,TRUE) RETURNING id");
        $endpoint->execute(['id'=>$siteId,'url'=>'https://visible.example.test/private-path?api_key=fixture-secret']);
        $endpointId = (int)$endpoint->fetchColumn();
        $endpoint->execute(['id'=>$hiddenSite,'url'=>'https://hidden.example.test/']);
        $hiddenEndpoint = (int)$endpoint->fetchColumn();
        $target = self::$pdo->prepare("INSERT INTO website_tls_targets(website_id,endpoint_id,hostname,port,source)
            VALUES(:id,:endpoint,:hostname,443,'configured') RETURNING id");
        $target->execute(['id'=>$siteId,'endpoint'=>$endpointId,'hostname'=>'visible.example.test']);
        $targetId = (int)$target->fetchColumn();
        $target->execute(['id'=>$hiddenSite,'endpoint'=>$hiddenEndpoint,'hostname'=>'hidden.example.test']);
        $target->fetchColumn();
        self::$pdo->exec("INSERT INTO website_tls_state(tls_target_id,status,not_after,checked_at) VALUES (".$targetId.",'warning',CURRENT_TIMESTAMP+INTERVAL '10 days',CURRENT_TIMESTAMP)");
        $siteToken = $store->issue($owner,'site-only',['websites:read','certificates:read'],null,new DateTimeImmutable('+1 day'),[$siteId])['token'];
        $siteList = $send('GET','/websites',[],$siteToken);
        self::assertSame(200,$siteList->getStatusCode(),(string)$siteList->getBody());
        self::assertSame([$siteId],array_column($decode($siteList)['items'],'id'));
        self::assertSame(404,$send('GET','/websites/'.$hiddenSite,[],$siteToken)->getStatusCode());
        self::assertSame(200,$send('GET','/websites/'.$siteId,[],$siteToken)->getStatusCode());
        self::assertSame(403,$send('GET','/servers',[],$siteToken)->getStatusCode());
        $ends = $send('GET','/websites/'.$siteId.'/endpoints',[],$siteToken);
        self::assertSame(200,$ends->getStatusCode(),(string)$ends->getBody());
        self::assertSame('https://visible.example.test',$decode($ends)['items'][0]['origin']);
        self::assertStringNotContainsString('fixture-secret',(string)$ends->getBody());
        self::assertStringNotContainsString('private-path',(string)$ends->getBody());
        $certs = $send('GET','/certificates',[],$siteToken);
        self::assertSame(200,$certs->getStatusCode(),(string)$certs->getBody());
        self::assertSame([$targetId],array_column($decode($certs)['items'],'id'));
        self::assertSame(10,$decode($certs)['items'][0]['days_remaining']);
        self::assertSame(404,$send('GET','/websites/'.$hiddenSite.'/certificates',[],$siteToken)->getStatusCode());
        self::assertSame(403,$send('GET','/websites',[],$diagnostic)->getStatusCode());
        $siteRpc = $decode($rpc('tools/call',['name'=>'list_certificates','arguments'=>['id'=>$siteId]]));
        self::assertFalse($siteRpc['result']['isError'],json_encode($siteRpc));
        self::assertSame($targetId,$siteRpc['result']['structuredContent']['items'][0]['id']);
        $websiteWrite = $store->issue($owner,'site writer',['websites:read','websites:write','websites:delete','checks:execute'],null,new DateTimeImmutable('+1 day'))['token'];
        $createSite = ['name'=>'Internal service','url'=>'http://192.168.10.15:8080/health','request_key'=>'create-internal-site'];
        $siteResponse = $send('POST','/websites',$createSite,$websiteWrite);
        self::assertSame(201,$siteResponse->getStatusCode(),(string)$siteResponse->getBody());
        $managedSite = $decode($siteResponse)['id'];
        $sitePath = '/websites/'.$managedSite;
        self::assertSame($managedSite,$decode($send('POST','/websites',$createSite,$websiteWrite))['id']);
        self::assertSame(409,$send('POST','/websites',array_replace($createSite,['name'=>'another']),$websiteWrite)->getStatusCode());
        self::assertSame(403,$send('POST','/websites',$createSite,$siteToken)->getStatusCode());
        self::assertSame(404,$send('GET',$sitePath,[],$siteToken)->getStatusCode());
        $limitedSite = $store->issue($owner,'limited site',['websites:read','websites:write','websites:delete','checks:execute'],null,new DateTimeImmutable('+1 day'),[$managedSite])['token'];
        self::assertSame(403,$send('POST','/websites',$createSite,$limitedSite)->getStatusCode());
        self::assertSame(404,$send('PATCH','/websites/'.$siteId,['name'=>'blocked','request_key'=>'patch-site'],$limitedSite)->getStatusCode());
        $primary = $decode($send('GET',$sitePath.'/endpoints',[],$limitedSite))['items'][0];
        self::assertSame('http://192.168.10.15:8080',$primary['origin']);
        self::assertSame(200,$send('PATCH',$sitePath,['tls_warning_days'=>21,'tls_critical_days'=>7,'request_key'=>'patch-site'],$limitedSite)->getStatusCode());
        $newEndpoint = $send('POST',$sitePath.'/endpoints',['name'=>'IPv6 loopback','url'=>'http://[::1]:9090/health','request_key'=>'add-endpoint'],$limitedSite);
        self::assertSame(201,$newEndpoint->getStatusCode(),(string)$newEndpoint->getBody());
        $newEndpointId = $decode($newEndpoint)['endpoint_id'];
        self::assertSame(2,count($decode($send('GET',$sitePath.'/endpoints',[],$limitedSite))['items']));
        self::assertSame(400,$send('POST',$sitePath.'/endpoints',['name'=>'invalid','url'=>'file:///tmp/test','request_key'=>'bad-endpoint'],$limitedSite)->getStatusCode());
        self::assertSame(404,$send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$endpointId,'name'=>'blocked','request_key'=>'foreign-endpoint'],$limitedSite)->getStatusCode());
        $mcpSitePatch = $decode($rpc('tools/call',['name'=>'update_endpoint','arguments'=>['id'=>$managedSite,'endpoint_id'=>$newEndpointId,'url'=>'http://localhost:9000/health','is_primary'=>true,'request_key'=>'patch-endpoint']]));
        self::assertFalse($mcpSitePatch['result']['isError'],json_encode($mcpSitePatch));
        self::assertSame(400,$send('DELETE',$sitePath.'/endpoints',['endpoint_id'=>$newEndpointId,'confirmed'=>true,'request_key'=>'remove-primary'],$limitedSite)->getStatusCode());
        self::assertSame(400,$send('DELETE',$sitePath.'/endpoints',['endpoint_id'=>$primary['id'],'request_key'=>'remove-endpoint'],$limitedSite)->getStatusCode());
        self::assertSame(200,$send('DELETE',$sitePath.'/endpoints',['endpoint_id'=>$primary['id'],'confirmed'=>true,'request_key'=>'remove-endpoint'],$limitedSite)->getStatusCode());
        $websiteRepo = $container->get(\App\Repositories\WebsiteRepository::class);
        $validator = $container->get(\App\Services\WebsiteEndpointValidator::class);
        $secretEndpoint = $websiteRepo->addEndpoint($managedSite,$validator->validate(['name'=>'Authenticated fixture','url'=>'https://auth.example.test/','auth_type'=>'bearer','auth_secret'=>'fixture-auth-secret','headers'=>[['name'=>'X-Test','value'=>'fixture-header-secret']]]));
        $safePatch = $send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$secretEndpoint,'timeout_seconds'=>25,'request_key'=>'safe-secret-patch'],$limitedSite);
        self::assertSame(200,$safePatch->getStatusCode(),(string)$safePatch->getBody());
        self::assertSame('fixture-auth-secret',$websiteRepo->endpointForCheck($secretEndpoint)['auth_secret']);
        self::assertSame(400,$send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$secretEndpoint,'url'=>'https://changed.example.test/','request_key'=>'change-secret-url'],$limitedSite)->getStatusCode());
        self::assertSame('https://auth.example.test/',$websiteRepo->endpointForCheck($secretEndpoint)['url']);
        $cleared = $send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$secretEndpoint,'url'=>'https://changed.example.test/','clear_credentials'=>true,'request_key'=>'change-secret-url'],$limitedSite);
        self::assertSame(200,$cleared->getStatusCode(),(string)$cleared->getBody());
        self::assertNull($websiteRepo->endpointForCheck($secretEndpoint)['auth_secret']);
        self::assertSame([],$websiteRepo->endpointForCheck($secretEndpoint)['headers']);
        $assertions = ['endpoint_id'=>$newEndpointId,'content_checks'=>[
            ['kind'=>'page_text','needle'=>'Healthy'],
            ['kind'=>'css','selector'=>'#health','needle'=>'OK']
        ],'request_key'=>'configure-assertions'];
        $configured = $send('PATCH',$sitePath.'/endpoints',$assertions,$limitedSite);
        self::assertSame(200,$configured->getStatusCode(),(string)$configured->getBody());
        self::assertEquals($decode($configured),$decode($send('PATCH',$sitePath.'/endpoints',$assertions,$limitedSite)));
        $details = $decode($send('GET',$sitePath.'/endpoints',[],$limitedSite));
        $checked = array_values(array_filter($details['items'],static fn(array $e):bool => $e['id']===$newEndpointId))[0];
        self::assertSame(2,$checked['content_check_count']);
        self::assertFalse($checked['has_auth']);
        self::assertFalse($checked['has_headers']);
        self::assertSame(400,$send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$newEndpointId,'method'=>'HEAD','request_key'=>'head-with-assertions'],$limitedSite)->getStatusCode());
        self::assertSame(400,$send('PATCH',$sitePath.'/endpoints',['endpoint_id'=>$newEndpointId,'content_checks'=>[['kind'=>'css','selector'=>123,'needle'=>'OK']],'request_key'=>'invalid-selector'],$limitedSite)->getStatusCode());
        $clearChecks = $decode($rpc('tools/call',['name'=>'update_endpoint','arguments'=>[
            'id'=>$managedSite,'endpoint_id'=>$newEndpointId,'content_checks'=>[],'method'=>'HEAD','request_key'=>'clear-assertions']]));
        self::assertFalse($clearChecks['result']['isError'],json_encode($clearChecks));
        self::assertSame(403,$send('POST',$sitePath.'/check',['request_key'=>'check'],$siteToken)->getStatusCode());
        $queued = $send('POST',$sitePath.'/check',['request_key'=>'check'],$limitedSite);
        self::assertSame(200,$queued->getStatusCode(),(string)$queued->getBody());
        self::assertGreaterThan(0,$decode($queued)['queued']);
        self::assertSame($decode($queued),$decode($send('POST',$sitePath.'/check',['request_key'=>'check'],$limitedSite)));
        self::assertSame(400,$send('POST',$sitePath.'/pause',['request_key'=>'pause'],$limitedSite)->getStatusCode());
        self::assertSame(200,$send('POST',$sitePath.'/pause',['confirmed'=>true,'request_key'=>'pause'],$limitedSite)->getStatusCode());
        self::assertFalse($decode($send('GET',$sitePath,[],$limitedSite))['is_active']);
        self::assertSame(0,$decode($send('POST',$sitePath.'/check',['request_key'=>'paused-check'],$limitedSite))['queued']);
        self::assertSame(200,$send('POST',$sitePath.'/resume',['request_key'=>'resume'],$limitedSite)->getStatusCode());
        self::assertTrue($decode($send('GET',$sitePath,[],$limitedSite))['is_active']);
        // Fixture servers are not connected to real agents.
        self::$pdo->prepare("UPDATE servers SET agent_capabilities=CAST(:capabilities AS jsonb) WHERE id IN (".$id.",".$other.")")->execute(['capabilities'=>'["website_probe_v1"]']);
        self::$pdo->exec("UPDATE agent_configs SET enabled=TRUE WHERE server_id=".$id);
        self::$pdo->exec("INSERT INTO agent_configs(server_id,enabled,website_probe_enabled) VALUES (".$other.",TRUE,TRUE)");
        $probeToken = $store->issue($owner,'probe manager',['probes:read','probes:write'],[$id],new DateTimeImmutable('+1 day'),[$managedSite])['token'];
        $probePath = '/servers/'.$id.'/agent/probe';
        self::assertSame(400,$send('PATCH',$probePath,['enabled'=>true,'request_key'=>'enable-probe'],$probeToken)->getStatusCode());
        $enabledProbe = $send('PATCH',$probePath,['enabled'=>true,'confirmed'=>true,'request_key'=>'enable-probe'],$probeToken);
        self::assertSame(200,$enabledProbe->getStatusCode(),(string)$enabledProbe->getBody());
        self::assertTrue($decode($enabledProbe)['enabled']);
        self::assertSame([$id],array_column($decode($send('GET','/probes',[],$probeToken))['items'],'id'));
        self::assertSame(403,$send('PUT',$sitePath.'/probes',['agent_ids'=>[$id],'quorum'=>2,'request_key'=>'no-permission'],$limitedSite)->getStatusCode());
        self::assertSame(403,$send('PUT',$sitePath.'/probes',['agent_ids'=>[$other],'quorum'=>2,'request_key'=>'outside-probe'],$probeToken)->getStatusCode());
        self::assertSame(400,$send('PUT',$sitePath.'/probes',['agent_ids'=>[$id],'quorum'=>3,'request_key'=>'invalid-quorum'],$probeToken)->getStatusCode());
        $assigned = $send('PUT',$sitePath.'/probes',['agent_ids'=>[$id],'quorum'=>2,'request_key'=>'assign-probe'],$probeToken);
        self::assertSame(200,$assigned->getStatusCode(),(string)$assigned->getBody());
        self::assertSame([$id],$decode($assigned)['agent_ids']);
        self::assertSame(2,$decode($assigned)['probe_quorum']);
        self::assertEquals($decode($assigned),$decode($send('PUT',$sitePath.'/probes',['agent_ids'=>[$id],'quorum'=>2,'request_key'=>'assign-probe'],$probeToken)));
        $partialProbeToken = $store->issue($owner,'partial probe',['probes:read','probes:write'],[$other],new DateTimeImmutable('+1 day'),[$managedSite])['token'];
        $partialProbe = $decode($send('GET',$sitePath.'/probes',[],$partialProbeToken));
        self::assertTrue($partialProbe['partial']);
        self::assertSame([],$partialProbe['agent_ids']);
        self::assertSame(403,$send('PUT',$sitePath.'/probes',['agent_ids'=>[],'quorum'=>1,'request_key'=>'remove-hidden-probe'],$partialProbeToken)->getStatusCode());
        $wrongSiteProbeToken = $store->issue($owner,'wrong site',['probes:write'],[$id],new DateTimeImmutable('+1 day'),[$siteId])['token'];
        self::assertSame(403,$send('PATCH',$probePath,['enabled'=>false,'confirmed'=>true,'request_key'=>'disable-probe'],$wrongSiteProbeToken)->getStatusCode());
        $mcpProbe = $decode($rpc('tools/call',['name'=>'get_website_probe_config','arguments'=>['id'=>$managedSite]]));
        self::assertFalse($mcpProbe['result']['isError'],json_encode($mcpProbe));
        self::assertSame([$id],$mcpProbe['result']['structuredContent']['agent_ids']);
        $disabledProbe = $send('PATCH',$probePath,['enabled'=>false,'confirmed'=>true,'request_key'=>'disable-probe'],$probeToken);
        self::assertSame(200,$disabledProbe->getStatusCode(),(string)$disabledProbe->getBody());
        self::assertSame(1,$decode($disabledProbe)['removed_assignments']);
        $remaining = $decode($send('GET',$sitePath.'/probes',[],$probeToken));
        self::assertSame([],$remaining['agent_ids']);
        self::assertSame(1,$remaining['probe_quorum']);
        $opsToken = $store->issue($owner,'operations',['incidents:read','incidents:manage','observations:read','observations:manage','maintenance:read','maintenance:manage'],[$id],new DateTimeImmutable('+1 day'),[$managedSite])['token'];
        $alert = (int) self::$pdo->query("INSERT INTO alerts(server_id,kind,subject,severity) VALUES (".$id.",'service','fixture service','warning') RETURNING id")->fetchColumn();
        $hiddenAlert = (int) self::$pdo->query("INSERT INTO alerts(server_id,kind,subject,severity) VALUES (".$other.",'service','hidden service','critical') RETURNING id")->fetchColumn();
        $siteAlert = (int) self::$pdo->query("INSERT INTO alerts(website_id,kind,subject,severity) VALUES (".$managedSite.",'website_http','fixture site','critical') RETURNING id")->fetchColumn();
        $hiddenSiteAlert = (int) self::$pdo->query("INSERT INTO alerts(website_id,kind,subject,severity) VALUES (".$hiddenSite.",'website_http','hidden site','critical') RETURNING id")->fetchColumn();
        $incidents = $send('GET','/incidents',[],$opsToken);
        self::assertSame(200,$incidents->getStatusCode(),(string)$incidents->getBody());
        self::assertEqualsCanonicalizing([$alert,$siteAlert],array_column($decode($incidents)['items'],'id'));
        self::assertSame(404,$send('GET','/incidents/'.$hiddenAlert,[],$opsToken)->getStatusCode());
        self::assertSame(404,$send('GET','/incidents/'.$hiddenSiteAlert,[],$opsToken)->getStatusCode());
        self::assertSame(403,$send('GET','/incidents',[],$limitedSite)->getStatusCode());
        self::assertSame(400,$send('POST','/incidents/'.$alert.'/resolve',['request_key'=>'resolve'],$opsToken)->getStatusCode());
        self::assertSame(404,$send('POST','/incidents/'.$hiddenAlert.'/resolve',['confirmed'=>true,'request_key'=>'resolve'],$opsToken)->getStatusCode());
        $resolved = $send('POST','/incidents/'.$alert.'/resolve',['confirmed'=>true,'request_key'=>'resolve'],$opsToken);
        self::assertSame(200,$resolved->getStatusCode(),(string)$resolved->getBody());
        self::assertTrue($decode($resolved)['changed']);
        self::assertTrue($decode($send('GET','/incidents/'.$alert,[],$opsToken))['resolved']);
        self::assertEquals($decode($resolved),$decode($send('POST','/incidents/'.$alert.'/resolve',['confirmed'=>true,'request_key'=>'resolve'],$opsToken)));
        $incidentHistory = $factory->createServerRequest('GET','https://monitor.example.test/api/v1/management/incidents')
            ->withHeader('Authorization','Bearer '.$opsToken)->withQueryParams(['view'=>'history','limit'=>'1']);
        $historyResponse = $app->handle($incidentHistory);
        self::assertSame(200,$historyResponse->getStatusCode(),(string)$historyResponse->getBody());
        self::assertSame($alert,$decode($historyResponse)['items'][0]['source_id']);
        $obs = (int)self::$pdo->query("INSERT INTO observations(server_id,kind,detector,fingerprint,recurrence_count) VALUES (".$id.",'anomaly','fixture','fixture-observation',2) RETURNING id")->fetchColumn();
        $hiddenObs = (int)self::$pdo->query("INSERT INTO observations(server_id,kind,detector,fingerprint) VALUES (".$other.",'anomaly','fixture','hidden-observation') RETURNING id")->fetchColumn();
        self::assertSame([$obs],array_column($decode($send('GET','/observations',[],$opsToken))['items'],'id'));
        self::assertSame(404,$send('GET','/observations/'.$hiddenObs,[],$opsToken)->getStatusCode());
        self::assertSame(409,$send('POST','/observations/'.$obs.'/handle',['recurrence_count'=>1,'request_key'=>'handle'],$opsToken)->getStatusCode());
        self::assertSame(400,$send('POST','/observations/'.$obs.'/accept-normal',['recurrence_count'=>2,'request_key'=>'accept'],$opsToken)->getStatusCode());
        $assessed = $send('POST','/observations/'.$obs.'/assess',['recurrence_count'=>2,'outcome'=>'normal','request_key'=>'assess'],$opsToken);
        self::assertSame(200,$assessed->getStatusCode(),(string)$assessed->getBody());
        self::assertTrue($decode($assessed)['changed']);
        self::assertSame('normal',$decode($send('GET','/observations/'.$obs,[],$opsToken))['assessment_outcome']);
        $accepted = $send('POST','/observations/'.$obs.'/accept-normal',['recurrence_count'=>2,'confirmed'=>true,'request_key'=>'accept'],$opsToken);
        self::assertSame(200,$accepted->getStatusCode(),(string)$accepted->getBody());
        self::assertTrue($decode($accepted)['changed']);
        self::assertSame('accepted_normal',$decode($send('GET','/observations/'.$obs,[],$opsToken))['status']);
        $reset = $decode($rpc('tools/call',['name'=>'reset_observation_normal','arguments'=>['id'=>$obs,'recurrence_count'=>2,'request_key'=>'reset']]));
        self::assertFalse($reset['result']['isError'],json_encode($reset));
        self::assertTrue($reset['result']['structuredContent']['changed']);
        self::assertSame('resolved',$decode($send('GET','/observations/'.$obs,[],$opsToken))['status']);
        $maintenance = ['source_type'=>'server','source_id'=>$id,'duration_minutes'=>120,'reason'=>'Fixture restart','confirmed'=>true,'request_key'=>'maintenance'];
        self::assertSame(404,$send('POST','/maintenance/start',array_replace($maintenance,['source_id'=>$other]),$opsToken)->getStatusCode());
        self::assertSame(400,$send('POST','/maintenance/start',array_replace($maintenance,['duration_minutes'=>10081]),$opsToken)->getStatusCode());
        $opened = $send('POST','/maintenance/start',$maintenance,$opsToken);
        self::assertSame(200,$opened->getStatusCode(),(string)$opened->getBody());
        self::assertSame('Fixture restart',$decode($opened)['active_window']['reason']);
        self::assertEquals($decode($opened),$decode($send('POST','/maintenance/start',$maintenance,$opsToken)));
        $openedSite = $send('POST','/maintenance/start',array_replace($maintenance,['source_type'=>'website','source_id'=>$managedSite,'request_key'=>'site-maintenance']),$opsToken);
        self::assertSame(200,$openedSite->getStatusCode(),(string)$openedSite->getBody());
        $windows = $decode($send('GET','/maintenance',[],$opsToken));
        self::assertCount(2,$windows['items']);
        self::assertSame(403,$send('POST','/maintenance/cancel',['source_type'=>'server','source_id'=>$id,'request_key'=>'cancel'],$limitedSite)->getStatusCode());
        $cancelled = $send('POST','/maintenance/cancel',['source_type'=>'server','source_id'=>$id,'request_key'=>'cancel'],$opsToken);
        self::assertSame(200,$cancelled->getStatusCode(),(string)$cancelled->getBody());
        self::assertSame(1,$decode($cancelled)['closed']);
        self::assertCount(1,$decode($send('GET','/maintenance',[],$opsToken))['items']);
        $monitorToken = $store->issue($owner,'overview',['monitoring:read'],[$id],new DateTimeImmutable('+1 day'),[$managedSite])['token'];
        $overview = $send('GET','/overview',[],$monitorToken);
        self::assertSame(200,$overview->getStatusCode(),(string)$overview->getBody());
        self::assertSame(1,$decode($overview)['servers']['total']);
        self::assertSame(1,$decode($overview)['websites']['total']);
        self::assertSame(1,$decode($overview)['active_alerts']['critical']);
        self::assertSame(403,$send('GET','/overview',[],$opsToken)->getStatusCode());
        // Ensure these synthetic resources predate the report period.
        self::$pdo->exec("UPDATE servers SET created_at=CURRENT_TIMESTAMP-INTERVAL '2 days' WHERE id IN (".$id.",".$other.")");
        self::$pdo->exec("UPDATE websites SET created_at=CURRENT_TIMESTAMP-INTERVAL '2 days' WHERE id IN (".$managedSite.",".$hiddenSite.")");
        self::$pdo->exec("UPDATE website_endpoints SET created_at=CURRENT_TIMESTAMP-INTERVAL '2 days' WHERE website_id IN (".$managedSite.",".$hiddenSite.")");
        $reportRequest = $factory->createServerRequest('GET','https://monitor.example.test/api/v1/management/reliability')
            ->withHeader('Authorization','Bearer '.$monitorToken);
        $report = $app->handle($reportRequest->withQueryParams(['source_type'=>'server','period'=>'7','limit'=>'1']));
        self::assertSame(200,$report->getStatusCode(),(string)$report->getBody());
        self::assertSame([$id],array_column($decode($report)['items'],'id'));
        self::assertNull($decode($report)['next_offset']);
        self::assertArrayHasKey('coverage',$decode($report)['items'][0]);
        $siteReport = $app->handle($reportRequest->withQueryParams(['source_type'=>'website','period'=>'30']));
        self::assertSame(200,$siteReport->getStatusCode(),(string)$siteReport->getBody());
        self::assertSame([$managedSite],array_column($decode($siteReport)['items'],'id'));
        self::assertSame(400,$app->handle($reportRequest->withQueryParams(['period'=>'365']))->getStatusCode());
        $reportRpc = $decode($rpc('tools/call',['name'=>'get_reliability_report','arguments'=>['source_type'=>'server','period'=>'7']]));
        self::assertFalse($reportRpc['result']['isError'],json_encode($reportRpc));

        $notifyToken = $store->issue($owner,'send only',['notifications:send'],null,new DateTimeImmutable('+1 day'))['token'];
        self::$pdo->exec("UPDATE notification_settings SET email_enabled=FALSE,telegram_enabled=FALSE,chimeport_enabled=FALSE WHERE id=1");
        $note = ['title'=>'Fixture report','message'=>"Synthetic monitoring summary\nNo actual delivery.",'request_key'=>'notify-fixture'];
        self::assertSame(403,$send('POST','/notifications/send',$note,$monitorToken)->getStatusCode());
        self::assertSame(409,$send('POST','/notifications/send',$note,$notifyToken)->getStatusCode());
        self::$pdo->exec("UPDATE notification_settings SET email_enabled=TRUE,smtp_recipients='[\"fixture@example.test\"]'::jsonb,telegram_enabled=TRUE,telegram_chat_id='fixture-chat',chimeport_enabled=TRUE WHERE id=1");
        $queued = $send('POST','/notifications/send',$note,$notifyToken);
        self::assertSame(200,$queued->getStatusCode(),(string)$queued->getBody());
        self::assertSame(3,$decode($queued)['queued']);
        self::assertEquals($decode($queued),$decode($send('POST','/notifications/send',$note,$notifyToken)));
        self::assertSame(409,$send('POST','/notifications/send',array_replace($note,['message'=>'different']),$notifyToken)->getStatusCode());
        self::assertSame(400,$send('POST','/notifications/send',array_replace($note,['recipient'=>'unconfigured@example.test']),$notifyToken)->getStatusCode());
        self::assertSame(400,$send('POST','/notifications/send',array_replace($note,['title'=>"bad\nsubject",'request_key'=>'bad-title']),$notifyToken)->getStatusCode());
        self::assertSame(3,(int)self::$pdo->query("SELECT count(*) FROM notification_outbox WHERE event_type='management_message'")->fetchColumn());
        $job = self::$pdo->query("SELECT * FROM notification_outbox WHERE event_type='management_message' AND channel='chimeport'")->fetch(PDO::FETCH_ASSOC);
        $job['payload'] = json_decode($job['payload'],true,512,JSON_THROW_ON_ERROR);
        $formatted = (new \App\Notifications\NotificationMessageFormatter())->format($job);
        self::assertStringContainsString('Fixture report',$formatted['subject']);
        self::assertStringContainsString('Synthetic monitoring summary',$formatted['body']);
        self::assertStringContainsString('inventory-admin',$formatted['body']);
        $single = $send('POST','/notifications/send',array_replace($note,['channel'=>'chimeport','request_key'=>'notify-chimeport']),$notifyToken);
        self::assertSame(200,$single->getStatusCode(),(string)$single->getBody());
        self::assertSame(1,$decode($single)['queued']);
        self::assertSame(403,$send('GET','/overview',[],$notifyToken)->getStatusCode());
        $networkCreate = $send('POST','/websites',['name'=>'Fixture TCP','url'=>'tcp://127.0.0.1:2525','request_key'=>'network-create'],$websiteWrite);
        self::assertSame(201,$networkCreate->getStatusCode(),(string)$networkCreate->getBody());
        $networkId = $decode($networkCreate)['id'];
        $networkPath = '/websites/'.$networkId;
        $networkEndpoint = $decode($rpc('tools/call',['name'=>'create_endpoint','arguments'=>[
            'id'=>$networkId,'name'=>'Fixture XMPP','url'=>'xmpp+starttls://chat.internal:5222',
            'tls_expiry_enabled'=>true,'request_key'=>'network-tls-create']]));
        self::assertFalse($networkEndpoint['result']['isError'],json_encode($networkEndpoint));
        $networkEndpointId=$networkEndpoint['result']['structuredContent']['endpoint_id'];
        $networkCerts=$decode($send('GET',$networkPath.'/certificates'));
        self::assertSame('chat.internal',$networkCerts['items'][0]['hostname']);
        self::assertSame(5222,$networkCerts['items'][0]['port']);
        self::assertSame(2,count($decode($send('GET',$networkPath.'/endpoints'))['items']));
        self::assertSame(200,$send('PATCH',$networkPath.'/endpoints',['endpoint_id'=>$networkEndpointId,
            'url'=>'xmpp+starttls://chat.internal:15222','request_key'=>'network-tls-edit'],$websiteWrite)->getStatusCode());
        self::assertSame(15222,$decode($send('GET',$networkPath.'/certificates'))['items'][0]['port']);
        self::assertSame(200,$send('DELETE',$networkPath,['confirmed'=>true,'request_key'=>'network-delete'],$websiteWrite)->getStatusCode());
        self::assertSame(400,$send('DELETE',$sitePath,['request_key'=>'delete-site'],$limitedSite)->getStatusCode());
        self::assertSame(200,$send('DELETE',$sitePath,['confirmed'=>true,'request_key'=>'delete-site'],$limitedSite)->getStatusCode());
        self::assertSame(404,$send('GET',$sitePath,[],$limitedSite)->getStatusCode());
        self::assertSame(1,(int)self::$pdo->query("SELECT count(*) FROM audit_log WHERE action='management.create_website' AND object_id='".$managedSite."'")->fetchColumn());
        self::assertSame(400,$send('DELETE','/servers/'.$id,['request_key'=>'delete'])->getStatusCode());
        self::assertSame(400,$send('DELETE','/servers/'.$id,['request_key'=>'delete','confirmed'=>false])->getStatusCode());
        $readOnly = $store->issue($owner,'read-only',['servers:read'],null,new DateTimeImmutable('+1 day'))['token'];
        self::assertSame(403,$send('DELETE','/servers/'.$id,['request_key'=>'delete','confirmed'=>true],$readOnly)->getStatusCode());
        $delete = $send('DELETE','/servers/'.$id,['request_key'=>'delete','confirmed'=>true]);
        self::assertSame(200,$delete->getStatusCode(),(string)$delete->getBody());
        self::assertTrue($decode($delete)['deleted']);
        self::assertSame(200,$send('DELETE','/servers/'.$id,['request_key'=>'delete','confirmed'=>true])->getStatusCode());
        self::assertSame(404,$send('GET','/servers/'.$id)->getStatusCode());
        self::assertSame(200,$send('DELETE','/groups/'.$groupId,['request_key'=>'delete-group','confirmed'=>true])->getStatusCode());
        } finally {
            foreach (glob($artifactDir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($artifactDir);
        }
    }

    public function testStorageHealthRestAndMcpReadEndpointsAndConfigInterval(): void
    {
        $owner=(int)self::$pdo->query("INSERT INTO users(username,password_hash,role) VALUES('storage-admin','not-used','admin') RETURNING id")->fetchColumn();
        $serverId=(int)self::$pdo->query("INSERT INTO servers(name,agent_capabilities) VALUES('storage-api-server','[\"storage_health_v1\"]'::jsonb) RETURNING id")->fetchColumn();
        $otherId=(int)self::$pdo->query("INSERT INTO servers(name) VALUES('storage-api-other') RETURNING id")->fetchColumn();
        self::$pdo->exec("INSERT INTO agent_configs(server_id) VALUES({$serverId})");
        self::$pdo->prepare(
            "INSERT INTO agent_tokens(server_id,token_hash,last_used_at)
             VALUES (:id,:hash,CURRENT_TIMESTAMP)"
        )->execute(['id'=>$serverId,'hash'=>hash('sha256',str_repeat('t',64))]);
        $health = [
            'status'=>'degraded',
            'md_raid'=>['status'=>'degraded','reason'=>'','arrays'=>[[
                'name'=>'md0','level'=>'raid1','state'=>'active','health'=>'degraded',
                'devices_total'=>2,'devices_active'=>1,'devices_failed'=>1,'devices_spare'=>0,
                'sync_action'=>'recovery','sync_progress'=>42.5,
            ]]],
            'smart'=>['status'=>'ok','reason'=>'','devices'=>[[
                'device'=>'sda','kind'=>'sata','model'=>'Disk A','status'=>'healthy','reason'=>'',
                'temperature_c'=>38,'smart_status_passed'=>true,'reallocated_sectors'=>0,
                'pending_sectors'=>0,'uncorrectable_sectors'=>0,'nvme_media_errors'=>null,
                'nvme_critical_warning'=>null,'nvme_percentage_used'=>null,
            ]]],
        ];
        $json = json_encode($health, JSON_THROW_ON_ERROR);
        self::$pdo->prepare(
            "INSERT INTO storage_health_current(server_id,sample_time,sample_id,health)
             VALUES (:id,CURRENT_TIMESTAMP,'70000000-0000-4000-8000-000000000001',CAST(:health AS jsonb))"
        )->execute(['id'=>$serverId,'health'=>$json]);
        self::$pdo->prepare(
            "INSERT INTO storage_health_samples(server_id,sample_time,sample_id,health)
             VALUES (:id,CURRENT_TIMESTAMP,'70000000-0000-4000-8000-000000000001',CAST(:health AS jsonb))"
        )->execute(['id'=>$serverId,'health'=>$json]);

        $store=new ManagementTokenStore(self::$pdo,new \App\Security\SecretCipher(str_repeat('k',32)));
        $token=$store->issue(
            $owner,
            'storage-reader',
            ['servers:read','diagnostics:read','agents:read','agents:configure'],
            [$serverId],
            new DateTimeImmutable('+1 day')
        )['token'];
        $container=Bootstrap::createContainer([
            'app_env'=>'test','app_debug'=>false,'public_base_url'=>'https://monitor.example.test',
            'app_key'=>base64_encode(str_repeat('k',32)),'setup_token'=>str_repeat('s',32),
            'timezone'=>'UTC','trusted_proxies'=>[],'session_name'=>'mirvmon_management_test',
            'session_secure'=>false,'max_request_bytes'=>4096,
            'templates_path'=>dirname(__DIR__,3).'/templates','twig_cache'=>false,
        ],self::$pdo);
        $app=AppFactory::create($container);
        $factory=new ServerRequestFactory();
        $decode=static fn ($response) => json_decode((string)$response->getBody(),true,512,JSON_THROW_ON_ERROR);
        $send=function(string $method,string $path,array $body=[]) use($app,$factory,$token) {
            $r=$factory->createServerRequest($method,'https://monitor.example.test/api/v1/management'.$path)
                ->withHeader('Authorization','Bearer '.$token)->withHeader('Content-Type','application/json');
            if ($method !== 'GET') {
                $r->getBody()->write(json_encode($body,JSON_THROW_ON_ERROR));
            }
            return $app->handle($r);
        };
        $rpc=function(string $method,array $params=[]) use($app,$factory,$token) {
            $r=$factory->createServerRequest('POST','https://monitor.example.test/mcp')
                ->withHeader('Authorization','Bearer '.$token)->withHeader('Content-Type','application/json')
                ->withHeader('Accept','application/json, text/event-stream')->withHeader('MCP-Protocol-Version','2025-11-25');
            $r->getBody()->write(json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params],JSON_THROW_ON_ERROR));
            return $app->handle($r);
        };

        $current=$send('GET','/servers/'.$serverId.'/storage-health');
        self::assertSame(200,$current->getStatusCode(),(string)$current->getBody());
        $currentData=$decode($current);
        self::assertTrue($currentData['reported']);
        self::assertTrue($currentData['fresh']);
        self::assertSame('fresh',$currentData['freshness']);
        self::assertSame('degraded',$currentData['status']);
        self::assertSame('md0',$currentData['md_raid']['arrays'][0]['name']);
        self::assertSame(42.5,(float)$currentData['md_raid']['arrays'][0]['sync_progress']);
        self::assertSame(404,$send('GET','/servers/'.$otherId.'/storage-health')->getStatusCode());

        $history=$send('GET','/servers/'.$serverId.'/storage-health/history?period=24h&limit=10');
        self::assertSame(200,$history->getStatusCode(),(string)$history->getBody());
        $historyData=$decode($history);
        self::assertSame('24h',$historyData['period']);
        self::assertCount(1,$historyData['items']);
        self::assertSame(['md0 (degraded)'],$historyData['items'][0]['md_raid']['degraded']);
        self::assertSame(400,$send('GET','/servers/'.$serverId.'/storage-health/history?period=1y')->getStatusCode());

        $tools=$decode($rpc('tools/list'));
        $toolNames=array_column($tools['result']['tools'],'name');
        self::assertContains('get_storage_health',$toolNames);
        self::assertContains('get_storage_health_history',$toolNames);
        $mcpCurrent=$decode($rpc('tools/call',['name'=>'get_storage_health','arguments'=>['id'=>$serverId]]));
        self::assertFalse($mcpCurrent['result']['isError'],json_encode($mcpCurrent));
        self::assertTrue($mcpCurrent['result']['structuredContent']['fresh']);
        self::assertSame('degraded',$mcpCurrent['result']['structuredContent']['status']);
        $mcpHistory=$decode($rpc('tools/call',['name'=>'get_storage_health_history','arguments'=>['id'=>$serverId,'period'=>'1h']]));
        self::assertFalse($mcpHistory['result']['isError'],json_encode($mcpHistory));
        self::assertIsArray($mcpHistory['result']['structuredContent']['items']);

        self::$pdo->exec(
            "UPDATE storage_health_current
             SET sample_time = CURRENT_TIMESTAMP - INTERVAL '1 hour'
             WHERE server_id = $serverId"
        );
        $staleData=$decode($send('GET','/servers/'.$serverId.'/storage-health'));
        self::assertTrue($staleData['reported']);
        self::assertFalse($staleData['fresh']);
        self::assertTrue($staleData['stale']);
        self::assertSame('stale',$staleData['freshness']);
        self::assertSame('stale_data',$staleData['reason']);
        self::assertSame('unknown',$staleData['status']);
        self::assertSame([],$staleData['md_raid']['arrays']);
        self::assertSame('degraded',$staleData['last_known']['status']);
        self::assertSame('md0',$staleData['last_known']['md_raid']['arrays'][0]['name']);
        $staleMcp=$decode($rpc('tools/call',['name'=>'get_storage_health','arguments'=>['id'=>$serverId]]));
        self::assertFalse($staleMcp['result']['structuredContent']['fresh']);
        self::assertSame('unknown',$staleMcp['result']['structuredContent']['status']);
        $historyAfterStale=$decode($send('GET','/servers/'.$serverId.'/storage-health/history?period=24h&limit=10'));
        self::assertCount(1,$historyAfterStale['items']);
        self::$pdo->exec(
            "UPDATE servers SET agent_capabilities = '[]'::jsonb WHERE id = $serverId"
        );
        $unsupported=$decode($send('GET','/servers/'.$serverId.'/storage-health'));
        self::assertFalse($unsupported['fresh']);
        self::assertSame('unsupported',$unsupported['freshness']);
        self::assertSame('unsupported',$unsupported['status']);
        self::assertSame('degraded',$unsupported['last_known']['status']);
        self::$pdo->exec(
            "UPDATE servers SET agent_capabilities = jsonb_build_array('storage_health_v1') WHERE id = $serverId"
        );

        $updated=$send('PATCH','/servers/'.$serverId.'/agent/config',[
            'storage_poll_interval_seconds'=>600,
            'request_key'=>'set-storage-interval',
        ]);
        self::assertSame(200,$updated->getStatusCode(),(string)$updated->getBody());
        self::assertSame(600,$decode($updated)['storage_poll_interval_seconds']);
        self::assertSame(600,(int)self::$pdo->query(
            'SELECT storage_poll_interval_seconds FROM agent_configs WHERE server_id='.$serverId
        )->fetchColumn());
        self::assertSame(400,$send('PATCH','/servers/'.$serverId.'/agent/config',[
            'storage_poll_interval_seconds'=>30,
            'request_key'=>'set-storage-interval-bad',
        ])->getStatusCode());
        $mcpConfig=$decode($rpc('tools/call',['name'=>'get_agent_config','arguments'=>['id'=>$serverId]]));
        self::assertSame(600,$mcpConfig['result']['structuredContent']['storage_poll_interval_seconds']);
    }

}
