# M13 — Dialing domain

**Goal:** Define provider ownership and safe simulation boundaries.
**Module dependencies:** 04,06,08,09
**Status:** REVIEW

## Architecture context

Model the dialing lifecycle in PHP using synthetic inputs and the M04 provider contract. VICIdial retains its scheduler and Asterisk retains live call control. Capture installed capabilities and required reviews before considering any integration beyond simulation.

## Local implementation plan

Inventory provider-owned scheduler modes and approval boundaries. Exercise an abstract, synthetic lifecycle and read the scoped M06 eligibility result for each campaign scenario. Record the local trace for review.

## Tickets

### M13-T01 — Capability inventory
**Status:** IN_PROGRESS  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 04,06,08,09

**Context:** Define provider ownership and safe simulation boundaries.
**Implementation scope:** Document existing native modes and ownership without duplicating scheduler internals.
**Acceptance criteria:** Unsupported capabilities explicitly marked.

**Local evidence.** The capability inventory labels synthetic and unsupported modes and records native scheduler ownership. Verification of installed native modes, supported interfaces and licensing awaits an authorized inventory. [PostgreSQL tests](../backend/tests/Integration/RoutingAndDialingTest.php) · [API contract](../backend/resources/openapi/modules/dialing.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M13-T02 — Simulation contract
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M13-T01

**Context:** Define provider ownership and safe simulation boundaries.
**Implementation scope:** Model abstract lifecycle and synthetic test scenarios.
**Acceptance criteria:** Tests cannot initiate real calls.

**Local evidence.** The organization-scoped dry-run contract exercised synthetic lifecycle scenarios, repeatability and fail-closed consent checks. It has no call transport. [PostgreSQL tests](../backend/tests/Integration/RoutingAndDialingTest.php) · [API contract](../backend/resources/openapi/modules/dialing.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M13-T03 — Release gate
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M13-T02

**Context:** Define provider ownership and safe simulation boundaries.
**Implementation scope:** Require compliance, telephony specialist review and isolated lab verification before live integration.
**Acceptance criteria:** Production activation unavailable by default.

**Local evidence.** The activation gate requires compliance, telephony specialist and lab evidence. Only the simulated application contract is available. Release approval remains outstanding. [Ownership and release gates](../docs/architecture/TELEPHONY_BOUNDARIES.md) · [API contract](../backend/resources/openapi/modules/dialing.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
