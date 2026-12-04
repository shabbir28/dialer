# M18 — Billing and rates

**Goal:** Reconcile historical usage and costs.
**Module dependencies:** 09,11,17
**Status:** LOCALLY_VERIFIED

## Architecture context

Use Laravel services to reconcile authorized usage records to immutable PostgreSQL rate versions. Track currencies, effective dates and rounding rules so a historical report can be reproduced from its inputs.

## Local implementation and verification

Version carrier rates by organization, currency and effective time. Match scoped synthetic call records to a preserved reconciliation snapshot and aggregate by currency.

[PostgreSQL verification](../backend/tests/Integration/FinanceIntegrationTest.php) · [Chrome workflow](../frontend/tests/domain-browser.mjs) · [OpenAPI module](../backend/resources/openapi/modules/billing-integrations.json) · [Security verification](../docs/SECURITY_VERIFICATION.md)

The evidence covers isolated development and synthetic records. Formal review and linked PR evidence remain open.

## Tickets

### M18-T01 — Rate versioning
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 09,11,17

**Context:** Reconcile historical usage and costs.
**Implementation scope:** Store immutable historical rate versions and currencies.
**Acceptance criteria:** Historical results unaffected by new rates.

**Evidence.** The PostgreSQL integration test rejected duplicate effective versions, added a later rate, and confirmed the saved historical charge remained unchanged. Chrome created a rate version for a synthetic carrier.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M18-T02 — Cost reconciliation
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M18-T01

**Context:** Reconcile historical usage and costs.
**Implementation scope:** Compare authorized carrier records against call history.
**Acceptance criteria:** Discrepancies flagged and auditable.

**Evidence.** The suite exercised a one-minor-unit discrepancy, a missing rate, idempotent replay and conflicting reuse of a carrier reference. The service writes the result and audit action transactionally. Chrome reconciled a synthetic call.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M18-T03 — Finance reports
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M18-T02

**Context:** Reconcile historical usage and costs.
**Implementation scope:** Expose scoped usage and reconciliation summaries.
**Acceptance criteria:** Rounding and permission tests pass.

**Evidence.** The scoped summary grouped the fixture by currency. Boundary tests verified half-up rounding for USD and JPY. An auditor could read and could not change a rate. An operator and an unrelated organization were denied.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
