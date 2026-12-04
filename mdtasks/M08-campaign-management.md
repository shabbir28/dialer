# M08 — Campaign management

**Goal:** Manage campaign metadata and versioned policy drafts.
**Module dependencies:** 05,06,07
**Status:** LOCALLY_VERIFIED

## Architecture context

Store campaign drafts, approvals and history through Eloquent. A Laravel service compares desired settings with observed provider metadata and reports capability gaps through the versioned API for React.

Campaign drafts persist 121 typed settings. The editor shows sections for the selected dial mode, including Preview, Blended, Press-1 and Pacing. Campaign names open the overview, assigned lists, scoped synthetic hopper and revision history. Saving the name and draft together checks the editor revision inside the transaction. The Laravel validator checks local trunk, script, team and list references against the active organization. Owners review a saved revision before local publication. [Reference workflows](../docs/MORPHEUS_MODULES.md)

## Local implementation and verification

Persist organization-owned registry entries, lock and version local drafts, then compare them with observations through the M04 read adapter.

[PostgreSQL review scenarios](../backend/tests/Integration/ConfigurationRegistryTest.php) · [Chrome workflow](../frontend/tests/domain-browser.mjs) · [OpenAPI module](../backend/resources/openapi/modules/configuration-review.json) · [Security verification](../docs/SECURITY_VERIFICATION.md)

The evidence covers isolated development and synthetic records. Formal review and linked PR evidence remain open.

## Tickets

### M08-T01 — Campaign registry
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 05,06,07

**Context:** Manage campaign metadata and versioned policy drafts.
**Implementation scope:** Create scoped campaign metadata and read endpoints.
**Acceptance criteria:** Ownership and uniqueness tested.

**Evidence.** The registry suite created scoped campaigns, rejected a duplicate code, rejected cross-organization reads and denied archival to a viewer. Chrome created a campaign through the real API.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M08-T02 — Versioned settings
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M08-T01

**Context:** Manage campaign metadata and versioned policy drafts.
**Implementation scope:** Support draft, validation, approval and history of campaign configuration.
**Acceptance criteria:** Invalid or unapproved changes cannot publish.

**Evidence.** Invalid drafts, publication before approval, self-approval and stale-base approval were rejected. Another owner approved and published a local version. Chrome submitted a draft and verified the author could not approve it.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M08-T03 — Provider comparison
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M08-T02

**Context:** Manage campaign metadata and versioned policy drafts.
**Implementation scope:** Display native versus desired metadata and capability gaps.
**Acceptance criteria:** Differences visible; no automatic activation.

**Evidence.** The comparison returned the desired local version, the observed synthetic state and an explicit native capability gap. The regression suite verified a discrepancy after local publication. Chrome displayed the synthetic observation.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

Campaign Settings shows active lead filters and soundboards assigned to the campaign through the organization-scoped Settings catalog. These assignments remain local. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
