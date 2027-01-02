# Changelog

Released sections below were reconstructed from the repository tag boundaries and
Git history. Until a release tag is created, current work stays under
`Unreleased`.

## Unreleased

- Keep the verified created GitHub Release as the authoritative object when the GitHub Releases list endpoint briefly omits it immediately after creation, so lifecycle promotion completes without a transient failure or retry.
- Automatically update an installed TimescaleDB extension to the pinned database image version during app startup in a separate fresh database session before migrations, workers and HTTP; restrict automatic updates to the supported PostgreSQL 17 + TimescaleDB 2.28.x matrix (rejecting cross-line targets/installed versions and unsupported PostgreSQL majors before SQL/migrations), handle fresh/already-current databases idempotently, fail closed with actionable diagnostics for newer versions, missing update paths, insufficient `ALTER EXTENSION` privileges and SQL/lock timeouts while distinguishing unknown connection outcomes from confirmed rollbacks and observing actual state after failure for retry, serialize concurrent migration ledger creation under the existing advisory lock, add real isolated Compose v0.11.0/TimescaleDB 2.28.3 -> 2.28.5 acceptance coverage (redeploy, repeat, fresh, concurrent, interruption, retry and negative cases), and document the automatic Compose flow plus external database matrix/backup/rollback limits.

## 0.11.3

- Patch release superseding the unpublished `v0.11.1` and `v0.11.2` tags: both immutable tags remain without published images or GitHub Releases. `v0.11.1` tag CI failed in combined OCI metadata validation; `v0.11.2` tag CI failed because Trivy ignored `--platform` for multi-platform OCI layout directories. `v0.11.3` fixes both validation paths and is the first published release containing the changes below.
- Scan exact single-platform OCI sub-layouts derived from the verified combined layout for the local release gate, preserving platform/config digest identity, then push the unchanged combined layout by digest, verify remote descriptors and rescan both platforms remotely.
- Security audit of final container images (TMS #372): update runtime to FrankenPHP 1.14.3 / PHP 8.5.14 and purge build toolchain from the runtime, update isolated Go toolchain to 1.26.12 and Composer to 2.10.3, update TimescaleDB to 2.28.5-pg17 (PostgreSQL 17.12), add fail-closed Trivy policy with complete metadata/OS/Go target validation, path-scoped legacy-agent and pinned database exceptions; build and scan exact OCI layouts before any public push, verify remote digests/manifests, gate pinned database digest on both architectures, test isolated 2.28.3→2.28.5 upgrade, and promote latest/stable/aliases only from confirmed published releases with resumable lifecycle and fail-closed registry digest lookups; document the audit in `docs/docker-image-security.md`.
- Harden native-agent self-update: atomically replace the installed executable without a missing-binary window, persist a SHA-256 transaction journal before stopping the service, add a stable trusted `recover-update` helper invoked by Linux update launcher/enabled boot unit/SysV watcher and Windows watchdog/SCM recovery actions (`--ensure-service` for crashes without journal)/boot task, serialize replacement and recovery with an exclusive OS-released interprocess lock, automatically migrate existing launcher/units/watcher on privileged entry before a new transaction, retain the journal and update state until the old service is confirmed (including ambiguous stop timeouts), report rollback file restoration separately from old-service restart failures, and bound version checks/service commands with process-group cleanup.
- Add Linux MD RAID and SMART (ATA/SAS/NVMe) storage health monitoring via optional `smartctl` JSON and `/proc/mdstat`, with explicit unknown/unsupported/no-access states, configurable polling, bounded timeouts and unchanged old-agent compatibility.
- Add storage health UI tab, overview summary, bounded history, management REST/MCP read endpoints, storage alerts with notifications, and migration 042.
- Add 60/61 management MCP/REST operation counts and OpenAPI schemas for the new storage endpoints.
- Harden storage health: require explicit SMART health proof and parse smartctl exit bitmask (temperature-only/read-error/invalid-signaled telemetry is unknown, never healthy); freshness/capability-loss/offline states hide stale healthy data while preserving last-known/history and active alerts; stable hashed disk/array identity prevents false recovery on rename/replacement, prefers NVMe controller identity over namespace identities and deduplicates NVMe namespaces per controller; preserve raw NVMe wear values above 100.
- Track agent/capability identity epochs and report ordering (migrations 043–044) so delayed envelopes cannot overwrite newer agent capabilities and capability regain requires a fresh post-transition storage report; separate identity observation order from storage eligibility so newer same-epoch delayed storage snapshots still update current/alerts while conflicting or pre-transition snapshots stay history-only; validate target subsystem completeness before resolving storage alerts.

## 0.10.2

- Add native MCP OAuth authorization code + PKCE S256, DCR, discovery, explicit administrator consent, access/refresh rotation and revocation.
- Add hierarchical mirvmon:read, mirvmon:write and mirvmon:delete OAuth scopes with offline_access support. Keep the existing manual-token permissions and object restrictions unchanged.
- Bind OAuth credentials to the MCP resource, retain stable management identity across refreshes and revoke OAuth grants during disaster recovery.
- Update the ChatGPT web connection guide; migration 040 adds OAuth storage.


## 0.10.1

- Move token creation into a responsive modal with a select-all permissions option and preserve invalid form input.
- Support non-expiring management tokens by entering 0 days.
- Permit explicit repeat display of active new tokens by their owning administrator, using encrypted storage, CSRF, audit and no-store responses. Preserve hash-only token compatibility.
- Add a connection guide modal with an installation-specific MCP URL, LM Studio JSON example and conditional ChatGPT web instructions.
- Migration 039 makes the expiry nullable and adds encrypted token storage; revocation and DR restore discard the encrypted copy.


## 0.10.0

- Add management REST API and MCP Streamable HTTP with 58 tools, 59 REST operations, 26 scopes, server/website restrictions, expiring/revocable tokens, audit and idempotent writes.
- Manage server and group inventory, agent configuration and supported updates, diagnostics, thresholds, sites, HTTP authentication and assertions, distributed HTTP probe assignments, incidents, observations and maintenance windows.
- Read infrastructure overview and reliability reports; send text messages via configured SMTP, Telegram and ChimePort destinations without changing notification configuration.
- Add central TCP, direct TLS and SMTP/IMAP/POP3/XMPP client STARTTLS monitoring to existing endpoint scheduling, history, alerts and certificate expiry checks. Display TLS certificate details and update warning/critical severity.
- Add generated OpenAPI request contract and MCP integration coverage for 2025-11-25 and 2026-07-28.
- Apply migrations 035–038 automatically; no new Compose service or agent protocol change. Distributed non-HTTP checks, XMPP s2s and offline-independent local checks remain future work.


## 0.9.11

- Redesign Notifications settings with three equal delivery methods (Email, Telegram and ChimePort) in one responsive form; remove text calling ChimePort an extra channel.
- Place shared severity/cooldown rules below all methods, with one Save action and one link to the delivery queue.
- Add independent Test Email / Test Telegram / Test ChimePort buttons; each queues jobs only for the selected method.
- Save all notification settings in one PostgreSQL transaction. Invalid settings from any method roll back the entire form; masked stored credentials remain unchanged when left blank.
- Retain legacy notification endpoints for compatibility, keep Telegram delivery enabled and agent protocol unchanged.


## 0.9.10

- Add web-managed ChimePort settings in Settings → Notifications, beside SMTP and Telegram.
- Encrypt source token in PostgreSQL and keep it out of the UI.
- Preserve Docker legacy configuration until an administrator saves the form, then use DB settings (including explicit disable).
- Add a ChimePort-only test button and queue link. No changes to Telegram/Email configuration or agent protocol.
- Add migration 034 and regression tests.


## 0.9.9

- Add optional independent ChimePort notification transport to the durable outbox, keeping Telegram and email deliveries unchanged.
- Route all monitoring alerts to one selected ChimePort channel via `CHIMEPORT_CHANNEL=servers`, or use per-category channels by default.
- Preserve event deduplication and retry semantics; honor HTTP 429 `Retry-After`, validate TLS and avoid leaking credentials.
- Add SQL migration 033 for the third notification channel, integration tests, operator guide, and versioned Docker instructions.
- Agent protocol unchanged; existing agents require no update.


## 0.9.8

- Confirm MirvMon connectivity loss only after three consecutive failed quorum probes, and recovery after two consecutive successful probes, reducing false recovery notifications during transient DNS/TCP issues.
- Keep the previous confirmed state from being refreshed while a connectivity transition is pending, so stale results become unknown rather than silently trusted.
- Log failed probe targets, error reasons, elapsed milliseconds, and confirmed connectivity state for troubleshooting.
- Align quorum, check interval and target timeout controls on a single row, with the quorum description underneath.
- Add regression tests and troubleshooting documentation. No database migrations or agent protocol changes.

## 0.9.7

- Security: rebuild the web application on FrankenPHP 1.13.2 with PHP 8.5.12, fixing PHP2Shell (CVE-2026-109618 and CVE-2026-109619).
- Reject Docker builds using vulnerable PHP runtimes; update versioned production examples and runtime contract tests.
- No database, agent protocol or configuration changes; no agent reinstallation required.

## 0.9.5

- Fixed the navbar profile dropdown button so its username and outline are visible in the resting state, not only on hover.
- The profile button now explicitly defines Bootstrap button color, border, hover, focus, open and active state variables to avoid theme/state regressions.
- Added a UI contract regression test for the visible resting state.

## 0.9.4

- Fixed false server offline/recovery notifications during an outage of MirvMon's own Internet connection: new offline assertions now require a fresh explicit external-connectivity `online` state instead of a mass-agent-loss heuristic.
- Treat stale/unknown connectivity as untrusted for both server offline decisions and centralized website network checks.
- After external connectivity returns, preserve the existing per-server recovery grace and enqueue one system notification with the outage start, end and duration instead of emitting synthetic server flaps.
- Added regression coverage for single-agent staleness during a MirvMon connectivity outage, source-free system notifications and fail-closed worker semantics.
- No database migration or agent protocol change is introduced.

## 0.9.3

- Made website reliability quorum-aware: each central primary-endpoint observation now evaluates transport against fresh results from selected remote agents while assertions remain Central-only; stale or missing remote data does not count as failure.
- Added a compact seven-day probe-point transition history to website events so operators can see which point lost or regained reachability.
- Made endpoints that cannot be safely sent to agents (auth/custom headers/self-signed TLS) automatically fall back to an effective Central-only quorum, preventing remote no-data from masking a central outage.
- Updated README, roadmap, reliability/distributed-check documentation and technical specification to match the completed 0.9 branch.
- No agent protocol, database schema, Compose service, or required environment-variable changes.

## 0.9.2

- Made Central MirvMon mandatory for every website and enforced the invariant in migration 032.
- Fixed website reliability UX so availability remains visible for partial observation windows, marked as a partial period below 95% coverage.
- Added release-version cache busting to local CSS/JS assets and made the Total servers dashboard card clear status filters.
- Kept remote agents transport HTTP(S)-only; TLS/domain/assertions remain centralized.

## 0.9.1

- Added quick website-probe enable/disable controls to server and agent-fleet views.
- Added per-site probe-point reachability dots and a visible quorum indicator.
- Reworked navigation: Servers dropdown, Settings in the user menu, matching analytics icons and active-section icon accents.

## 0.9.0

- Added distributed website transport checks through existing outbound-only MirvMon agents, with per-site probe point selection and configurable failure quorum.
- Added agent capability `website_probe_v1`, desired-state `probe_jobs` in remote config, and `probe_results` in the existing durable metrics envelope without breaking strict older agents.
- Added separate TimescaleDB storage for remote probe observations so existing central website graphs, continuous aggregates and reliability calculations keep their previous semantics.
- Added probe-point diagnostics to website details, safe handling of delayed queued observations, and UI controls for enabling agents as website probe points.
- Added migration 031. No new Compose service or required environment variable is introduced; selected agents must be updated to v0.9.0 before they can be assigned as probe points.

## 0.8.0

- Added a 7/30-day reliability report for servers and websites, including observation coverage, availability, incident duration and mean recovery time. Availability is withheld when coverage is insufficient.
- Added an opt-in public status page. Administrators choose exactly which objects and public names appear; stale observations are shown as unknown.
- Added operator outcome labels for predictive observations, bound to each recurrence, with audit history and a documented baseline quality assessment.
- Added migrations 029 and 030. No agent protocol or Compose service changes are required.

## 0.7.7

- Restored automatic website incident closure after consecutive healthy checks and capped transition counters to prevent PostgreSQL `smallint` overflow from stopping the website worker.
- Fixed the critical website summary link, shared critical/warning status groups, and the empty message for filtered site lists.
- Terminalized exhausted website check jobs, allowed manual requeue, and added website queue diagnostics; migration 028 marks older exhausted jobs as failed.
- Corrected the website benchmark to report raw sample reads and measure a representative 24-hour history without claiming an unmeasured query improvement.

## 0.7.6

- Fixed literal `\\n` text leaking from shared Twig `<head>` markup into rendered pages.
- Fixed both the main application layout and login/setup layout.
- Added a contract test preventing escaped newline sequences from reappearing in shared document heads.

## 0.7.5

- Maintenance windows now preserve suppressed alert/observation notifications and emit one explicit post-maintenance notification when the underlying problem is still active after the window ends; issues that recover during maintenance stay silent.
- Documented that maintenance does not stop agent ingestion, website checks, metric history, alert creation or incident history; it suppresses delivery only.
- Kept the current application compatible with a database one migration behind during DR acceptance, so migration 027 does not break supported backup/restore validation.
- Added the MirvMon brand mark to the README header.

## 0.7.4

- Added a canonical MirvMon visual identity to the product UI: the same telemetry mark is now used in the main navbar, authentication/setup screens and browser favicon.
- Replaced the Font Awesome placeholder brand with the MirvMon wordmark, including a light navbar variant and the standard dark/blue variant on light surfaces.
- Added the reusable SVG brand asset under `public/brand`; no database, agent protocol or deployment configuration changes are required.

## 0.7.3

- Replaced the global CPU/RAM median detector with deterministic `level_shift_v2` contextual baselines built from up to 56 days of hourly history in `APP_TIMEZONE`: same weekday/hour first, then weekday-vs-weekend/hour, then hour-of-day; the expected band preserves historical hourly minima/maxima instead of comparing fresh 5-minute peaks only with smoothed hourly averages.
- Removed global-only anomaly fallback: when contextual history is not mature enough, MirvMon stays silent instead of presenting a misleading all-day baseline as normal.
- Added explicit level-shift hysteresis: trigger disappearance is `elevated`, configured warning ownership is `incident_owned`, and an open anomaly resolves only after twelve consecutive normal 5-minute buckets using the recovery boundary for the current contextual baseline.
- Made accepted-normal CPU/RAM patterns contextual by weekday/hour and bounded load range while retaining v0.7.0/v0.7.2 accepted v1 fingerprints as compatibility hints.
- Observation notifications and UI now show the expected contextual range, median, context and history depth instead of a single opaque "usual" value.
- Added migration 026 to retire open v1 level-shift episodes; no agent protocol change or agent reinstall is required.

## 0.7.2

- Fixed anomaly episode identity: one continuous CPU/RAM deviation remains one observation and sends one notification even when its value crosses several 5-point pattern bands.
- Added operator review semantics for anomalies: `Проверено` silences the current episode without teaching MirvMon that the behavior is normal; after true recovery a later independent episode can notify again.
- Preserved `accepted_normal` as explicit pattern learning, separate from episode acknowledgement, and added migration 025 to collapse already-open duplicate anomaly rows while retaining prediction fingerprint uniqueness.
- Notification formatting now emits all relevant internal links instead of choosing only one, so observation messages include both the direct server page and observation link; server alerts/warnings/recoveries keep their direct server link when `PUBLIC_BASE_URL` is configured.

## 0.7.1

- Deduplicated disk-growth observations that represent the same filesystem through multiple mount aliases by requiring matching filesystem size, current usage and a strongly matching hourly history; `disk_used_root` is preferred as the canonical metric.
- Existing active/handled duplicate disk predictions are resolved immediately when aliases are recognized, while the canonical observation keeps its original fingerprint and notification cycle.
- Disk forecast notifications now describe prediction confidence as forecast quality and include equivalent filesystem metrics when aliases were collapsed.
- No database migration or agent protocol change is required.

## 0.7.0

- Added proactive Observations as a domain separate from incidents, with active/history/accepted-normal views and operator feedback actions.
- Added deterministic CPU/RAM level-shift detection using server-local robust historical baselines, sustained/recurrent persistence checks and threshold ownership guards.
- Added disk-growth forecasting with cleanup-aware trend segmentation, slope/R² quality gates and warning/full projections.
- Added a supervised `observation-worker` using bulk TimescaleDB reads, DR maintenance coordination, worker heartbeat diagnostics and no agent-protocol changes.
- Added observation lifecycle/deduplication so anomalies notify once per learned fingerprint, handled predictions stay quiet until the condition disappears, and later independent prediction cycles can notify again.
- Reused the existing per-server Telegram/SMTP recipient resolution through observation-specific outbox jobs without creating fake alert rows.
- Added migration 024, RU/EN UI, controller/state-machine/integration coverage and portable timeout-process test coverage for PHP images without `pcntl`.

## 0.6.9

- Centralized the `user` / `operator` / `admin` authorization semantics in one `RolePolicy` instead of duplicating string comparisons across middleware and administrative controllers.
- Preserved the existing route matrix and controller-level defense-in-depth checks while making role validation consume the same policy contract.
- Added focused unit coverage for the role catalog and admin/operator capability matrix.

## 0.6.8

- Reworked external-connectivity quorum checks from sequential `stream_socket_client` calls into one parallel cURL-multi TCP batch with a shared wall-clock deadline. A configured 10-target/10-second probe now takes at most roughly one timeout window rather than roughly 100 seconds during a full network outage.
- Preserved complete per-target diagnostics by letting the parallel batch classify every configured target before applying quorum, while explicitly disabling ambient proxy use for these raw connectivity checks.
- Added batch-connector tests and a production-connector smoke test against multiple local listening TCP endpoints.

## 0.6.7

- Split Windows installer enrollment into two purpose-separated one-time secrets: the URL carries only a download ticket, which is consumed on the first EXE generation, while the generated package receives a distinct activation credential.
- Added a dedicated database table for Windows download tickets; agent-token rotation invalidates both download tickets and activation credentials, and restore normalization consumes any surviving transient enrollment secrets.
- Reusing a downloaded Windows installer URL now returns 403, while failed package compilation revokes the freshly minted activation credential. Existing unconsumed pre-v0.6.7 Windows installer links must be regenerated.

## 0.6.6

- Made the website-monitoring network security contract explicit and consistent: website definitions are trusted administrator input, so host-reachable HTTP(S) loopback/private/link-local/internal targets remain intentionally supported rather than being presented as an SSRF isolation boundary.
- Documented the actual outbound-request controls: HTTP(S)-only URLs, no ambient proxy, bounded redirects/deadlines/body size, credential stripping on unapproved cross-origin redirects, and no response-body/secret persistence.
- Added a contract test preventing deployment/security documentation from drifting back to claims that contradict the implemented trusted-admin model.

## 0.6.5

- Restored explicit three-level authorization: `user` is read-only, `operator` may perform bounded operational actions, and `admin` remains required for structural changes, system/DR, agent credentials and agent updates.
- Closed non-admin installer issuance and related server/group mutation paths that previously inherited only authentication.
- Added operator role management in the user UI and authorization regression coverage.
- Synchronized production image examples with the release version and added a contract test so stale pinned deployment examples fail CI.

## 0.6.4

- Moved MirvMon host selection and external-connectivity probe configuration from `System / MirvMon` to the main Settings page. The system page is now diagnostics-only; existing POST endpoints remain compatible with forms opened before upgrading.

## 0.6.3

- Added administrator-managed external connectivity probe settings in `System / MirvMon`: probe targets can be added/removed, quorum, interval and per-target timeout are editable without redeploying. Environment variables remain bootstrap defaults until settings are saved in MirvMon.

## 0.6.2

- Added a supervised external-connectivity quorum probe (Cloudflare, Google and Quad9 by default). Centralized website checks pause while the quorum is lost; server offline assertions are suppressed only when the same connectivity loss coincides with a mass loss of previously observable agents. After connectivity returns, agents receive one normal offline timeout to reconnect before MirvMon can declare them offline.
- Suppress false server offline/recovery notification storms after an offline-worker observation gap: agents that were not observable while MirvMon itself was down now get one normal per-server offline timeout to reconnect before a new offline state can be asserted.
- Render notification event/contact/metric timestamps consistently in `APP_TIMEZONE` using a readable local date/time format, and show the server-side last agent contact that actually drives offline detection.
- Added missing incident-kind translations for website HTTP, assertion, performance, TLS and domain incidents.

## 0.6.1

- Fixed Backup & Disaster Recovery UI so persistent backup jobs remain visible after leaving and reopening the page instead of being discoverable only through the original `?backup=<id>` URL.
- Added a recent-backup history with queued/running/ready/failed status, file name, created/finished timestamps, archive size, exact automatic-deletion time and download links for completed archives.
- Kept active backup history auto-refreshing after returning to the page and exposed the existing 24-hour completed-backup retention directly in the UI.

## 0.6.0

- Added encrypted full Backup & Disaster Recovery through the administrator UI, including the complete PostgreSQL/TimescaleDB database and historical monitoring data.
- Added asynchronous backup/restore jobs handled by a supervised DR worker, read-only preflight, staging-database restore, forward migrations, post-restore normalization and crash-recoverable database cutover.
- Added APP_KEY-independent backup encryption and application-secret re-encryption so a backup from installation A can be restored onto a fresh installation B with a different APP_KEY.
- Preserved permanent agent credential hashes and server identities across restore so existing agents keep working unchanged; new installer issuance is guarded when the restored credential cannot be reproduced by the current APP_KEY and requires explicit token regeneration.
- Added maintenance coordination for HTTP ingestion and background workers during cutover, session invalidation, transient-state cleanup and source-version diagnostics for failed restores.
- Added a production-image A-to-B disaster-recovery acceptance test using a real Go agent, including wrong-password/corruption safety, maintenance queue retry and restoration from one supported schema revision behind current.

## 0.5.4.5

- Added middle-mouse drag panning for server metric charts without changing live-scroll behavior.

## 0.5.4.4

- Changed live server-metric viewport handling so any zoom/pan keeps its scale but shifts by the same newest-sample time delta as the underlying live series on every refresh.

## 0.5.4.3

- Keep wheel/pinch zoom in live-follow mode during automatic metric refresh while pan/drag-selected historical ranges stay pinned; live fragments now pause only for focused editable controls instead of any focused element.

## 0.5.4.2

- Fixed live server-metric redraw so a preserved zoom/pan viewport is rendered immediately after automatic refresh instead of appearing only after the next pointer interaction.

## 0.5.4.1

- Fixed live server metric refresh so user zoom/pan is remembered at interaction completion and restored by timestamp after fresh samples arrive.
- Simplified top-level page headers, aligned their icons with primary navigation, improved the agent-fleet table header spacing and removed operator-only explanatory UI noise.

## 0.5.4

- Added an agent fleet overview with current/outdated/update/attention/contact summaries, version distribution, operational filtering and direct links to per-server agent management.
- Fleet diagnostics reuse existing agent metadata, last contact, platform and update-command state; no database migration or agent protocol change is introduced for v0.5.4.
- Added visibility-aware live refresh for operational UI state across server/site/group views, active incidents, notification queue and MirvMon system diagnostics.
- Server metrics now refresh automatically every 30 seconds; unzoomed charts follow the moving period window, while zoomed/panned charts preserve their timestamp viewport across fresh data. Historical and configuration views remain stable.

## 0.5.3.1

- Fixed bulk agent-update feedback so it follows the live polled agent states instead of remaining a stale snapshot from the moment the action was submitted.

## 0.5.3

- Added administrator bulk action **Update all outdated** that reuses the existing per-agent self-update flow, skips active/current/manual-only agents, reports scheduled/running/manual counts and keeps the existing outbound polling protocol unchanged.
- Updated the modern native-agent toolchain to Go 1.26.6 while preserving the intentional Go 1.20.14 compatibility build for legacy Windows.
- Automated GitHub Release publication from validated release notes and the
  existing tag-driven image pipeline.

## 0.5.2

- Fixed website alert context so notifications contain the real website name.
- Added availability charts for server offline events and suitable HTTP, assertion
  and performance website incidents; notifications remain text-only when there is
  not enough history to build a chart.
- Kept threshold charts for numeric server metrics and improved alert chart
  selection without coupling it only to `metric_*` alerts.
- Refocused the public README and replaced legacy composite screenshots with the
  current dashboard, server-metrics and website-metrics views.

## 0.5.1

- Reworked website create/edit forms around common monitoring tasks, with advanced HTTP, authentication, redirect, self-signed and header settings kept out of the primary flow.
- Made the website detail page the primary navigation target and restored the intended operational UX instead of dropping users into CRUD editing.
- Expanded website cards with 24-hour availability, latest response time, last check time and TLS/domain expiry information when available.
- Restored and expanded website metrics UI with Chart.js, endpoint/period selection, KPI summaries and graphs for transport availability, assertion success, TTFB and total response time.
- Fixed multi-endpoint metrics rendering, weighted metric summaries, closed downtime interval reporting, existing credential preservation and edit-form normalization for status ranges and redirect origins.

## 0.5.0

- Added centralized HTTP(S) website monitoring inside the existing `app` container
  without changing the native-agent protocol or adding another Compose service.
- Added multiple endpoints per website with expected status ranges, redirects,
  text assertions, headers/auth, TLS checks and response-time thresholds.
- Added TLS certificate and domain-registration expiry checks using RDAP with a
  bounded WHOIS fallback.
- Added website state/read models, TimescaleDB history, incidents, maintenance
  integration and notification delivery through the existing outbox.
- Added website list/detail UI, overview/metrics/events/settings tabs and the
  website metrics API.
- Added the supervised `website-check-worker` with leased jobs and network work
  outside long database transactions.

## 0.4.21

- Fixed the RAM chart process tooltip so per-process memory is shown as human-readable KiB/MiB/GiB/TiB instead of a raw number mislabeled as a percentage.
- Normalized native-agent process-memory values to KiB on both Linux and Windows while preserving CPU process usage as percentages, with regression coverage for the Windows collector contract.

## 0.4.20

- Added an administrator-only, append-only **Audit log / Журнал действий** with
  actor snapshots, human-readable operation descriptions, object references,
  filtering, search, pagination and direct links back to affected objects.
- Audit successful persisted administrative mutations across servers and groups,
  thresholds, maintenance, notification settings, agent-token rotation, agent
  update requests, users and notification-queue operations without changing the
  result of the underlying business operation when audit recording itself fails.
- Added a centralized audit logger with recursive credential redaction and bounded
  metadata so passwords, tokens, authorization data and similar secrets cannot be
  written to the audit trail through structured event metadata.
- Enforce ordinary audit-row immutability in PostgreSQL and preserve deleted-user
  identity as an actor username/role snapshot instead of mutating historical rows
  through a user foreign key.
- Added an audit-specific retention policy independent from metrics/process
  retention: `0` keeps history forever, finite retention is configurable from the
  Audit screen, and a dedicated supervised worker performs controlled pruning.
- Added Russian/English audit terminology plus contract, integration, retention
  and secret-sanitization coverage for the new operational workflow.

## 0.4.19

- Added route-aware top navigation and Settings subsection highlighting so the
  current operational area remains visible on both desktop and collapsed mobile
  navigation.
- Reworked the server list around one primary search plus prominent Group,
  Status, and Agent filters, while moving address, description, and last-sample
  fields into optional advanced filters; inline agent updates and the outdated
  agent workflow remain available.
- Turned Groups into operational mini-dashboards with per-status server counts,
  active-problem totals, and a compact server health view; active problems reuse
  the canonical incident read model so availability-only offline incidents are
  counted even when no notification alert row exists.
- Added shared page, panel, badge, empty-state, and responsive presentation rules
  across the main operational UI, including a dedicated phone/tablet pass for
  Dashboard, Incidents, System, server lists, and event tables.
- Added Russian/English UI strings plus contract and integration coverage for the
  navigation, filtering, group summaries, responsive event presentation, and
  preserved inline agent-update behavior.

## 0.4.18.1

- Fixed SysV native-agent self-update so the installed service is stopped before
  its executable is renamed, preventing old processes from surviving alongside
  the newly started agent after an update.
- Preserve the old installation when service stop fails, restart it if executable
  replacement cannot begin, and cover the ordering/failure paths with regression
  tests.

## 0.4.18

- Rebuilt the server detail page around operational **Overview / Metrics /
  Services / Events / Agent** tabs so observation is separated from monitoring
  configuration.
- Added an operational host passport with the available OS, derived native-agent
  architecture, configured address/hostname, group, uptime, agent version/update
  state and active-problem count.
- Server details now show MirvMon's last authenticated agent contact separately
  from the agent-provided sample timestamp and warn explicitly about stale queued
  samples or significant host clock skew.
- Consolidated displayed metrics, offline timeout, per-server notification
  recipients, metric thresholds and monitored-service selection into the server
  settings screen.
- Maintenance mode is now an explicit action; the prominent maintenance banner
  appears only while a maintenance window is actually active.
- Split service observation from service selection: the Services tab shows
  reported runtime state while the settings page controls which services are
  monitored.
- Added a server-scoped Events view backed by the incidents read model, including
  availability-only offline incidents, recent history and preserved manual
  resolution behavior.
- Extracted the server metric presentation read model and added contract,
  integration and timing-diagnostic coverage for the new page structure.

## 0.4.17.1

- Refined the Incidents screen after production UI review: compact event-history
  tabs and filters, combined server/group and start/recovery presentation, and
  human-readable metric/problem labels instead of raw internal metric names.
- Prevent four-component `vX.Y.Z.N` self-update targets from being offered to
  native agents older than `v0.4.15.3`; normal three-component bridge updates
  remain valid for those older updaters, with regression coverage and release
  documentation for the compatibility boundary.

## 0.4.17

- Rebuilt the former Alerts screen as **Incidents / Events** with separate active
  and history views, operational filtering by server, group, type, severity and
  date range, and direct links to the affected server and group.
- Incident rows now show start time, recovery/completion time and duration;
  completed metric/service alerts share one history with online/offline periods
  derived from the availability transition log without duplicating offline
  alert rows.
- Current offline availability remains visible as an active operational incident
  even when offline notifications are disabled; notification preferences still
  control delivery rather than whether MirvMon records the state.
- Manual incident resolution now persists the resolving user ID and username
  snapshot with the alert so the operator remains visible in history after
  notification-outbox cleanup.
- Added a compact **Needs attention** block to the main dashboard and made the
  Online, Warning, Critical and No data summary cards URL-backed status filters
  for the dashboard server list.
- Added Russian/English incident terminology, migration 017 schema coverage,
  integration tests for active/history/offline de-duplication, and UI contract
  tests for the new operational workflow.

## 0.4.16

- Added the administrator-only **System / MirvMon** diagnostics page with
  separate application and monitoring-host health instead of folding both into
  one status.
- Added PostgreSQL/TimescaleDB diagnostics with database availability, versions,
  database size and a lightweight connection check.
- Moved worker heartbeat visibility out of the notification queue and into system
  diagnostics, where missing and stale notification/offline workers are reported
  explicitly.
- Added notification pipeline diagnostics with per-status queue counts, stale
  processing leases, overdue ready jobs and the age of the oldest ready job.
- Added a configurable **MirvMon host** selected from ordinary monitored servers;
  CPU, RAM, uptime, load average and disk usage reuse the normal agent metrics
  without Docker socket access or extra container privileges.
- Added a compact MirvMon health indicator to the main dashboard and completed
  the remaining dashboard localization wiring for the production translator and
  the ungrouped-server label.
- Linux native agents now report load averages when `/proc/loadavg` is available;
  failure to read that optional source does not fail the complete measurement.
- Locked in the legacy recovery path from native agent `v0.4.12`: a stale pending
  four-component target is superseded after deploying `v0.4.16`, after which a
  fresh three-component `v0.4.16` update command can be issued to the old updater.

## 0.4.15.3

- Extended release-version parsing through the PHP artifact catalog, server-side
  version comparison and the native self-updater so four-component hotfix
  versions such as `v0.4.15.3` are accepted consistently at runtime.
- Restored agent configuration/server pages that had failed when a four-part
  release version was embedded into the native-agent artifact manifest.
- Improved production exception logging and made `APP_DEBUG` configurable from
  the deployment environment without editing the Compose file.

## 0.4.15.2

- Fixed the GHCR release workflow so four-component hotfix tags such as
  `v0.4.15.2` run the full release pipeline, publish amd64/arm64 images, update
  `latest`, and refresh the matching `0`, `0.4`, and `0.4.15` aliases.

## 0.4.15.1

- Restored the PHPStan iterable annotations that were lost when PHPDoc blocks
  were compacted during the localization refactor.
- Registered Twig translation functions before rendering instead of mutating
  Twig extensions from request middleware, and kept direct controller/test
  construction compatible with the default Russian translator.
- Updated localization contract tests and notification validation wiring so the
  full PHP, frontend, agent, amd64, and arm64 CI matrix is green again.

## 0.4.15

- Added a first-class localization layer for Twig, PHP and dynamic browser UI.
- MirvMon now ships Russian and English catalogs; Russian remains the default.
- Added a global interface-language selector under Settings, persisted in
  `app_settings`, with a safe fallback to Russian for missing locale settings.
- Localized the main navigation, authentication/setup, dashboard, servers,
  groups, alerts, agent-management, notification, queue and user-management
  screens together with interactive agent-update/dashboard text.
- Human-facing validation, administration feedback and HTML error pages use the
  selected language while API/protocol enum and error codes remain stable and
  language-neutral.
- Added localization contract tests that require exact key parity between all
  bundled Russian and English catalog fragments.

## 0.4.14

- Server list agent updates can now be started directly from the Agent column
  without opening each server detail page.
- Agent update state is refreshed in place while commands are pending, accepted,
  downloading, installing, restarting, or failed; the installed version updates
  without a page reload when the agent reports back.
- Added an Agent filter for all, current, and outdated installations. When the
  outdated filter is active, a server disappears from the list as soon as its
  agent reaches the current version.
- Update-state polling is batched across all agents currently being updated, so
  quickly triggering several updates does not require one polling request per
  server.
- Server platform/status icons now use a white glyph on a solid status-colored
  circle, making online, warning, critical, and no-data states easier to tell
  apart everywhere the shared status icon is used.
- The server overview only renders the temperature panel when at least one
  temperature metric is selected; selected temperature metrics with no samples
  still show an explicit no-data message.
- Reconstructed the historical changelog from the repository tag boundaries and
  Git history, and added the release-oriented roadmap.

## 0.4.13

- Added an optional "Remember me for 30 days" login mode. Remembered sessions
  bypass the normal 30-minute idle and 12-hour absolute timeouts until their
  fixed 30-day expiry, while logout still invalidates the session immediately.
- Production PHP sessions are stored under the persistent `app_data` volume, so
  remembered logins survive MirvMon container and image restarts.
- Multi-architecture GHCR publication builds amd64 and arm64 images on native
  GitHub-hosted runners, reuses per-architecture caches, and combines the
  resulting digests into the same user-facing multi-arch tags without QEMU.

## 0.4.12

- Server metric display settings expose only dashboard-capable metrics from
  recent agent samples, hiding stale legacy names and internal helper values.
- Added paired disk I/O charts, grouped network choices, OS uptime history, and
  an independent stepped online/offline availability history with downtime and
  outage statistics.
- Linux agents report the canonical `temp_system` temperature metric and ignore
  pseudo-filesystems such as tmpfs, procfs, sysfs, and cgroups when discovering
  filesystem-usage charts.
- Availability history is recorded independently from offline notification
  preferences, while `offline_timeout_seconds = 0` consistently disables
  offline transitions.

## 0.4.11

- Server liveness and offline/recovery notifications use the MirvMon-side
  timestamp of the last authenticated agent contact instead of the agent's
  `sample_time`, so clock skew on a monitored host cannot cause false offline
  transitions.
- Metric timestamps remain agent-provided and continue to control metric history
  and current-value ordering independently from connectivity state.

## 0.4.10

- Embedded fallback CA roots for agent HTTPS and legacy bootstrap paths so old
  monitored hosts with stale system CA stores can still verify modern TLS
  certificates.
- System/private trust roots remain usable; certificate verification is not
  disabled by the fallback bundle.

## 0.4.9

- Restored the SysV/LSB Linux installer path for supported hosts where systemd is
  not PID 1.
- Kept native-agent self-update working on SysV systems through a root-owned
  privileged updater instead of requiring a systemd service.

## 0.4.8

- Made stale self-update recovery explicit instead of silently replacing an
  obsolete command that a legacy agent may already have accepted locally.
- Obsolete pending update commands are terminalized and administrators can retry
  after clearing stale local update state; the recovery procedure is documented.

## 0.4.7

- Fixed administrator/elevation detection in the Windows installer on legacy
  CLR/Windows combinations by using process-token APIs available on those hosts.

## 0.4.6

- Added the native Windows installation transaction used by the personalized
  installer: one-time activation, native installer command execution, rollback
  boundaries, and protected embedded payload handling.
- Update reconciliation now completes a command when the reporting agent is on
  the requested version or a newer compatible version with the expected
  artifact, preventing superseded targets from remaining stuck.

## 0.4.5

- Replaced separate Windows installation flows with one personalized x64 EXE
  installer built with NSIS for supported modern and legacy Windows targets.
- Hardened the transactional handoff between legacy scheduled-task agents and
  native services, including rollback, cleanup, and CLR 2 compatible paths.

## 0.4.4

- Added a server-generated offline ZIP installation package for legacy Windows
  machines so the complete bootstrap payload can be transferred as one package.
- The final legacy migration now stops/freezes the old scheduled task and
  re-imports its quiescent queue immediately before the native handoff, avoiding
  samples being appended between migration and cutover.

## 0.4.3

- Added end-to-end native agent self-update: agent identity/capabilities,
  persistent update commands, authenticated artifact delivery, progress states,
  server UI controls, privileged apply helpers, restart verification, and
  rollback on failure.
- Hardened the update handoff so privileged apply is explicitly authorized and
  temporary request/marker files are cleaned up on failed handoff publication.
- Unified server operating-system/status icon presentation and updated the
  FrankenPHP runtime dependency.

## 0.4.2

- Hardened migration from legacy agents into the native runtime: preserve the
  server-provided permanent queue path, accept legacy `monitor_services: null`,
  normalize it on write, and retain unknown compatible configuration values.
- Linux installation removes only known obsolete Python runtime files after a
  successful switch instead of deleting valid native state.

## 0.4.1

- Added a searchable and sortable server list and moved agent management onto the
  server detail page, with consistent icon-only action controls.
- Moved notification-outbox administration to a dedicated page with filtering,
  per-job retry/delete actions, and bulk queue operations.
- Fixed individual outbox retry/delete SQL so the selected notification job is
  actually acted on.

## 0.4.0

- Replaced the Python/PowerShell primary agent implementation with native Go x64
  agents: Go 1.26.5 for modern Linux/Windows and Go 1.20.14 for Windows 7 SP1 and
  Windows Server 2008 R2.
- Added the native protocol/configuration core, durable bounded delivery queue,
  Linux and Windows host collectors, native service runtime, operating-system
  reporting, and validated artifact manifests.
- Installers migrate legacy Python/PowerShell configuration and queued samples
  before switching to native services, with failure-safe state handling.
- CI now tests and cross-compiles the Go agent variants instead of the former
  Python matrix.

## 0.3.7

- Explicit credential rotation/reinstallation now stops the old agent and clears
  queued samples signed with the revoked credential, preventing an undeliverable
  stale queue from surviving the switch on Linux and Windows.

## 0.3.6

- Legacy agent credentials now require explicit administrator rotation before
  issuing replacement installers; installer downloads no longer rotate an active
  legacy credential implicitly.
- Release builds embed `APP_VERSION` and expose it in the UI footer.
- Tag-triggered multi-arch publication was folded into the main CI workflow so
  the same release pipeline runs checks and publishes the image.

## 0.3.5

- Multi-architecture GHCR publication runs only after all release-tag CI jobs,
  including TimescaleDB tests, complete successfully.

## 0.3.4

- Corrected integration-test expectations for the agent token generation
  migration and PostgreSQL `COUNT(*)` result type.

## 0.3.3

- Installer credentials reuse the active agent token. Only an explicitly
  confirmed administrator action revokes it and creates a replacement.

## 0.3.2

- Linux installer rotation atomically replaces an existing agent configuration
  with the newly issued credential while preserving its persistent queue.

## 0.3.1

- Extended the x86-64 Linux Python agent to CPython 3.6–3.14 without a
  `requests` dependency.
- Added installer support for Debian 10+, Ubuntu 18+, CentOS/RHEL/Oracle Linux
  7+, AlmaLinux/Rocky Linux 8+, and MX Linux SysVinit installations.
- Preserved modern systemd operation, including systemd 219 compatibility, and
  preserved Windows agent installers and the Windows 7 legacy collector.

## 0.3.0

- Threshold notifications can include a generated PNG chart of the affected
  metric for the preceding hour, with the threshold drawn on the chart.
- Telegram sends the graph as a photo and email embeds it inline; rendering
  failures or non-metric events safely fall back to text-only notifications.
- Added GD/font runtime support so Cyrillic server names render correctly in
  notification charts.

## 0.2.5

- Agents report their version with each sample and MirvMon stores/displays the
  most recently reported version in the server list.
- The field remains backward-compatible: old agents can omit it without clearing
  a previously known version; the legacy Windows collector identifies itself
  separately.

## 0.2.4

- Added optional per-event notification cooldown to suppress repeated copies of
  the same alert while a metric remains over threshold.
- Recovery notifications use a distinct event type and are never swallowed by
  the cooldown; a zero cooldown preserves the previous behavior.

## 0.2.3

- Added per-server maintenance windows from 30 minutes to 24 hours with an
  optional reason.
- Alerts continue to be evaluated and recorded during maintenance, but delivery
  is suppressed until the window expires or is ended manually.

## 0.2.2

- Added per-server Telegram chat and email recipient overrides while retaining
  installation-wide defaults when no override is configured.
- Global email configuration now supports multiple recipients.
- Each destination is persisted as its own outbox job so one failing recipient
  cannot block the others and queued delivery does not change when settings are
  edited later.

## 0.2.1

- Added worker heartbeats and UI visibility for workers that have stopped
  polling, making a stalled notification pipeline distinguishable from an idle
  one.
- Added configurable retention/purging of delivered and dead outbox jobs while
  never purging notifications still waiting for delivery.

## 0.2.0

- Added a self-contained legacy agent for x64 Windows 7 SP1 and Windows Server
  2008 R2, where the contemporary Python runtime cannot be used.
- The collector uses PowerShell 2.0-compatible WMI, hand-built envelope-v2 JSON,
  `HttpWebRequest`, numeric TLS 1.2 selection, `schtasks`, and a bounded local
  retry queue.
- Service names rejected by the ingestion contract are skipped instead of
  causing the complete metrics envelope to fail.

## 0.1.6

- Added `recovery_duration_seconds`: an active threshold alert is resolved only
  after the metric remains below the configured threshold for the full recovery
  window, reducing alert/recovery flapping.
- Recovery duration can be configured per metric/server and as a global default.

## 0.1.5

- Manual alert resolution now queues an `alert_resolved` notification identifying
  the operator who resolved it.
- Server-specific notifications can include a direct link back to the MirvMon
  server page when `PUBLIC_BASE_URL` is configured.

## 0.1.4

- Network throughput is formatted consistently in readable B/s, KB/s, MB/s,
  GB/s, or TB/s units across charts, tooltips, dashboard tiles, and interface
  summaries.
- Environment templates clarify that SMTP and Telegram settings live encrypted
  in the database rather than in environment variables.

## 0.1.3

- Added an image-level `/readyz` Docker healthcheck, replacing the inherited
  FrankenPHP/Caddy admin-port probe that incorrectly marked containers unhealthy.
- Added `host.docker.internal` via `host-gateway` so a container can reach a
  Telegram proxy running on the Docker host, and updated the UI hint accordingly.

## 0.1.2

- Fixed notification retry accounting so jobs exhaust the configured retry
  budget correctly instead of entering dead-letter state after a string
  comparison error.
- Preserved sanitized transport failure reasons, surfaced Telegram/cURL details,
  and treat delivery through a disabled channel as an explicit dead job rather
  than a successful send.
- Added recent outbox status/error visibility and retry controls to notification
  administration.

## 0.1.1

- Fixed saving notification settings when Telegram/email switches are disabled by
  explicitly binding PostgreSQL boolean values instead of passing empty strings.

## 0.1.0

- First tagged public release of MirvMon after the platform redesign around PHP,
  Slim/Twig, PostgreSQL 17 + TimescaleDB, and a hardened two-container
  FrankenPHP production runtime.
- Added push metric ingestion, server/group management, metric history and
  dashboard/server-detail visualizations with a compact current-value read model.
- Added encrypted asynchronous Telegram/SMTP notification settings and outbox
  workers, then hardened the production runtime and automation around them.
- Redesigned the dashboard, self-hosted frontend assets, and published the project
  under the MIT license with installation documentation and a screenshot gallery.
