<?php

declare(strict_types=1);

namespace App\Management;

use Mcp\Server\Server;
use Mcp\Server\RequestContext;
use Mcp\Schema\Request\CallToolRequest;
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
        private readonly InventoryOperations $inventory,
        private readonly string $publicBaseUrl,
        private readonly string $version,
        private readonly ?OAuthService $oauth = null,
    ) {
    }

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $host = parse_url($this->publicBaseUrl, PHP_URL_HOST);
        $allowedHosts = is_string($host) && $host !== '' ? [$host] : ['localhost', '127.0.0.1', '[::1]'];
        $principal = $this->tokens->authenticate($request->getHeaderLine('Authorization'), $this->oauth?->enabled() === true ? $this->oauth->resource : null);
        if ($principal === null) {
            return $this->error($response, 401, 'unauthorized')->withHeader('WWW-Authenticate', $this->oauth?->challenge() ?? 'Bearer');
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
        foreach (InventoryOperations::definitions() as $name => $definition) {
            if (!$principal->allows($definition['scope']) || ($definition['global'] && ($principal->serverIds !== null || $principal->websiteIds !== null))) {
                continue;
            }
            if ($name === 'create_website' && $principal->websiteIds !== null) {
                continue;
            }
            $builder->addTool(
                function (RequestContext $context) use ($principal, $name): CallToolResult {
                    $call = $context->getRequest();
                    if (!$call instanceof CallToolRequest) {
                        return CallToolResult::error([new TextContent('Invalid tool request.')]);
                    }
                    return $this->safeResult(fn () => $this->inventory->execute($principal, $name, $call->arguments));
                },
                name: $name,
                description: match ($name) {
                    'create_server' => 'Create a monitored server and its default agent configuration; credentials are not issued.',
                    'update_server' => 'Patch a monitored server profile; omitted fields stay unchanged.',
                    'delete_server' => 'Permanently delete a monitored server and its monitoring data. Requires explicit confirmation and request key.',
                    'delete_group' => 'Delete a group and ungroup its members. Requires explicit confirmation and request key.',
                    'update_group' => 'Patch group metadata; omitted fields stay unchanged.',
                    'create_group' => 'Create a monitoring group.',
                    'get_group' => 'Read group metadata by ID.',
                    'list_groups' => 'List monitoring groups with cursor pagination.',
                    'list_metric_types' => 'List available metric names for a monitored server.',
                    'get_metrics' => 'Read aggregated history of one metric, using a bounded time period.',
                    'get_latest_metrics' => 'Read latest numeric metric values and timestamps with pagination.',
                    'get_services' => 'Read latest observed service states with pagination.',
                    'get_processes' => 'Read the latest process snapshot, excluding command lines.',
                    'get_storage_health' => 'Read the latest RAID and SMART storage health, distinguishing unsupported or inaccessible data from healthy.',
                    'get_storage_health_history' => 'Read bounded compact history of RAID and SMART storage health for a period.',
                    'get_agent_config' => 'Read agent configuration without credentials.',
                    'get_agent_status' => 'Read agent version and last contact information.',
                    'send_notification' => 'Queue a text notification to already configured global destinations. Optionally select email, telegram or chimeport. Does not change settings or recipients.',
                    'get_overview' => 'Read scoped counts of server and website status and active alerts.',
                    'get_reliability_report' => 'Read a scoped 7- or 30-day reliability report with coverage, availability and incident statistics.',
                    'list_incidents' => 'List active issues or incident history, including real offline availability states. Only alert records have resolvable IDs.',
                    'get_incident' => 'Read a recorded alert by its alert ID.',
                    'resolve_incident' => 'Manually resolve a recorded alert, not the underlying availability state. Requires confirmation.',
                    'list_observations' => 'List active, historical or accepted-normal observations.',
                    'get_observation' => 'Read an observation and its analysis details.',
                    'handle_observation' => 'Mark the specified observation recurrence handled.',
                    'accept_observation_as_normal' => 'Accept the specified anomaly recurrence as normal. Requires confirmation.',
                    'reset_observation_normal' => 'Reset an accepted-normal observation for subsequent detection.',
                    'assess_observation' => 'Assess the current observation recurrence as actionable, normal, intervention, uncertain, or clear.',
                    'list_maintenance_windows' => 'List active or historical maintenance windows.',
                    'start_maintenance' => 'Start maintenance now for a server or website for 1 to 10080 minutes. Alerts remain recorded; notifications are suppressed. Requires confirmation.',
                    'cancel_maintenance' => 'End active maintenance windows for a server or website.',
                    'list_probe_agents' => 'List eligible remote website probes within server scope.',
                    'get_website_probe_config' => 'Read website probe assignments and quorum.',
                    'update_website_probe_config' => 'Replace selected remote probes and quorum for a website; central probe remains enabled.',
                    'set_agent_probe_enabled' => 'Enable or disable the agent as a website probe; disabling detaches assignments. Requires confirmation.',
                    'create_website' => 'Create a website and primary HTTP/HTTPS or network check, optionally with authentication, headers and content assertions. Internal hosts and nonstandard ports are supported.',
                    'update_website' => 'Patch site metadata, domain and certificate thresholds; omitted fields stay unchanged.',
                    'delete_website' => 'Permanently remove a website and its monitoring history. Requires confirmation.',
                    'pause_website' => 'Pause monitoring for a website. Requires confirmation.',
                    'resume_website' => 'Resume scheduled monitoring for a website.',
                    'run_website_check' => 'Enqueue the existing checks for a website; no arbitrary request or response body.',
                    'create_endpoint' => 'Add an HTTP/HTTPS or TCP/TLS/STARTTLS endpoint, optionally with Basic/Bearer auth, custom headers and content assertions.',
                    'update_endpoint' => 'Patch an endpoint; to change a URL with stored credentials, clear them explicitly or supply replacement credentials. Secret values are write-only.',
                    'delete_endpoint' => 'Delete a non-primary endpoint. Select another primary first if needed. Requires confirmation.',
                    'list_websites' => 'List monitored websites and status within this token’s website scope.',
                    'get_website' => 'Read website status, domain expiry and certificate thresholds.',
                    'list_website_endpoints' => 'List endpoint status and origin, without credentials or URL paths and queries.',
                    'list_certificates' => 'List observed TLS certificate expiry, optionally for one website.',
                    'update_agent_config' => 'Patch the agent interval, storage poll interval, enabled flag or monitored service list. Does not change network probe settings.',
                    'list_monitored_services' => 'List services configured for monitoring on this server.',
                    'add_monitored_service' => 'Add a service to agent monitoring without changing other settings.',
                    'remove_monitored_service' => 'Stop monitoring a service; requires explicit confirmation.',
                    'set_metric_threshold' => 'Set warning and critical thresholds for a single metric, preserving other metrics.',
                    'delete_metric_threshold' => 'Remove one custom metric threshold; requires confirmation.',
                    'update_agent' => 'Queue a supported agent self-update to the shipped version; requires confirmation.',
                    'get_agent_update_status' => 'Read the status of the latest agent update.',
                    'list_metric_thresholds' => 'List explicitly configured metric thresholds.',
                    default => 'Read monitoring information.',
                },
                annotations: new ToolAnnotations(readOnlyHint: !$definition['write'], destructiveHint: str_starts_with($name,'delete_') || in_array($name,['remove_monitored_service','update_agent','update_agent_config','pause_website','update_endpoint','set_agent_probe_enabled','update_website_probe_config','resolve_incident','accept_observation_as_normal','start_maintenance'],true), idempotentHint: true, openWorldHint: in_array($name,['create_website','create_endpoint','update_endpoint','resume_website','run_website_check','update_website_probe_config','set_agent_probe_enabled','update_agent','send_notification'],true)),
                inputSchema: ['type'=>'object','properties'=>$definition['properties'],'required'=>$definition['required'],'additionalProperties'=>false],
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
        } catch (OperationException $e) {
            return CallToolResult::error([new TextContent($e->getMessage())]);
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
