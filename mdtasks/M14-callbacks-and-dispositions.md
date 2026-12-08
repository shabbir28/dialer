# M14 — Callbacks and dispositions

The versioned disposition editor stores categories and outcome preferences. Formal review and provider-side outcome effects remain open. [Administrative workflow evidence](../docs/MORPHEUS_MODULES.md)

**Goal:** Track customer-requested follow-ups and outcomes.
**Module dependencies:** 06,07,09
**Status:** REVIEW

## Architecture context

Use Eloquent for requested callbacks, cancellation and outcome history. The Laravel disposition service coordinates opt-outs with M06 suppression in a PostgreSQL transaction. Expose authorized history through the versioned API.

## Tickets

### M14-T01 — Callback records
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 06,07,09

**Context:** Track customer-requested follow-ups and outcomes.
**Implementation scope:** Model requested callback time, consent scope and cancellation.
**Acceptance criteria:** Revoked or suppressed contacts flagged ineligible.

**Local evidence.** Scoped callback requests retain timezone and current eligibility. Revocation and suppression are evaluated before returning eligibility. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M14-T02 — Disposition registry
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M14-T01

**Context:** Track customer-requested follow-ups and outcomes.
**Implementation scope:** Define configurable outcome categories and history.
**Acceptance criteria:** Opt-out updates suppression atomically.

**Local evidence.** The disposition transaction records the outcome and creates the suppression on opt-out. A failed transaction cannot leave either half committed. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M14-T03 — Read APIs
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M14-T02

**Context:** Track customer-requested follow-ups and outcomes.
**Implementation scope:** Expose authorized callback and outcome history.
**Acceptance criteria:** No automatic call initiation.

**Local evidence.** Authorized callback and disposition history reads use organization scope and return synthetic call references. There is no call-control action. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

The disposition register exposes campaign scope, display position and outcome flags. Its editor retains separate overview and meaning sections. Existing suppression rules remain authoritative. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).

## Softphone wrap-up · 8 December 2026

M14-T02 and M14-T03 share the configured disposition register with standalone Softphone wrap-up. Only eligible workspace choices are offered. Saving a choice preserves its original code and display label in private call history. [Verification evidence](../docs/PROJECT_STATUS.md#configured-softphone-dispositions--8-december-2026)

Super Admin can select active dispositions linked to individual campaigns in the current workspace. The picker displays each campaign beside the label and marks global entries “All campaigns”. It submits the selected record ID. The Settings register and call history keep the plain disposition label. [Role and persistence regression](../backend/tests/Integration/SoftphoneCallTest.php)

M14-T02 supports filtering the Settings register by a single campaign, including campaigns with no dispositions, or by workspace-wide dispositions. [Campaign filter verification](../docs/PROJECT_STATUS.md#dispositions-register-campaign-filter--9-december-2026)

M14-T03 exposes saved call dispositions by campaign and save time with a separately authorized full CSV export. The View Disposition card opens the daily report from Settings. [Report verification](../docs/PROJECT_STATUS.md#saved-call-disposition-activity--9-december-2026)

The saved activity report and its CSV now resolve customer names from accessible workspace leads and omit the Call ID, Source and Number columns. [Local verification](../docs/PROJECT_STATUS.md#disposition-report-customer-names--9-december-2026)
