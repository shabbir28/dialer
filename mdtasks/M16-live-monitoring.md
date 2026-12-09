# M16 — Live monitoring

**Goal:** Expose reliable observed operational state.
**Module dependencies:** 04,05,09
**Status:** REVIEW

## Architecture context

Normalize M04 observations in Laravel and expose read-only updates on authorized private Reverb channels. React subscribes with Laravel Echo and reloads scoped snapshots after a reconnect. Include sequence or freshness metadata for stale and reordered events.

The Realtime Report opens directly from the report directory and shows scoped calls, agent activity, mapped campaign counters and concurrency samples. Sources, polling and stream state are visible. Auto mode can display labeled local mock samples in an empty workspace. [Report walkthrough](../docs/REPORT_WORKFLOWS.md) and [Report API](../backend/resources/openapi/modules/monitoring.json).

## Tickets

### M16-T01 — Event normalization
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 04,05,09

**Context:** Expose reliable observed operational state.
**Implementation scope:** Define versioned normalized event envelope and deduplication.
**Acceptance criteria:** Duplicate and reordered fixtures handled.

**Local evidence.** Committed M05 and M09 records are merged into a versioned, organization-scoped chronological snapshot. Isolated PostgreSQL tests replay duplicate and late events, verify stable unique IDs and check ordering. [Monitoring integration tests](../backend/tests/Integration/MonitoringTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M16-T02 — WebSocket authorization
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M16-T01

**Context:** Expose reliable observed operational state.
**Implementation scope:** Publish scoped read-only updates through Laravel Reverb with reconnect snapshots for Laravel Echo clients.
**Acceptance criteria:** Unauthorized subscriptions rejected.

**Local evidence.** Native Echo and Reverb verified a private subscription, an actual version-only WebSocket frame, the updated snapshot, socket loss and reconnect. Authorization tests reject foreign memberships and wrong session channels. The recipient regression excludes absolute-expired, idle, revoked, corrupt and deactivated sessions. [Browser scenario](../frontend/tests/identity-browser.mjs) � [Authorization tests](../backend/tests/Integration/MonitoringTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M16-T03 — Freshness and alerts
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M16-T02

**Context:** Expose reliable observed operational state.
**Implementation scope:** Expose stale state and infrastructure health.
**Acceptance criteria:** Disconnected provider never shown as healthy.

**Local evidence.** Snapshot tests verify stale observations, provider disconnection and missing infrastructure. The console shows private-stream status independently from provider freshness. [Monitoring view](../frontend/src/modules/monitoring/Monitor.tsx) � [Contract](../backend/resources/openapi/modules/monitoring.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

Formal review and the linked PR remain open. Native verification uses synthetic records and loopback services. [Frontend verification](../docs/FRONTEND_ARCHITECTURE.md)

**Local verification, 9 December 2026.** The Dialvora dashboard uses private Reverb events to refresh authorized workspace snapshots. Local Chrome verified updates after commit, reconnect recovery, masked live and ended calls, and exclusion of stale agents from the online count. [Verification results](../docs/PROJECT_STATUS.md)
