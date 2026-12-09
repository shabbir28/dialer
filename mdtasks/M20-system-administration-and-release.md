# M20 — System administration and release

**Goal:** Establish operational readiness and reviewed release boundaries.
**Module dependencies:** 01,02,04,06,16,17,19
**Status:** REVIEW

## Architecture context

Monitor the Laravel API, Reverb, workers, PostgreSQL and Redis with private operational telemetry. Use a separate restore target for recovery exercises. Future Ubuntu deployment uses Nginx and PHP-FPM, subject to release approval and verified provider boundaries.

## Tickets

### M20-T01 — Observability
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 01,02,04,06,16,17,19

**Context:** Establish operational readiness and reviewed release boundaries.
**Implementation scope:** Add private metrics, structured logs and health endpoints.
**Acceptance criteria:** Secrets redacted and failure alerts verified.

**Local evidence.** Private system metrics and settings were tested for authorization, redaction, correlated failure alerts, revision handling and audit. Production alert delivery and a persistent Redis worker remain open. [PostgreSQL tests](../backend/tests/Integration/SystemAdminTest.php) · [API contract](../backend/resources/openapi/modules/system.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M20-T02 — Backup and restore
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M20-T01

**Context:** Establish operational readiness and reviewed release boundaries.
**Implementation scope:** Document backup ownership and test restore in isolated environment.
**Acceptance criteria:** Restore evidence and recovery gaps recorded.

**Local evidence.** The native PostgreSQL 18.4 rehearsal restored 47 tables and 19 migration receipts into a fresh destination with one linked synthetic organization/branch and zero copied users. Column, constraint and migration-ledger checks matched. Production recovery targets and off-host media remain open. [Restore procedure and checksum](../docs/OPERATIONS_AND_RELEASE.md) · [Rehearsal script](../infrastructure/rehearse-restore.ps1)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M20-T03 — Security and release review

**IP policy evidence, 8 December 2026.** The Super Admin allowlist applies before application access and supports audited recovery after an address change. PostgreSQL and Chrome tests covered allowed and denied networks, rejected self-lockout and stale edits. Public ingress verification remains open. [Project evidence](../docs/PROJECT_STATUS.md#security-ip-allowlist--8-december-2026)
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M20-T02

**Context:** Establish operational readiness and reviewed release boundaries.
**Implementation scope:** Run threat model, dependency audit, isolation and compliance tests.
**Acceptance criteria:** Open critical issues block release.

**Local evidence.** The local threat review covered cross-tenant isolation, session expiry and revocation, CSRF, credential scope and compliance denial. Composer and both npm lock audits returned zero known advisories at review time. Independent approval and open critical findings gate release. [Security evidence](../docs/SECURITY_VERIFICATION.md) · [Release gates](../docs/OPERATIONS_AND_RELEASE.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M20-T04 — Deployment runbook
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** M20-T03

**Context:** Establish operational readiness and reviewed release boundaries.
**Implementation scope:** Document versioned migrations, rollback, approval and lab verification.
**Acceptance criteria:** No live activation without specialist sign-off.

**Local evidence.** The runbook describes reviewed forward migration, isolated verification, compatible application rollback and recovery into a new destination. Named release owners, target-lab validation and specialist sign-off remain open. [Deployment and rollback runbook](../docs/OPERATIONS_AND_RELEASE.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

Global Settings stores versioned dialing, ring and tone preferences. Retention authority and provider-side enforcement remain open. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
