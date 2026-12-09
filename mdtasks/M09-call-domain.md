# M09 — Call domain

**Goal:** Represent call history without exposing unrestricted telephony control.
**Module dependencies:** 04,05,06
**Status:** REVIEW

## Architecture context

Project normalized events from M04 into PostgreSQL records for calls, legs and timelines. Laravel services handle correlation and idempotency. Scope and redact API history according to the caller’s permissions.

## Local implementation plan

Store scoped calls, legs and accepted event identifiers. Rebuild the timeline in event-time order, retain incomplete calls and re-evaluate gaps on later fixture replay. Test redaction, pagination, duplicate handling and foreign scope.

## Tickets

### M09-T01 — Call schema
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 04,05,06

**Context:** Represent call history without exposing unrestricted telephony control.
**Implementation scope:** Model calls, legs, events and correlation identifiers.
**Acceptance criteria:** Multiple legs correlate; duplicate events deduplicated.

**Local evidence.** A synthetic call correlated two legs with five distinct events. Replaying the same fixture reported only duplicates and preserved storage. [PostgreSQL tests](../backend/tests/Integration/CallHistoryTest.php) · [API contract](../backend/resources/openapi/modules/calls.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M09-T02 — Lifecycle projection
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M09-T01

**Context:** Represent call history without exposing unrestricted telephony control.
**Implementation scope:** Build state projection from synthetic and authorized read-only events.
**Acceptance criteria:** Out-of-order and missing events handled.

**Local evidence.** An incomplete projection exposed its event gap. A later synthetic observation closed the gap and rebuilt the completed state. [PostgreSQL tests](../backend/tests/Integration/CallHistoryTest.php) · [API contract](../backend/resources/openapi/modules/calls.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M09-T03 — Call history API
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M09-T02

**Context:** Represent call history without exposing unrestricted telephony control.
**Implementation scope:** Expose scoped history and event timelines.
**Acceptance criteria:** PII redacted where required; pagination deterministic.

**Local evidence.** History tests covered deterministic pagination, chronological timeline order, cross-tenant denial, and redaction of additional provider fields from successful and error responses. [PostgreSQL tests](../backend/tests/Integration/CallHistoryTest.php) · [API contract](../backend/resources/openapi/modules/calls.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

**Local verification, 9 December 2026.** Optional customer number and hang-up party fields were verified on both local databases. Call history redaction and rejection of malformed or conflicting provider metadata passed in the isolated PostgreSQL suite. [Verification results](../docs/PROJECT_STATUS.md)
