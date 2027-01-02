# Management API and MCP — v0.11.1

MirvMon 0.10.0 provides 60 MCP tools and 61 REST operations with 26 independently selectable permissions. This guide describes the implemented monitoring-management surface; it is not a remote shell or an API for every administration screen.

## Coverage inventory

| Existing UI area (AppFactory routes) | Management surface | Permission / planned scope |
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
| Notifications | Send messages via already configured channels; configuration and queue administration are outside the current API scope | notifications:send |
| Public status settings, defaults, connectivity | explicit administrative scopes; no credential disclosure | settings:manage |
| Users, backup/restore, audit retention | separate privileged workflows; no general MCP exposure by default | deferred |

Agent ingestion and browser session/CSRF paths stay unchanged. REST and MCP
must share typed operations, authorization and DTO projections; neither should
call browser routes via a fabricated session or bypass business validation.
Mutations require audit, idempotency, confirmation for destructive actions,
and appropriate object authorization. Do not expose agent tokens, installer
credentials, passwords, process arguments by default, arbitrary execution or
arbitrary ad-hoc network requests outside configured monitoring. Private and local addresses are valid targets. REST errors use
the existing error envelope; MCP will use JSON-RPC and scoped discovery.
Production continues to use app and db only.

## Initial implemented slice

GET /api/v1/management/servers?after=0&limit=50
GET /api/v1/management/servers/{id}

Only management Bearer credentials with servers:read are accepted. Browser and
agent credentials do not grant access. Token hashes are stored separately;
expiry, revocation and active administrator ownership are checked on each call.
Optional server and website IDs restrict both listing and direct lookup. A restricted
lookup returns 404 just like a missing resource. Page size 1–100; use next_after
until null (a full last page may be followed by an empty page). Responses use
an explicit non-secret projection and Cache-Control: no-store.

## Token administration

Settings → API and MCP tokens. The Create token button opens a modal with
name, individual permissions, resource access and a lifetime in days.
Zero means no expiry; 1–365 means a finite lifetime. New tokens retain an
APP_KEY-encrypted copy in addition to the SHA-256 authentication hash.
The owning active administrator can explicitly show an active token again
using its table button. The reveal action is POST with CSRF protection,
no-store response and an audit event without the credential. Revocation
removes the encrypted copy. The normal list never includes the secret
or ciphertext. Tokens from 0.10.0 continue to authenticate until expiration
or revocation, but cannot be revealed because only their hash was stored.
Reissue them if the value has been lost. Do not lose or disclose APP_KEY.

Use the Connection guide modal for the installation-specific MCP URL
and LM Studio mcp.json example with a placeholder Bearer token. The ChatGPT
web instructions describe native OAuth with dynamic client registration.
Do not put credentials in the URL or disable authentication.

REST and MCP share a limit of 120 authenticated requests per minute per token.

## MCP

POST /mcp — Streamable HTTP using the official PHP MCP SDK (mcp/sdk 0.10).
Send an Authorization: Bearer header with a management token. The transport is
sessionless and tools-only. The list_servers and get_server tools use the same ServerReadService and object restrictions as REST. Other operations share the typed inventory registry and business services.
Set PUBLIC_BASE_URL to the canonical deployment URL for remote clients;
without it MCP accepts only loopback Host values. Browser origins are checked
by the SDK. No CORS origins are enabled. Do not expose a plain HTTP deployment
to the public internet.

Integration tests exercise both the handshake-era protocol 2025-11-25
and per-request stateless revision 2026-07-28, tool discovery (including
pagination), scoped reads and writes, token revocation and expiry, Origin
validation and shared rate limits. Actual ChatGPT and LM Studio connection
acceptance remains unverified. A client must support Streamable HTTP and
sending a management Bearer credential or obtaining a resource-bound OAuth access token.

## Native OAuth connection (ChatGPT web)

The server supports OAuth authorization code + PKCE S256, dynamic client
registration (DCR), protected-resource metadata, authorization-server
metadata, token exchange, refresh and revocation. Set PUBLIC_BASE_URL to
the canonical HTTPS origin; the proxy must forward /.well-known/* and
/oauth/* as well as /mcp. Literal loopback HTTP is allowed for development.

In ChatGPT web, use Plugins → + → Add custom MCP server where available.
Set the URL to the public /mcp endpoint, Streamable HTTP, OAuth, DCR.
Leave client ID and secret empty when dynamic registration is selected.
Use these scopes for full monitoring management:

    mirvmon:read mirvmon:write mirvmon:delete offline_access

Read-only: mirvmon:read offline_access. The administrator signs in to
MirvMon, checks the client name, callback URL and requested access, and
explicitly approves or denies. OAuth permissions are hierarchical: read,
write (including agent updates and notifications, excluding delete scopes),
and delete (all 26 permissions). OAuth grants cover all monitored objects;
manual tokens retain independently selectable permissions and object scopes.

Access tokens expire after one hour; refresh grants expire after 30 days
from the initial consent. Refresh rotates both tokens without changing the
management credential ID. Reuse of a rotated refresh token revokes the grant.
OAuth credentials are valid only for the canonical MCP resource, not REST.
OAuth connections are shown in API and MCP tokens, with their refresh-grant
expiry and a revoke button; OAuth token values are not recoverable.
Manual Bearer tokens remain valid. Backup restore revokes existing grants.
Do not log authorization codes, token responses or request bodies.
DCR uses a bounded registration quota; production proxies can apply
additional reasonable rate limits without breaking OAuth callbacks.
CIMD, OIDC, client credentials and public listing are not implemented.

Service integration tests cover discovery, PKCE, token exchange, permission
boundaries, refresh rotation/reuse and revocation; HTTP tests cover consent,
CSRF and authenticated MCP initialization with a synthetic browser session.
Real ChatGPT connection remains to be verified after deployment.

## Quick start

Create a management token in Settings → API and MCP tokens. Use the
canonical HTTPS origin of your installation (the examples use
monitor.example.test). Supply the Authorization header with the token on
every request. Do not put credentials in the URL or commit them to Git.

    curl -H "Authorization: Bearer $MIRVMON_TOKEN" \
      https://monitor.example.test/api/v1/management/overview

The token needs monitoring:read for this example. For MCP, configure a
remote Streamable HTTP server at https://monitor.example.test/mcp with
the same Authorization header in a compatible client. Follow nextCursor
on tools/list. Choose permissions and object access to match the job.

The generated [OpenAPI 3.1 document](management-openapi.json) describes all
REST request parameters, required scopes, request bodies and generic
response envelopes. Regenerate it with bin/management-openapi whenever the
operation registry changes. Response fields are not yet fully typed in the
OpenAPI document.

## Release boundaries

Non-HTTP network checks run centrally; distributed network checks,
separate XMPP connection and virtual-host names, XMPP server-to-server
support, and local checks independent of Internet connectivity are deferred.
Existing distributed HTTP probes and agent protocol are unchanged.
Notification administration, credentials enrollment, user management,
backup/restore and global/public-status configuration remain in the UI.
Future scheduled maintenance is not included. Do not treat unverified
GUI client compatibility as tested.

## Inventory management

| REST (under /api/v1/management) | MCP tool | Scope |
| --- | --- | --- |
| GET /groups | list_groups | groups:read |
| GET /groups/{id} | get_group | groups:read |
| POST /groups | create_group | groups:write |
| PATCH /groups/{id} | update_group | groups:write |
| DELETE /groups/{id} | delete_group | groups:delete |
| POST /servers | create_server | servers:write |
| PATCH /servers/{id} | update_server | servers:write |
| DELETE /servers/{id} | delete_server | servers:delete |

JSON request bodies are used for mutations. MCP uses the same arguments with
an integer id for existing resources. All writes require a unique request_key
(1–128 ASCII letters/digits or underscore, dot, colon, hyphen). An exact
retry under the same token returns the stored result, including across REST
and MCP; changed arguments return conflict. The business change, audit event
and stored result are transactional. Deletions require confirmed=true and a
separate delete scope. Deleting a server removes its monitoring data; deleting
a group ungroups its members. Only test fixtures were deleted in development.

Creation requires name; server profiles support address, description and
group_id. Group profiles support description, icon and color. PATCH preserves
omitted fields; nullable fields may be explicitly cleared. Server creation
initializes default agent configuration but never returns agent credentials.
Group operations and server creation require unrestricted server access.
Restricted server tokens may update or delete their own listed IDs, but may
not move a server to another group. Read and write/delete scopes are separate.

Agent settings, monitored services, thresholds and agent updates are documented below. Notification configuration stays in the browser UI by design; distributed probe settings are documented below.

## Server diagnostics

| GET path under /api/v1/management/servers/{id} | MCP tool | Scope |
| --- | --- | --- |
| /metric-types | list_metric_types | diagnostics:read |
| /metrics?metric=cpu_load&period=24h | get_metrics | diagnostics:read |
| /latest-metrics | get_latest_metrics | diagnostics:read |
| /services | get_services | diagnostics:read |
| /processes | get_processes | diagnostics:read |
| /storage-health | get_storage_health | diagnostics:read |
| /storage-health/history?period=24h&limit=25 | get_storage_health_history | diagnostics:read |
| /thresholds | list_metric_thresholds | diagnostics:read |
| /agent/config | get_agent_config | agents:read |
| /agent/status | get_agent_status | agents:read |

Metric history accepts a single named metric and one of 1h, 6h, 24h, 7d,
30d, 90d, 1y, using the existing raw/hourly/daily repository aggregation.
Metric types are paginated by integer ID (after); latest metrics, services
and explicit thresholds by name (after_name). Pages are limited to 100.
Service rows include the effective status and `state_reason` (`waiting`
activation, disabled activator, failures, unknown/legacy metadata) plus bounded
systemd activation metadata when reported by a capable agent; see
[Мониторинг служб](services.md).
Process snapshots return at most 100 records per top list and omit command
lines. Agent settings are a read-only projection; no credential hashes or
installer secrets are returned. Server object restrictions apply to all
diagnostics and agent reads.

Storage health endpoints expose the latest bounded RAID/SMART snapshot and
compact history (period 1h, 6h, 24h, 7d or 30d; limit 1–100). Statuses
distinguish healthy (`ok`/`healthy`), `degraded`, `failed`, `partial`,
`no_access`, `unsupported`, `not_present` and `unknown`; old agents without
storage reporting are returned as `unsupported`/`agent_unsupported` and are
never presented as healthy. Current responses include `fresh`, `stale`,
`freshness`, `reason`, `stale_after_seconds` and separate `last_known` data:
stale snapshots, offline/inactive servers, capability loss and incomplete
SMART telemetry never appear as current healthy state, while history remains
available. Stable device/array `id` values are hashed identifiers (raw serial
numbers are not returned); alert identity survives renames and does not falsely
recover a replaced or disappeared disk. NVMe controller identity is preferred
over namespace-specific identifiers. Agent/capability changes require a new
storage report (`capability_changed`); delayed same-epoch storage snapshots
remain eligible independently of host-only reports, while conflicting or
pre-transition identities stay history-only, and stale or incomplete subsystem
data never clears active alerts. NVMe wear is reported without clamping values above
100. History keeps at most 60 days of raw snapshots. Deployment and schema
details are in [Мониторинг RAID и SMART](storage-health.md).

## Agent and threshold management

| Method/path under /api/v1/management/servers/{id} | MCP tool | Scope |
| --- | --- | --- |
| PATCH /agent/config | update_agent_config | agents:configure |
| GET /agent/services | list_monitored_services | agents:read |
| POST /agent/services | add_monitored_service | agents:configure |
| DELETE /agent/services | remove_monitored_service | agents:configure |
| PUT /thresholds | set_metric_threshold | thresholds:write |
| DELETE /thresholds | delete_metric_threshold | thresholds:write |
| POST /agent/update | update_agent | agents:update |
| GET /agent/update | get_agent_update_status | agents:read |

Agent configuration is a patch of interval_seconds (10–86400),
storage_poll_interval_seconds (60–86400, for storage_health_v1 agents),
enabled and monitor_services (up to 500 strings, each up to 255 bytes).
Omitted fields are preserved. Network probe settings are deliberately excluded from this
scope because probe assignments affect websites. Services can also be added
and removed individually. These operations configure observation, not the
running state of an OS service.

Threshold writes take metric (a known metric name), finite warning and critical
numbers (critical >= warning), and optional duration/recovery in seconds
(0–86400). Each write affects only one metric. Existing values or configured
defaults supply omitted timing settings. Removing a threshold or monitored
service requires confirmed=true, as does a self-update request.

Agent updates use the existing typed artifact catalog and update queue, never
a caller-provided binary, URL or shell command. Ineligible or already-running
updates return conflict. The update status does not return agent credentials.

All writes are scoped to the server and use the same transactional
request_key replay/audit as inventory operations. A database restore revokes
all restored management tokens and discards their request replay records;
administrators must create fresh integration credentials after restore.

## Website and TLS diagnostics

| GET path under /api/v1/management | MCP tool | Scope |
| --- | --- | --- |
| /websites | list_websites | websites:read |
| /websites/{id} | get_website | websites:read |
| /websites/{id}/endpoints | list_website_endpoints | websites:read |
| /certificates | list_certificates | certificates:read |
| /websites/{id}/certificates | list_certificates (id filter) | certificates:read |

Website access is independently restricted by optional website IDs on a token.
The list and certificate listing only include visible websites; direct
access to an excluded website returns 404. Group-wide operations require
unrestricted access to both servers and websites, since groups are shared.
A restricted website token cannot delete a server assigned as a probe to
a website outside its allowed IDs. Endpoint diagnostic results expose only
the URL origin, not query strings, paths, credentials, headers, body content
or assertion values. TLS status is the last observed state; days_remaining
is calculated at query time from the recorded not_after. Lists use cursor
pagination (after, limit up to 100). The diagnostic operations are read-only. The write operations below use the same validated repository as the browser UI.


## Website management

| Method/path under /api/v1/management | MCP tool | Scope |
| --- | --- | --- |
| POST /websites | create_website | websites:write |
| PATCH /websites/{id} | update_website | websites:write |
| DELETE /websites/{id} | delete_website | websites:delete |
| POST /websites/{id}/pause | pause_website | websites:write |
| POST /websites/{id}/resume | resume_website | websites:write |
| POST /websites/{id}/check | run_website_check | checks:execute |
| POST /websites/{id}/endpoints | create_endpoint | websites:write |
| PATCH /websites/{id}/endpoints | update_endpoint | websites:write |
| DELETE /websites/{id}/endpoints | delete_endpoint | websites:delete |

Create a site with name, url and request_key. Optional site settings include
registration_domain, domain_check_enabled, default_interval_seconds and
TLS/domain warning/critical day thresholds. The primary endpoint supports
GET/HEAD, interval and timeout, redirect and status checks, response time
thresholds and TLS expiry monitoring. Additional endpoints support name and
is_primary. PATCH and DELETE identify a single endpoint via endpoint_id.
Deleting the primary endpoint requires selecting another primary first.
All writes use the existing replay/audit transaction. Deletion and pausing
require confirmed=true. Manual checks enter the existing bounded queue and
return the number enqueued, not the response body.

HTTP/HTTPS monitoring intentionally accepts private IPv4/IPv6, localhost,
internal names and nonstandard ports as the browser UI does. There is no
mandatory IP/subnet allowlist. Creating sites requires all-website access;
the site-scoped token can modify its own objects. Operations that affect
assigned remote probes also require access to those servers. The existing
endpoint count, interval, timeout, redirect and queue limits apply.

Changing a stored endpoint URL or expanding credential redirect origins
must not silently reuse stored credentials or custom headers. This invariant
is enforced by the shared repository for UI and API. API/MCP can explicitly clear stored authentication and headers with clear_credentials=true or supply replacement credentials in the same request. Secret values are not
included in responses, audit or replay records. Tests use synthetic internal
addresses and only enqueue jobs; they do not contact production services.

## Distributed probe management

| Method/path under /api/v1/management | MCP tool | Scope |
| --- | --- | --- |
| GET /probes | list_probe_agents | probes:read |
| GET /websites/{id}/probes | get_website_probe_config | probes:read |
| PUT /websites/{id}/probes | update_website_probe_config | probes:write |
| PATCH /servers/{id}/agent/probe | set_agent_probe_enabled | probes:write |

The assignment update takes agent_ids (integer IDs, up to 100), quorum,
and request_key. The central probe remains enabled, and the quorum cannot
exceed the selected number of probes including the central one. The
existing repository validates agent capability and enabled state. The list
of eligible agents is scoped to the token's servers; assignment reads
indicate partial results if some assigned agents are outside scope.
A token cannot replace assignments involving servers outside its scope.
Agent probe toggling requires enabled, confirmed=true and request_key;
disabling detaches assignments and adjusts quorum using the shared UI
service. Disabling an agent or its probe must not affect websites outside
the token's website scope. These are configuration changes, not arbitrary
remote command execution.


## Operational workflows

| Method/path under /api/v1/management | MCP tool | Scope |
| --- | --- | --- |
| GET /incidents | list_incidents | incidents:read |
| GET /incidents/{id} | get_incident | incidents:read |
| POST /incidents/{id}/resolve | resolve_incident | incidents:manage |
| GET /observations | list_observations | observations:read |
| GET /observations/{id} | get_observation | observations:read |
| POST /observations/{id}/handle | handle_observation | observations:manage |
| POST /observations/{id}/accept-normal | accept_observation_as_normal | observations:manage |
| POST /observations/{id}/reset-normal | reset_observation_normal | observations:manage |
| POST /observations/{id}/assess | assess_observation | observations:manage |
| GET /maintenance | list_maintenance_windows | maintenance:read |
| POST /maintenance/start | start_maintenance | maintenance:manage |
| POST /maintenance/cancel | cancel_maintenance | maintenance:manage |

Incident lists use the UI's incident repository, including availability-only
outages, with view=active or history, optional source_type, server_id,
website_id and severity, and bounded limit/offset (up to 100 per page).
Only records with source=alert have resolvable alert IDs: id in the active
view and source_id in history. Availability-only outages are actual observed
state and cannot be manually resolved as alerts. Resolving a record requires
confirmed=true and request_key and invokes the shared UI manual-resolution
service, including the existing configured server resolution notification.
It does not set the server or website to healthy.

Observation lists use view=active, history or normal, optional server_id
and cursor pagination (after, limit). Observation writes require the current
recurrence_count and request_key. A stale recurrence returns 409. Accepting
an anomaly as normal additionally requires confirmed=true. Assessment
outcomes are actionable, normal, intervention, uncertain and clear.
Assessment is distinct from accepting an anomaly as normal.

Maintenance starts immediately, matching the current UI. Use source_type
(server or website), source_id, duration_minutes (1 to 10080),
optional reason, confirmed=true and request_key. Cancelling ends all active
windows for the specified source; use source_type, source_id and request_key.
Maintenance keeps incident collection active and suppresses notifications
according to existing application policy. Lists support view=active or all,
server_id, website_id, after and limit. Future scheduled windows and editing
individual windows are not implemented in the existing UI or this API.

All reads enforce independent server and website scopes before pagination;
writes verify ownership of the affected object. The existing idempotency
and audit transaction covers all mutations. Read-only credentials cannot
resolve incidents, change observation decisions or start maintenance.


## Notifications and infrastructure reports

| Method/path under /api/v1/management | MCP tool | Scope |
| --- | --- | --- |
| POST /notifications/send | send_notification | notifications:send |
| GET /overview | get_overview | monitoring:read |
| GET /reliability | get_reliability_report | monitoring:read |

send_notification accepts title (up to 180 bytes), message (up to 3000
bytes), request_key and optional channel (all, email, telegram, chimeport;
default all). This is an explicit manual system message, independent of
incident notification rules and object maintenance windows. The worker
uses already configured global destinations. ChimePort uses its configured
channel override, otherwise monitor/system, with normal priority.
The response reports jobs queued, not successful delivery. If no enabled
destination matches, the operation returns 409. Repeating an identical
request with the same token and key does not enqueue duplicates. This scope
grants manual sending to configured global destinations independently of
server/website object access; no credentials, arbitrary recipients or
channel configuration are exposed. No queue administration is added.

get_overview counts servers by current UI-compatible status, separates
disabled servers and paused websites, and counts unresolved alerts within
the token's object scope. get_reliability_report uses the existing report
calculator for period=7 or 30 (string), source_type=server or website
(default server), and limit/offset pagination. It returns availability,
sample coverage, reportable status and incident statistics. Report results
are filtered to authorized objects before pagination; the current report
calculation still processes the installation's data internally.
MCP tools/list is paginated by the SDK; follow nextCursor to enumerate
all available tools.


### HTTP endpoint authentication and assertions

The create_website, create_endpoint and update_endpoint operations accept
auth_type (none, basic or bearer), auth_username, auth_secret, headers
(a list of name/value objects), credential_redirect_hosts (HTTP origins),
and content_checks (a list of page_text or css assertions, with needle and
optional selector). The same endpoint validator used by the browser enforces
header restrictions, authentication validity, assertion limits and the
GET/HEAD distinction. Omitting these fields preserves existing values on
PATCH; an explicit empty headers or content_checks list clears that list.
auth_type=none clears authentication. clear_credentials=true clears both
authentication and headers, and cannot be combined with replacement settings.
For an endpoint with saved credentials, changing the URL or expanding
credential redirect origins requires clearing or supplying replacement
credentials explicitly.

Read endpoints expose auth_type, has_auth, has_headers and
content_check_count only, not saved credentials, header values, assertion
text or full URLs. Requests with new sensitive settings use a keyed
request digest derived from the installation key, with no plaintext in
the replay record or operation audit. As with other credentials, clients
must protect their request history and use HTTPS.

## Network service monitoring

Network endpoints are managed with the existing create_website,
create_endpoint, update_endpoint and delete_endpoint operations and the same
REST paths. Enter one of the following URLs in the site form or the API:

| URL scheme | Example |
| --- | --- |
| TCP connection | tcp://db.internal:5432 |
| Direct TLS | tls://mail.internal:993 |
| SMTP STARTTLS | smtp+starttls://mail.internal:587 |
| IMAP STARTTLS | imap+starttls://mail.internal:143 |
| POP3 STARTTLS | pop3+starttls://mail.internal:110 |
| XMPP client STARTTLS | xmpp+starttls://chat.internal:5222 |

The port must be explicit; no path, query, credentials or fragment is
accepted for network URLs. Private addresses, localhost, IPv6 (bracketed),
internal DNS names and nonstandard ports are supported. HTTP status and
redirect options do not apply. HTTP authentication, headers and content
assertions cannot be used with these endpoints.

Availability checks reuse the website check queue, interval, timeout,
sample history, response time thresholds, incident state machine, pause,
manual checks and maintenance settings. Network endpoints have no HTTP
status code. The worker performs only a TCP connection or a fixed
pre-authentication TLS/STARTTLS negotiation and certificate validation.
No application authentication or arbitrary commands are sent. The transport
bounds reply bytes and uses a monotonic negotiation deadline; OS DNS
resolution may take longer than the configured connection timeout.

Set tls_expiry_enabled=true to schedule certificate expiry checks on TLS
and STARTTLS endpoints. TLS targets are synchronized with the endpoint
configuration. Expiry uses the parent website's tls_warning_days and
tls_critical_days thresholds, and the standard notification channels and
maintenance/cooldown policy. One open incident changes severity as the
certificate crosses thresholds; delivery keys distinguish warning and
critical notifications. The detail page shows certificate status, expiry
and remaining days. list_certificates and list_website_endpoints include
the protocol. Plain TCP does not have a TLS certificate.

For this increment, all non-HTTP checks run on the central worker, not
remote agents. They use central availability (quorum one), even in a site
that also has distributed HTTP checks. Existing central-worker Internet
connectivity gating is unchanged. XMPP currently uses client-to-server
STARTTLS with the configured host name for the stream and certificate;
server-to-server, separate connection/virtual-host names and XMPP-specific
SRV-ID/XMPPAddr identities remain future work.

No new database migration or MCP tool name is needed for these endpoints.
