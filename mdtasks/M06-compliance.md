# M06 — Compliance

**Goal:** Enforce contact eligibility and privacy before any production integration.
**Module dependencies:** 03,04
**Status:** IN_PROGRESS

## Architecture context

Store consent evidence references and scoped suppression records in application PostgreSQL tables. A Laravel service evaluates eligibility and returns a decision with an auditable reason. Jurisdiction and retention rules need review before production use.

Do Not Call has a register, source breakdown and removal log. Both registers accept single and reviewed bulk synthetic intake. Removing explicit entries checks the organization, subject and reviewed timestamp. Removals retain evidence and leave eligibility fail-closed. Re-adding a subject restores the block without overwriting an existing active entry. [Administration review](../docs/MORPHEUS_MODULES.md)

## Tickets

### M06-T01 — Consent records
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 03,04

**Context:** Enforce contact eligibility and privacy before any production integration.
**Implementation scope:** Model consent provenance, scope, revocation and evidence references.
**Acceptance criteria:** Revocation and missing evidence tests pass.

**Local evidence.** Consent stores provenance and scope. The PostgreSQL tests cover missing evidence, revocation and audit attribution. [PostgreSQL tests](../backend/tests/Integration/ComplianceTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M06-T02 — Suppression registry
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M06-T01

**Context:** Enforce contact eligibility and privacy before any production integration.
**Implementation scope:** Create scoped DNC entries, import validation and audit.
**Acceptance criteria:** Suppression takes precedence; duplicates handled.

**Local evidence.** Suppression import rejects invalid subjects, deduplicates repeated input and takes precedence over consent. [PostgreSQL tests](../backend/tests/Integration/ComplianceTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M06-T03 — Eligibility policy
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M06-T02

**Context:** Enforce contact eligibility and privacy before any production integration.
**Implementation scope:** Design fail-closed eligibility decision contract and jurisdiction policy review.
**Acceptance criteria:** Missing consent or unavailable policy denies eligibility; legal review gate documented.

**Local evidence.** Missing, expired, revoked and suppressed evidence each deny eligibility. Even valid evidence denies contact while jurisdiction policy is unavailable. [PostgreSQL tests](../backend/tests/Integration/ComplianceTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M06-T04 — Privacy lifecycle
**Status:** IN_PROGRESS  
**Owner:** Unassigned  
**Depends on:** M06-T03

**Context:** Enforce contact eligibility and privacy before any production integration.
**Implementation scope:** Define retention, deletion and access policy for contact records.
**Acceptance criteria:** Retention tests and restricted access tests pass.

**Local evidence.** Authorized retention review lists due evidence. The [privacy lifecycle](../docs/architecture/CONTACT_PRIVACY.md) defines review, holds, access and proposed erasure decisions. The privacy owner must approve retention durations and deletion rules before erasure can be exercised. [PostgreSQL tests](../backend/tests/Integration/ComplianceTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
