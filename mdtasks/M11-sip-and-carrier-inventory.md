# M11 — SIP and carrier inventory

The extension editor suggests the next workspace number, accounts for reserved inventory codes and allows manual numbering. Existing numbers remain editable under the usual uniqueness checks. [Numbering tests](../frontend/tests/extension-number.test.mjs)

Extension settings bind to existing organization inventory. Scoped CID sources can select a saved response mapping. The browser tests mapping against synthetic JSON. Provider interoperability remains open. [Administrative workflow evidence](../docs/MORPHEUS_MODULES.md)

**Goal:** Track telephony infrastructure without exposing secrets.
**Module dependencies:** 04,06
**Status:** LOCALLY_VERIFIED

## Architecture context

Use Eloquent for scoped inventory records. Keep provider credentials in separate secret storage and omit references to them from API resources. Read health through M04 and record the observation time.

## Local implementation and verification

Persist organization-owned asset metadata, read mock health through M04, then subject version changes to independent approval with a rollback plan.

SIP trunk profiles and per-server channel budgets now reference active inventory in the same organization. Local tests cover Asterisk 20/22 driver selection, a remote legacy peer, FreeSWITCH and Go SIP profiles, modeled occupancy and OpenSIPS dialog samples. Native interoperability and measured node capacity remain open. [Setup and limits](../docs/architecture/TELEPHONY_ROUTING.md) · [PostgreSQL scenarios](../backend/tests/Integration/TelephonyPlanTest.php)

[PostgreSQL review scenarios](../backend/tests/Integration/ConfigurationRegistryTest.php) · [Chrome workflow](../frontend/tests/domain-browser.mjs) · [OpenAPI module](../backend/resources/openapi/modules/configuration-review.json) · [Security verification](../docs/SECURITY_VERIFICATION.md)

The evidence covers isolated development and synthetic records. Formal review and linked PR evidence remain open.

Extension inventory supports reviewed CSV import, deduplication and CSV export. The Add User extension dropdown lists active, unassigned entries in the chosen workspace and reflects new entries from Extensions. Chrome verified creation, assignment and the linked Softphone number using synthetic fixtures. Native endpoint provisioning remains open. [Verification](../docs/PROJECT_STATUS.md#sign-in-and-user-extension-assignment--8-december-2026)

SIP Trunks now saves phone state, area code and line type conditions, edits lifecycle state and previews a single saved trunk with synthetic digits. The route planner applies the same rules during failover. The trunk editor saves decimal rates in the existing integer field and manages custom header rows. The evidence covers local authorization, profile revisions and synthetic route decisions. [Verification](../docs/PROJECT_STATUS.md#sip-trunk-workflow--4-december-2026)

## Tickets

### M11-T01 — Inventory
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 04,06

**Context:** Track telephony infrastructure without exposing secrets.
**Implementation scope:** Model servers, endpoints and carrier metadata.
**Acceptance criteria:** Secret references never returned in APIs.

**Evidence.** A server-side synthetic vault locator was injected into an isolated inventory row. The listing omitted both the locator field and its value. Duplicate codes and cross-organization reads were rejected. Chrome created a synthetic carrier.

The trunk and extension editors save inventory and local profiles in one transaction. PostgreSQL checks cover invalid profile rollback and stale version conflicts. Caller ID pool checks cover normalized CSV and duplicate rejection. [Configuration tests](../backend/tests/Integration/ConfigurationCatalogTest.php)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M11-T02 — Health observation
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M11-T01

**Context:** Track telephony infrastructure without exposing secrets.
**Implementation scope:** Normalize authorized read-only health observations.
**Acceptance criteria:** Unknown and offline distinguished.

**Evidence.** The review suite distinguished a known offline mock trunk from an unobserved record with unknown state and no observation time. Chrome displayed the provider observation. Native SIP availability remains unverified.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M11-T03 — Configuration review
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M11-T02

**Context:** Track telephony infrastructure without exposing secrets.
**Implementation scope:** Define approval, rollback and ownership requirements for changes.
**Acceptance criteria:** Unapproved configurations remain drafts.

**Evidence.** The suite rejected publication of a draft, self-approval, viewer approval and stale reviews. It exercised independent owner approval, local publication and archival. The browser author could save a draft but could not approve it.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
