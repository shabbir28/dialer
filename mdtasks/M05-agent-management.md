# M05 — Agent management

Softphone dial modes, campaign visibility and paused or busy handling passed isolated API and browser checks. [Verification](../docs/PROJECT_STATUS.md#softphone-dial-modes-and-incoming-availability)


Local Chrome checked header alignment in the Agent and Softphone-only portals and sidebar navigation for administrative Softphone links. [Verification and commands](../docs/PROJECT_STATUS.md#portal-header-and-softphone-navigation--9-december-2026)

Settings → Softphone supports changing the signed-in manager’s own extension and persisting workspace-specific availability. Chrome and PostgreSQL exercise assignment conflicts, pause and resume. [Local verification](../docs/PROJECT_STATUS.md#softphone-extension-selection-and-availability--8-december-2026)

The member-scoped softphone endpoint resolves an active, permitted extension for local rehearsal. PostgreSQL tests exercise organization isolation and disabling assignment access. Native SIP registration remains open. [Administrative workflow evidence](../docs/MORPHEUS_MODULES.md)

The local rehearsal history preserves the instant supplied with a timestamp offset and returns it in UTC. Tests verify conversion, whole-second precision and rejection of invalid dates and string durations. [Integration tests](../backend/tests/Integration/SoftphoneCallTest.php)

Agent accounts enter a dedicated workspace with their extension, pause and resume, supported phone controls and personal rehearsal history. The current group is checked before simulated phone actions and history writes. Native calling, lead editing and campaign assignment remain separate workflows. [Agent portal verification](../docs/PROJECT_STATUS.md#agent-portal-and-user-groups--8-december-2026)

**Goal:** Represent authorized agent identities and observed session state.
**Module dependencies:** 03,04
**Status:** REVIEW

## Architecture context

Laravel services own scoped agent registrations and mappings in PostgreSQL. Read observed sessions through the M04 contract. Keep provider identifiers distinct from Laravel user IDs and carry observation timestamps into responses.

## Local implementation plan

Persist scoped registrations with one provider mapping per organization. Replay only synthetic event sources and test unknown, offline, invalid transitions and stale or repeated observations. Integrate the agent registry with these APIs.

## Tickets

### M05-T01 — Agent registry
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 03,04

**Context:** Represent authorized agent identities and observed session state.
**Implementation scope:** Implement scoped agent records and provider identifier mapping.
**Acceptance criteria:** Duplicate mappings rejected.

**Local evidence.** The scoped PostgreSQL registry accepted valid mappings, rejected duplicates with a conflict, and denied foreign-organization access. [PostgreSQL tests](../backend/tests/Integration/AgentRegistryTest.php) · [API contract](../backend/resources/openapi/modules/agents.json)

The Remote Agents register saves campaign and safety preferences. The configuration suite verifies that an organization can link an available transfer destination and that foreign or archived destinations are rejected. [Configuration tests](../backend/tests/Integration/ConfigurationCatalogTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M05-T02 — Session observation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M05-T01

**Context:** Represent authorized agent identities and observed session state.
**Implementation scope:** Read native agent session status and expose normalized read APIs.
**Acceptance criteria:** Offline and unknown distinguished; timestamps included.

**Local evidence.** Normalized reads distinguish offline from unknown, retain the observation timestamp, and carry a null timestamp when no observation exists. Native session observations depend on the M04 specialist lab. [PostgreSQL tests](../backend/tests/Integration/AgentRegistryTest.php) · [API contract](../backend/resources/openapi/modules/agents.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M05-T03 — Agent state model
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M05-T02

**Context:** Represent authorized agent identities and observed session state.
**Implementation scope:** Model available, paused, connected and wrap-up states using simulated fixtures.
**Acceptance criteria:** Invalid transitions rejected and stale events ignored.

**Local evidence.** Synthetic state replay tested a valid wrap-up transition, rejected an invalid transition, ignored older updates, and handled duplicate event identity. [PostgreSQL tests](../backend/tests/Integration/AgentRegistryTest.php) · [API contract](../backend/resources/openapi/modules/agents.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

**8 December follow-up.** Isolated PostgreSQL and Chrome verified workspace-wide Super Admin line selection, persistence after refresh, preserved extension ownership and restricted Agent access. Personal call history now loads the selected date window. [Verification results](../docs/PROJECT_STATUS.md#super-admin-lines-and-refresh-performance--8-december-2026)

Pause code preferences and grouped soundboards are saved per organization. The softphone resolves the current member's enabled extension and runs a synthetic keypad exercise. Agent timekeeping and native SIP remain open. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
