<?php

declare(strict_types=1);

namespace App\Management;

use Mcp\Server\Server;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Throwable;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\StreamFactory;

final class McpController
{
    public function __construct(
        private readonly ManagementTokenStore $tokens,
        private readonly ServerReadService $servers,
        private readonly string $publicBaseUrl,
        private readonly string $version,
    ) {
    }

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $host = parse_url($this->publicBaseUrl, PHP_URL_HOST);
        $allowedHosts = is_string($host) && $host !== '' ? [$host] : ['localhost', '127.0.0.1', '[::1]'];
        $principal = $this->tokens->authenticate($request->getHeaderLine('Authorization'));
        if ($principal === null) {
            return $this->error($response, 401, 'unauthorized')->withHeader('WWW-Authenticate', 'Bearer');
        }
        if (!$this->tokens->consumeRequest($principal)) {
            return $this->error($response, 429, 'rate_limited')->withHeader('Retry-After', '60');
        }
        // Remote endpoint is intentionally tools-only and sessionless. Each request
        // is independently authorized, including initialization and discovery.
        $builder = Server::builder()->setServerInfo('MirvMon', $this->version);
        if ($principal->allows('servers:read')) {
            $builder->addTool(
                fn (int $after = 0, int $limit = 50): CallToolResult => $this->safeResult(fn () => $this->listServers($principal, $after, $limit)),
                name: 'list_servers',
                description: 'List monitored servers visible to this token, with latest status and cursor pagination.',
                annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, openWorldHint: false),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'after' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    ],
                    'additionalProperties' => false,
                ],
            );
            $builder->addTool(
                fn (int $server_id): CallToolResult => $this->safeResult(fn () => $this->servers->get($principal, $server_id)),
                name: 'get_server',
                description: 'Read one monitored server and its current status by ID.',
                annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, openWorldHint: false),
                inputSchema: [
                    'type' => 'object',
                    'properties' => ['server_id' => ['type' => 'integer', 'minimum' => 1]],
                    'required' => ['server_id'],
                    'additionalProperties' => false,
                ],
            );
        }
        $transport = new StreamableHttpTransport(
            $request,
            new ResponseFactory(),
            new StreamFactory(),
            middleware: [
                new CorsMiddleware(),
                new DnsRebindingProtectionMiddleware(allowedHosts: $allowedHosts),
            ],
            maxBodyBytes: 65536,
        );

        return $builder->build()->run($transport)->withHeader('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function listServers(ManagementPrincipal $principal, int $after, int $limit): array
    {
        $items = $this->servers->list($principal, $after, $limit);
        return ['items' => $items, 'next_after' => count($items) === $limit ? $items[array_key_last($items)]['id'] : null];
    }

    /** @param callable(): (array<string, mixed>|null) $read */
    private function safeResult(callable $read): CallToolResult
    {
        try {
            $data = $read();
            if ($data === null) {
                return CallToolResult::error([new TextContent('Resource not found.')]);
            }
            return new CallToolResult(
                [new TextContent(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))],
                structuredContent: $data
            );
        } catch (Throwable) {
            return CallToolResult::error([new TextContent('Unable to complete the monitoring request.')]);
        }
    }

    private function error(ResponseInterface $response, int $status, string $code): ResponseInterface
    {
        $response->getBody()->write(json_encode(['error' => ['code' => $code, 'message' => $status === 429 ? 'Rate limit exceeded.' : 'Authentication required.']], JSON_THROW_ON_ERROR));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
