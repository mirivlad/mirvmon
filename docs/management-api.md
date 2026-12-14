# Management API and MCP — development contract

The first slice is read-only. It is not a complete MCP implementation.

## Coverage inventory

| Existing UI area (AppFactory routes) | Management surface | Planned permission |
| --- | --- | --- |
| Dashboard, reliability, groups | overview, reliability, group list/detail | monitoring:read |
| Servers, agent fleet, server detail | server list/detail, metrics, status, services, processes | servers:read, diagnostics:read |
| Groups and servers create/edit/delete | shared management services, explicit deletion confirmation | servers:write, servers:delete |
| Agent config, monitored services, thresholds, probe toggle | validated typed settings | agents:configure |
| Agent single/bulk update | existing typed AgentUpdateService; no arbitrary commands | agents:update |
| Agent installer generation and token regeneration | privileged credential workflow; not general MCP output | agents:credentials |
| Sites, endpoints, settings, pause/resume/check, TLS | site read/write/delete and queue-backed checks | websites:read/write/delete, checks:execute |
| Alerts, observations and assessments | existing lifecycle actions, distinguish operator resolution from recovery | incidents:manage, observations:manage |
| Server/site maintenance | start/cancel; no suppression of data collection | maintenance:manage |
| Notifications, queue, recipients | sanitized settings and typed test/retry actions | notifications:read/manage |
| Public status settings, defaults, connectivity | explicit administrative scopes; no credential disclosure | settings:manage |
| Users, backup/restore, audit retention | separate privileged workflows; no general MCP exposure by default | deferred |

Agent ingestion and browser session/CSRF paths stay unchanged. REST and MCP
must share typed operations, authorization and DTO projections; neither should
call browser routes via a fabricated session or bypass business validation.
Mutations require audit, idempotency, confirmation for destructive actions,
and appropriate object authorization. Do not expose agent tokens, installer
credentials, passwords, process arguments by default, arbitrary execution or
unrestricted network probes. Preserve existing SSRF controls. REST errors use
the existing error envelope; MCP will use JSON-RPC and scoped discovery.
Production continues to use app and db only.

## Initial implemented slice

GET /api/v1/management/servers?after=0&limit=50
GET /api/v1/management/servers/{id}

Only management Bearer credentials with servers:read are accepted. Browser and
agent credentials do not grant access. Token hashes are stored separately;
expiry, revocation and active administrator ownership are checked on each call.
Optional server IDs restrict both listing and direct lookup. A restricted
lookup returns 404 just like a missing resource. Page size 1–100; use next_after
until null (a full last page may be followed by an empty page). Responses use
an explicit non-secret projection and Cache-Control: no-store.

## Token administration

Settings → API and MCP tokens. An active administrator can create or revoke
their own token, with a lifetime of 1–365 days and explicit access to all or
selected server IDs. The token is shown only in the creation response; hashes
are never shown. Creation and revocation are audited without credential values.
REST and MCP share a limit of 120 authenticated requests per minute per token.

## MCP

POST /mcp — Streamable HTTP using the official PHP MCP SDK (mcp/sdk 0.10).
Send an Authorization: Bearer header with a management token. The transport is
sessionless and tools-only. The first tools are list_servers and get_server;
they use the same ServerReadService and object restrictions as REST.
Set PUBLIC_BASE_URL to the canonical deployment URL for remote clients;
without it MCP accepts only loopback Host values. Browser origins are checked
by the SDK. No CORS origins are enabled. Do not expose a plain HTTP deployment
to the public internet.

The current integration test exercises the handshake-era protocol 2025-11-25,
tool discovery, scoped reads, token revocation and expiry, Origin validation
and shared rate limits. Compatibility with actual ChatGPT and LM Studio clients
and the SDK's modern protocol path has not yet been verified.

## Outstanding before a production release

Complete read and write operation coverage (including servers and agents),
group/site scope rules, mutation idempotency, security/backup-restore review,
OpenAPI, network probe types, and client and browser acceptance testing.
This is a development branch, not a supported release.
