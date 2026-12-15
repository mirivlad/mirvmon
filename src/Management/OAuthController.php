<?php
declare(strict_types=1);

namespace App\Management;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

final class OAuthController
{
    public function __construct(private readonly OAuthService $service,private readonly Twig $twig)
    {
    }

    public function resource(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        return $this->api($response,fn()=>$this->service->metadata(true));
    }

    public function metadata(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        return $this->api($response,fn()=>$this->service->metadata(false));
    }

    public function register(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        return $this->api($response,function() use ($request):array {
            if (!str_starts_with(strtolower($request->getHeaderLine('Content-Type')),'application/json')) throw new OAuthFailure('invalid_request');
            $body=$request->getParsedBody();
            if (!is_array($body)||array_is_list($body)) throw new OAuthFailure('invalid_request');
            return $this->service->register($body);
        },201);
    }

    public function token(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        return $this->api($response,fn()=>$this->service->token($this->form($request),$request->getHeaderLine('Authorization')));
    }

    public function revoke(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        return $this->api($response,function() use($request):array {
            $this->service->revoke($this->form($request),$request->getHeaderLine('Authorization'));
            return [];
        });
    }

    public function authorize(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        try {
            $params=$this->service->authorize($this->parameters($request->getUri()->getQuery()));
            $nonce=bin2hex(random_bytes(32));
            $_SESSION['_management_oauth']=['nonce'=>$nonce,'expires'=>time()+600,'params'=>$params];
            $destination='/oauth/consent?nonce='.$nonce;
            if (!isset($_SESSION['user_id'])) {
                $_SESSION['_management_oauth_resume']=$nonce;
                $destination='/login';
            }
            return $this->headers($response)->withHeader('Location',$destination)->withStatus(303);
        } catch (OAuthFailure $e) { return $this->error($response,$e); }
    }

    /** @return array<string,mixed> */
    private function pending(string $nonce): array
    {
        $p=$_SESSION['_management_oauth']??null;
        if (!is_array($p)||!isset($p['nonce'],$p['expires'],$p['params'])||!is_string($p['nonce'])
            ||!hash_equals($p['nonce'],$nonce)||$p['expires']<=time()||!is_array($p['params'])) throw new OAuthFailure('invalid_request');
        return $p['params'];
    }

    public function consent(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        try {
            $nonce=OAuthService::param($this->parameters($request->getUri()->getQuery()),'nonce');
            $params=$this->pending($nonce);
            return $this->twig->render($this->headers($response),'admin/oauth-consent.twig',[
                'title'=>'MirvMon MCP','nonce'=>$nonce,'client'=>$params['client_name'],'redirect_uri'=>$params['redirect_uri'],'scope'=>$params['scope'],
            ]);
        } catch (OAuthFailure $e) { return $this->error($response,$e); }
    }

    public function decide(ServerRequestInterface $request,ResponseInterface $response): ResponseInterface
    {
        try {
            $body=$this->form($request);
            $params=$this->pending(OAuthService::param($body,'nonce'));
            $decision=OAuthService::param($body,'decision');
            if ($decision==='allow') {
                $result=['code'=>$this->service->grant((int)$_SESSION['user_id'],$params)];
            } elseif ($decision==='deny') {
                $result=['error'=>'access_denied'];
            } else throw new OAuthFailure('invalid_request');
            unset($_SESSION['_management_oauth'],$_SESSION['_management_oauth_resume']);
            $result['iss']=$this->service->issuer;
            if ($params['state']!=='') $result['state']=$params['state'];
            $uri=(string)$params['redirect_uri'];
            return $this->headers($response)->withStatus(303)->withHeader('Location',$uri.(str_contains($uri,'?')?'&':'?').http_build_query($result,'','&',PHP_QUERY_RFC3986));
        } catch (OAuthFailure $e) { return $this->error($response,$e); }
    }

    /** @return array<string,string> */
    private function form(ServerRequestInterface $request): array
    {
        if (!str_starts_with(strtolower($request->getHeaderLine('Content-Type')),'application/x-www-form-urlencoded')) throw new OAuthFailure('invalid_request');
        return $this->parameters((string)$request->getBody());
    }

    /** @return array<string,string> */
    private function parameters(string $raw): array
    {
        if (strlen($raw)>32768) throw new OAuthFailure('invalid_request');
        $out=[];
        foreach (explode('&',$raw) as $pair) {
            if ($pair==='') continue;
            $parts=explode('=',$pair,2);
            $key=urldecode($parts[0]);
            if (preg_match('/^[A-Za-z0-9_.-]{1,80}$/D',$key)!==1||isset($out[$key])||count($out)>=40) throw new OAuthFailure('invalid_request');
            $out[$key]=urldecode($parts[1]??'');
        }
        return $out;
    }

    /** @param callable():array<string,mixed> $call */
    private function api(ResponseInterface $response,callable $call,int $status=200): ResponseInterface
    {
        try {
            return $this->json($response,$call(),$status);
        } catch (OAuthFailure $e) { return $this->error($response,$e); }
        catch (\Throwable $e) {
            error_log('MirvMon OAuth failed: '.get_class($e));
            return $this->json($response,['error'=>'server_error'],500);
        }
    }

    private function error(ResponseInterface $response,OAuthFailure $error): ResponseInterface
    {
        if ($error->error==='invalid_client'&&$error->status===401) $response=$response->withHeader('WWW-Authenticate','Basic realm="MirvMon OAuth"');
        return $this->json($response,['error'=>$error->error],$error->status);
    }

    /** @param array<string,mixed> $data */
    private function json(ResponseInterface $response,array $data,int $status): ResponseInterface
    {
        $response->getBody()->write(json_encode((object)$data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        return $this->headers($response)->withHeader('Content-Type','application/json')->withStatus($status);
    }

    private function headers(ResponseInterface $response): ResponseInterface
    {
        return $response->withHeader('Cache-Control','no-store')->withHeader('Pragma','no-cache')->withHeader('Referrer-Policy','no-referrer')->withHeader('X-Frame-Options','DENY');
    }
}
