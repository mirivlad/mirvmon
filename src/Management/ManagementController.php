<?php

declare(strict_types=1);

namespace App\Management;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ManagementController
{
    public function __construct(
        private readonly ManagementTokenStore $tokens,
        private readonly ServerReadService $servers,
    ) {
    }

    public function listServers(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $principal = $this->tokens->authenticate($request->getHeaderLine('Authorization'));
        if ($principal === null) {
            return $this->error($response, 401, 'unauthorized')->withHeader('WWW-Authenticate', 'Bearer');
        }
        if (!$this->tokens->consumeRequest($principal)) {
            return $this->error($response, 429, 'rate_limited')->withHeader('Retry-After', '60');
        }
        if (!$principal->allows('servers:read')) {
            return $this->error($response, 403, 'forbidden');
        }
        $query = $request->getQueryParams();
        $after = filter_var($query['after'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($after === false || $limit === false) {
            return $this->error($response, 400, 'bad_request');
        }
        $items = $this->servers->list($principal, $after, $limit);
        $next = count($items) === $limit ? $items[array_key_last($items)]['id'] : null;
        return $this->json($response, ['items' => $items, 'next_after' => $next]);
    }

    public function getServer(ServerRequestInterface $request, ResponseInterface $response, string $id): ResponseInterface
    {
        $principal = $this->tokens->authenticate($request->getHeaderLine('Authorization'));
        if ($principal === null) {
            return $this->error($response, 401, 'unauthorized')->withHeader('WWW-Authenticate', 'Bearer');
        }
        if (!$this->tokens->consumeRequest($principal)) {
            return $this->error($response, 429, 'rate_limited')->withHeader('Retry-After', '60');
        }
        if (!$principal->allows('servers:read')) {
            return $this->error($response, 403, 'forbidden');
        }
        $serverId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $server = $serverId === false ? null : $this->servers->get($principal, $serverId);
        return $server === null ? $this->error($response, 404, 'not_found') : $this->json($response, $server);
    }

    private function error(ResponseInterface $response, int $status, string $code): ResponseInterface
    {
        return $this->json($response->withStatus($status), ['error' => ['code' => $code, 'message' => match ($status) {
            401 => 'Authentication required.',
            403 => 'Access denied.',
            404 => 'Resource not found.',
            429 => 'Rate limit exceeded.',
            default => 'Bad request.',
        }]]);
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
