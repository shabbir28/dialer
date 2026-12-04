# M07 — Lead and list management

**Goal:** Manage authorized contact records and controlled data ingestion.
**Module dependencies:** 03,06
**Status:** REVIEW

## Architecture context

Laravel Form Requests validate scoped list and lead operations. PostgreSQL stores custom fields, import provenance and quarantined rows. Reconcile through authorized M04 snapshots and preserve the M06 eligibility boundary for every import.

The browser combines private lead search criteria in a POST body. Results exclude archived leads and lists. Vendor profiles accept optional contact information, website, status and notes. [Reference workflows](../docs/MORPHEUS_MODULES.md)

The Lead Lists register opens a detail page with Overview, Leads, Dial history and Reset sections. The full-page editor saves name and settings atomically with a revision check. CSV intake previews validation before applying changes, and export reads only the selected organization’s list. Archived metadata and lead reads require explicit opt-in. Native dial history, reset and loadable/sales totals depend on an approved provider. [Administration review](../docs/MORPHEUS_MODULES.md)

Search Lead shows match and page totals, exports authorized matches, and opens a lead profile with contact details, custom fields and permission-dependent call, consent and audit views. Phone matching ignores punctuation. The global Hopper reads synthetic entries from mapped campaigns in the selected organization. [Screen comparison](../docs/MORPHEUS_MODULES.md)

## Tickets

### M07-T01 — Lead schema
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 03,06

**Context:** Manage authorized contact records and controlled data ingestion.
**Implementation scope:** Implement lists, custom fields, provenance and scoped CRUD.
**Acceptance criteria:** Validation and tenant isolation verified.

**Local evidence.** Scoped lists, validated custom fields, archived state and tenant isolation are exercised against PostgreSQL. [PostgreSQL tests](../backend/tests/Integration/LeadTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

Lead Vendors has a searchable register and grouped contact and cost fields. The catalog suite exercises organization scope and archive behavior. [Configuration tests](../backend/tests/Integration/ConfigurationCatalogTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M07-T02 — Import validation
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M07-T01

**Context:** Manage authorized contact records and controlled data ingestion.
**Implementation scope:** Implement dry-run parsing, deduplication, error reporting and provenance checks.
**Acceptance criteria:** Invalid or unauthorized rows quarantined; no call side effects.

**Local evidence.** CSV preview and apply quarantine invalid rows with reasons, remove duplicates and audit applied counts. The tests use synthetic subject references. [PostgreSQL tests](../backend/tests/Integration/LeadTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M07-T03 — Provider read reconciliation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M07-T02

**Context:** Manage authorized contact records and controlled data ingestion.
**Implementation scope:** Compare local lead metadata against authorized native read snapshots.
**Acceptance criteria:** Discrepancies reported without automatic mutation.

**Local evidence.** Read-only comparison reports differences against a separate deterministic provider fixture. A verified native source remains a specialist gate. [PostgreSQL tests](../backend/tests/Integration/LeadTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

Lead Filters combines scoped rules and counts matches in an active organization lead list. Custom field forms and import validation share the expanded field types. Native hopper application and provider enrichment remain open. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
