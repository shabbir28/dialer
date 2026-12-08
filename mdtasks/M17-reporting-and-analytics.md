# M17 — Reporting and analytics

**Goal:** Provide consistent historical operational reporting.
**Module dependencies:** 09,14,15,16
**Status:** REVIEW

## Architecture context

Use Laravel queries over scoped PostgreSQL projections with documented denominators and timezones. Laravel Queues handle background exports. Check access at job execution and download, and expire the export according to policy.

The 32-title report directory includes five realtime destinations, four PostgreSQL agent-time views, nine scoped historical PostgreSQL report views and 14 fixture-based views. Historical reports have date and source-specific filters, pagination and authorized page CSV. Inbound SLA measures the observed interval from call start to first eligible answer. Fixture views load a labeled sample when opened and allow selecting a different sample and exporting its rows. Native source verification remains open. [Per-report comparison](../docs/MORPHEUS_HISTORICAL_REPORTS.md)

The report directory uses individual cards with source labels. Historical and sample reports pair their title and actions with compact metric cards and a shared filter layout. [Visual verification](../docs/PROJECT_STATUS.md#reports-layout--4-december-2026)

## Tickets

### M17-T01 — Metric dictionary
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 09,14,15,16

**Context:** Provide consistent historical operational reporting.
**Implementation scope:** Define denominators, timezones and source ownership.
**Acceptance criteria:** Fixture results reproducible.

**Local evidence.** The metric dictionary records source, interval and accounting rules. Fixed synthetic records reproduce the expected daily metrics. [PostgreSQL tests](../backend/tests/Integration/ReportTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M17-T02 — Report queries
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M17-T01

**Context:** Provide consistent historical operational reporting.
**Implementation scope:** Implement scoped historical reports and pagination.
**Acceptance criteria:** Totals reconcile against fixtures.

**Local evidence.** Local-day PostgreSQL queries reconcile counts and averages across fixture dates, including timezone boundaries. The nine workspace reports were exercised with isolated records, filter validation and scoped permission checks. Chrome also verified that the report period dialog rejects an invalid timezone and accepts a corrected one. [PostgreSQL tests](../backend/tests/Integration/ReportTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M17-T03 — Export jobs
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M17-T02

**Context:** Provide consistent historical operational reporting.
**Implementation scope:** Build permission-checked background exports with Laravel Queues and enforce expiry.
**Acceptance criteria:** PII handling and access logs verified.

**Local evidence.** Authorized aggregate CSV generation, expiry and access audits were exercised on the synchronous queue. Real Redis worker processing and restart verification remain open. [PostgreSQL tests](../backend/tests/Integration/ReportTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
