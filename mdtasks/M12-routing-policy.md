# M12 — Routing policy

**Goal:** Design auditable policy validation for approved service destinations.
**Module dependencies:** 06,10,11
**Status:** REVIEW

## Architecture context

Store versioned policy drafts and approved destination references in PostgreSQL. Evaluate policies through a PHP service with synthetic fixtures and audit the inputs used in a decision. The provider retains ownership of live routing.

## Local implementation plan

Version local destination policy drafts against approved queue or carrier endpoint records. Revalidate destination availability at simulation time and retain an immutable decision trace. Only synthetic evaluations are supported.

The separate capacity preview matches structured custom dialplan entries, rotates eligible SIP trunks and accounts for two-party or three-way resource demand. It returns an ephemeral explanation for the selected scenario. Existing policy simulation and compliance decisions remain under their respective workflows. [Routing preview](../docs/architecture/TELEPHONY_ROUTING.md) · [API contract](../backend/resources/openapi/modules/telephony-preview.json)

Transfer destination profiles store up to eight synthetic X- headers with the selected trunk, transport and codec. The HTTP and browser tests cover the saved transfer profile. [Screen comparison](../docs/MORPHEUS_MODULES.md)

Campaign-aware previews read the trunk role from the active published revision. The planner checks the dialplan and capacity, applies trunk eligibility and describes preferred-route selection or fallback. [Comparison and verification](../docs/MORPHEUS_ROUTING_COMPARISON.md)

## Tickets

### M12-T01 — Policy model
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 06,10,11

**Context:** Design auditable policy validation for approved service destinations.
**Implementation scope:** Store versioned policy drafts and approved destination references.
**Acceptance criteria:** Unauthorized destinations rejected.

**Local evidence.** Versioned local drafts rejected unapproved queue destinations, missing carrier inventory and stale expected versions. The routing screen reads these authorized records. [PostgreSQL tests](../backend/tests/Integration/RoutingAndDialingTest.php) · [API contract](../backend/resources/openapi/modules/routing.json)

Transfer destinations separate routing, trunk and SIP header settings. PostgreSQL checks verify valid X- headers are saved and invalid headers are rejected. [Configuration tests](../backend/tests/Integration/ConfigurationCatalogTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M12-T02 — Simulation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M12-T01

**Context:** Design auditable policy validation for approved service destinations.
**Implementation scope:** Validate policy behavior using synthetic inputs only.
**Acceptance criteria:** Deterministic decisions and audit traces.

**Local evidence.** The same busy fixture selected the same fallback on repeat evaluation. Outbound eligibility was denied under the current compliance policy. The local simulation history preserves the decisions. [PostgreSQL tests](../backend/tests/Integration/RoutingAndDialingTest.php) · [API contract](../backend/resources/openapi/modules/routing.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M12-T03 — Review gate
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M12-T02

**Context:** Design auditable policy validation for approved service destinations.
**Implementation scope:** Document provider ownership and operational approval before any live change.
**Acceptance criteria:** No automatic production publishing.

**Local evidence.** Provider ownership and separate operational approval are documented. The routing contract exposes local drafts and simulation operations. Specialist sign-off remains outstanding. [Ownership and release gates](../docs/architecture/TELEPHONY_BOUNDARIES.md) · [API contract](../backend/resources/openapi/modules/routing.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

Dial Patterns and Time Conditions now support digit and schedule previews, including date overrides, time zones and overnight windows. Draft destination references require native review before use. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
