# M10 — Inbound and IVR

The visual menu editor maps digits to queues, handles fallback and previews the caller's path. Round-trip tests cover preserved graph semantics and complex graphs that require the full editor. Native DTMF and media remain open. [Administrative workflow evidence](../docs/MORPHEUS_MODULES.md)

**Goal:** Represent inbound configuration and consent-aware service flows.
**Module dependencies:** 04,06,09
**Status:** REVIEW

## Architecture context

Own DID, queue and flow metadata in PostgreSQL. A PHP service validates graph drafts against approved destinations in simulation. Use provider observations for history with freshness information. Native flow execution remains with the provider.

## Local implementation plan

Register synthetic DID and queue references and record approval under organization scope. Validate acyclic menu drafts and fallback paths before saving. Read annotated inbound history from the call projection and mark stale observations.

Queue and number settings include staffing, wait behavior, routing, screening and recording preferences. The browser exercises the Press-1 and screening previews using synthetic inputs. [Administration review](../docs/MORPHEUS_MODULES.md)

Number import previews normalized and duplicate entries. Applying the import only creates local drafts. The PostgreSQL checks cover safe retry, invalid rows, tenant isolation and revision-checked destination settings. [Inbound tests](../backend/tests/Integration/InboundFlowTest.php)

The Numbers register supports typed, organization-scoped route targets and reversible activation. The editor can duplicate a number into a new draft with a distinct number. Ordered screening and X- header mappings use local previews. The consent and approval gates remain in place. [Numbers workflow verification](../docs/PROJECT_STATUS.md#inbound-numbers-workflow--4-december-2026)

Conference rooms support optional extensions and seat limits, an open/closed state, and hashed guest and host PIN settings. Closed rooms are excluded from new inbound assignments. Native conference admission and media remain open. [Conference verification](../docs/PROJECT_STATUS.md#conference-room-settings--4-december-2026)

## Tickets

### M10-T01 — Inbound registry
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 04,06,09

**Context:** Represent inbound configuration and consent-aware service flows.
**Implementation scope:** Model approved DIDs, queues and flow metadata.
**Acceptance criteria:** Ownership and validation tests pass.

**Local evidence.** The scoped destination registry enforced ownership and local DID/queue approval before saving a flow. Foreign-organization references failed validation. Chrome exercised creation, duplication, reversible activation, status filtering, paste import and routing a number to an IVR. [PostgreSQL tests](../backend/tests/Integration/InboundFlowTest.php) · [API contract](../backend/resources/openapi/modules/inbound.json) · [Browser evidence](../docs/PROJECT_STATUS.md#inbound-numbers-workflow--4-december-2026)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M10-T02 — Flow validation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M10-T01

**Context:** Represent inbound configuration and consent-aware service flows.
**Implementation scope:** Validate draft menu graphs, fallback paths and approved destinations in simulation.
**Acceptance criteria:** Broken references and loops rejected.

**Local evidence.** Draft graphs rejected missing fallbacks, unresolved targets and cycles. An approved local queue and valid acyclic graph passed. Stale versions returned a conflict. [PostgreSQL tests](../backend/tests/Integration/InboundFlowTest.php) · [API contract](../backend/resources/openapi/modules/inbound.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M10-T03 — Inbound observation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M10-T02

**Context:** Represent inbound configuration and consent-aware service flows.
**Implementation scope:** Read queue and inbound history projections.
**Acceptance criteria:** Stale data visibly marked.

**Local evidence.** The history endpoint filtered the synthetic call ledger to inbound activity, returned its queue code and source and marked an old observation stale. [PostgreSQL tests](../backend/tests/Integration/InboundFlowTest.php) · [API contract](../backend/resources/openapi/modules/inbound.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
