<?php

declare(strict_types=1);

namespace Tests\Integration\Management;

use App\Application\AppFactory;
use App\Application\Bootstrap;
use App\Database\ConnectionFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Database\Migrator;
use App\Management\ManagementTokenStore;
use App\Management\OAuthFailure;
use App\Management\OAuthService;
use App\Security\SecretCipher;
use PDO;
use PHPUnit\Framework\TestCase;

final class OAuthServiceTest extends TestCase
{
    public function testOAuthGrantAndRefreshKeepManagementScopeAndIdentity(): void
    {
        if (getenv('TEST_DB_HOST') === false) {
            self::markTestSkipped('Requires PostgreSQL fixture database.');
        }
        $pdo = ConnectionFactory::connect([
            'DB_HOST'=>(string)getenv('TEST_DB_HOST'),
            'DB_PORT'=>(string)(getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME'=>(string)getenv('TEST_DB_NAME'),
            'DB_USERNAME'=>(string)getenv('TEST_DB_USERNAME'),
            'DB_PASSWORD'=>(string)getenv('TEST_DB_PASSWORD'),
            'DB_SSLMODE'=>(string)(getenv('TEST_DB_SSLMODE') ?: 'disable'),
        ]);
        (new Migrator($pdo,dirname(__DIR__,3).'/migrations'))->migrate();
        $fixture=$pdo->prepare("INSERT INTO users(username,password_hash,role) VALUES(?,'not-used','admin') RETURNING id");
        $fixture->execute(['oauth-service-fixture-'.bin2hex(random_bytes(6))]);
        $owner=(int)$fixture->fetchColumn();
        $oauth=new OAuthService($pdo,'https://monitor.example.test');
        $store=new ManagementTokenStore($pdo,new SecretCipher(str_repeat('k',32)));
        $clientId=null;
        $previousSessionPath=ini_get('session.save_path');
        try {
            self::assertContains('offline_access',$oauth->metadata(false)['scopes_supported']);
            self::assertSame('https://monitor.example.test/mcp',$oauth->metadata(true)['resource']);
            $registration=$oauth->register(['client_name'=>'Test client','redirect_uris'=>['https://client.example.test/callback'],'token_endpoint_auth_method'=>'none']);
            $clientId=$registration['client_id'];
            $verifier=str_repeat('v',48);
            $params=['client_id'=>$clientId,'redirect_uri'=>'https://client.example.test/callback','response_type'=>'code',
                'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),
                'code_challenge_method'=>'S256','scope'=>'mirvmon:write offline_access'];
            $approved=$oauth->authorize($params);
            self::assertSame('mirvmon:read mirvmon:write offline_access',$approved['scope']);
            $code=$oauth->grant($owner,$approved);
            $request=['client_id'=>$clientId,'grant_type'=>'authorization_code','code'=>$code,
                'redirect_uri'=>$params['redirect_uri'],'code_verifier'=>$verifier];
            foreach ([
                array_replace($request,['code_verifier'=>str_repeat('x',48)]),
                array_replace($request,['redirect_uri'=>'https://other.example.test/callback']),
            ] as $invalid) {
                try { $oauth->token($invalid,''); self::fail('Mismatched exchange accepted.'); }
                catch (OAuthFailure $e) { self::assertSame('invalid_grant',$e->error); }
            }
            $issued=$oauth->token($request,'');
            self::assertSame($approved['scope'],$issued['scope']);
            $app=AppFactory::create(Bootstrap::createContainer([
                'app_env'=>'test','app_debug'=>false,'public_base_url'=>$oauth->issuer,
                'app_key'=>base64_encode(str_repeat('k',32)),'setup_token'=>str_repeat('s',32),
                'timezone'=>'UTC','trusted_proxies'=>[],'session_name'=>'mirvmon_oauth_test',
                'session_secure'=>false,'max_request_bytes'=>4096,
                'templates_path'=>dirname(__DIR__,3).'/templates','twig_cache'=>false,
            ],$pdo));
            $factory=new ServerRequestFactory();
            $meta=$app->handle($factory->createServerRequest('GET',$oauth->issuer.'/.well-known/oauth-authorization-server'));
            self::assertSame(200,$meta->getStatusCode());
            self::assertSame('no-store',$meta->getHeaderLine('Cache-Control'));
            self::assertSame($oauth->issuer.'/oauth/register',json_decode((string)$meta->getBody(),true)['registration_endpoint']);
            $unauthorized=$app->handle($factory->createServerRequest('POST',$oauth->resource));
            self::assertSame(401,$unauthorized->getStatusCode());
            self::assertStringContainsString('resource_metadata=',$unauthorized->getHeaderLine('WWW-Authenticate'));
            $call=$factory->createServerRequest('POST',$oauth->resource)
                ->withHeader('Authorization','Bearer '.$issued['access_token'])
                ->withHeader('Content-Type','application/json')->withHeader('Accept','application/json, text/event-stream');
            $call->getBody()->write(json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>[
                'protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'fixture','version'=>'1']]],JSON_THROW_ON_ERROR));
            // The browser session is a synthetic, already authenticated fixture.
            $sessionPath=sys_get_temp_dir().'/mirvmon-oauth-'.bin2hex(random_bytes(6));
            mkdir($sessionPath);
            ini_set('session.save_path',$sessionPath);
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            session_name('mirvmon_oauth_test');
            session_id(bin2hex(random_bytes(16)));
            session_start();
            $_SESSION=['user_id'=>$owner,'username'=>'oauth-service-fixture','role'=>'admin'];
            $sessionId=session_id();
            session_write_close();
            $sessionCookie=['mirvmon_oauth_test'=>$sessionId];
            $browser=$app->handle($factory->createServerRequest('GET',$oauth->issuer.'/oauth/authorize?'.http_build_query($params))
                ->withCookieParams($sessionCookie));
            self::assertSame(303,$browser->getStatusCode(),(string)$browser->getBody());
            self::assertStringStartsWith('/oauth/consent?nonce=',$browser->getHeaderLine('Location'));
            $page=$app->handle($factory->createServerRequest('GET',$oauth->issuer.$browser->getHeaderLine('Location'))
                ->withCookieParams($sessionCookie));
            self::assertSame(200,$page->getStatusCode(),(string)$page->getBody());
            self::assertStringContainsString('Test client',(string)$page->getBody());
            self::assertSame('no-referrer',$page->getHeaderLine('Referrer-Policy'));
            self::assertSame(400,$app->handle($factory->createServerRequest('POST',$oauth->issuer.'/oauth/consent')
                ->withCookieParams($sessionCookie)->withParsedBody(['decision'=>'allow']))->getStatusCode());
            $page=$app->handle($factory->createServerRequest('GET',$oauth->issuer.$browser->getHeaderLine('Location'))
                ->withCookieParams($sessionCookie));
            $html=(string)$page->getBody();
            preg_match('/name="csrf_name" value="([^"]+)"/',$html,$csrfName);
            preg_match('/name="csrf_value" value="([^"]+)"/',$html,$csrfValue);
            preg_match('/name="nonce" value="([^"]+)"/',$html,$nonce);
            self::assertArrayHasKey(1,$csrfName);
            self::assertArrayHasKey(1,$csrfValue);
            self::assertArrayHasKey(1,$nonce);
            $form=['csrf_name'=>$csrfName[1],'csrf_value'=>$csrfValue[1],'nonce'=>$nonce[1],'decision'=>'allow'];
            $approval=$factory->createServerRequest('POST',$oauth->issuer.'/oauth/consent')
                ->withCookieParams($sessionCookie)->withParsedBody($form)->withHeader('Content-Type','application/x-www-form-urlencoded');
            $approval->getBody()->write(http_build_query($form));
            $callback=$app->handle($approval);
            self::assertSame(303,$callback->getStatusCode(),(string)$callback->getBody());
            self::assertStringStartsWith('https://client.example.test/callback?',$callback->getHeaderLine('Location'));
            parse_str((string)parse_url($callback->getHeaderLine('Location'),PHP_URL_QUERY),$query);
            self::assertArrayHasKey('code',$query);
            $exchange=array_replace($request,['code'=>$query['code']]);
            $exchangeRequest=$factory->createServerRequest('POST',$oauth->issuer.'/oauth/token')
                ->withHeader('Content-Type','application/x-www-form-urlencoded')->withParsedBody($exchange);
            $exchangeRequest->getBody()->write(http_build_query($exchange));
            $exchangeResponse=$app->handle($exchangeRequest);
            self::assertSame(200,$exchangeResponse->getStatusCode(),(string)$exchangeResponse->getBody());
            $httpGrant=json_decode((string)$exchangeResponse->getBody(),true,512,JSON_THROW_ON_ERROR);
            self::assertNotNull($store->authenticate('Bearer '.$httpGrant['access_token'],$oauth->resource));
            $revocation=['client_id'=>$clientId,'token'=>$httpGrant['refresh_token']];
            $revokeRequest=$factory->createServerRequest('POST',$oauth->issuer.'/oauth/revoke')
                ->withHeader('Content-Type','application/x-www-form-urlencoded')->withParsedBody($revocation);
            $revokeRequest->getBody()->write(http_build_query($revocation));
            self::assertSame(200,$app->handle($revokeRequest)->getStatusCode());
            self::assertNull($store->authenticate('Bearer '.$httpGrant['access_token'],$oauth->resource));
            $initialized=$app->handle($call);
            self::assertSame(200,$initialized->getStatusCode(),(string)$initialized->getBody());
            self::assertSame(401,$app->handle($factory->createServerRequest('GET',$oauth->issuer.'/api/v1/management/servers')
                ->withHeader('Authorization','Bearer '.$issued['access_token']))->getStatusCode());
            $principal=$store->authenticate('Bearer '.$issued['access_token'],$oauth->resource);
            self::assertNotNull($principal);
            self::assertNull($store->authenticate('Bearer '.$issued['access_token'],'https://other.example.test/mcp'));
            self::assertTrue($principal->allows('websites:write'));
            self::assertFalse($principal->allows('websites:delete'));
            self::assertNull($store->authenticate('Bearer '.$issued['access_token']));
            $refresh=['client_id'=>$clientId,'grant_type'=>'refresh_token','refresh_token'=>$issued['refresh_token']];
            $next=$oauth->token($refresh,'');
            self::assertNull($store->authenticate('Bearer '.$issued['access_token'],$oauth->resource));
            self::assertSame($principal->tokenId,$store->authenticate('Bearer '.$next['access_token'],$oauth->resource)?->tokenId);
            try {
                $oauth->token($refresh,'');
                self::fail('Rotated refresh credential must not work.');
            } catch (OAuthFailure $e) {
                self::assertSame('invalid_grant',$e->error);
            }
            self::assertNull($store->authenticate('Bearer '.$next['access_token'],$oauth->resource));
        } finally {
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            if (is_string($previousSessionPath)) ini_set('session.save_path',$previousSessionPath);
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$owner]);
            if ($clientId!==null) $pdo->prepare('DELETE FROM management_oauth_clients WHERE id=?')->execute([$clientId]);
        }
    }
}
