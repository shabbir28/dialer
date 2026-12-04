# M15 — Recordings and QA

**Goal:** Protect recordings and support authorized quality review.
**Module dependencies:** 02,09
**Status:** SIMULATED

## Architecture context

Store private recording references, retention metadata and QA evaluations in PostgreSQL. A Laravel Policy checks organization, role and applicable consent before a service grants short-lived access to media. The storage location and retention rules require owner review.

The separate Audio Library supports local PCM WAV clips and ordered soundboard playback for training. This workflow is independent of protected call recordings, consent review and recording retention. [Reference workflows](../docs/MORPHEUS_MODULES.md)

## Tickets

### M15-T01 — Recording metadata
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 02,09

**Context:** Protect recordings and support authorized quality review.
**Implementation scope:** Model storage references, access scope and retention.
**Acceptance criteria:** No public object URLs; missing consent blocks access where required.

**Local evidence.** Recording metadata refers to an observed synthetic call. Media flags and consent govern access. An authorized private media store remains a release dependency. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M15-T02 — Playback authorization
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M15-T01

**Context:** Protect recordings and support authorized quality review.
**Implementation scope:** Design short-lived access grants and access audit.
**Acceptance criteria:** Unauthorized access denied; expiry tested.

**Local evidence.** Actor-bound, single-use playback grants expire and recheck policy. Local playback returns a generated WAV calibration sample. Production media retrieval needs a separately approved store. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M15-T03 — QA evaluations
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M15-T02

**Context:** Protect recordings and support authorized quality review.
**Implementation scope:** Implement templates, scores and revision history.
**Acceptance criteria:** Evaluations scoped to authorized reviewers.

**Local evidence.** Versioned review templates and scoped QA evaluations enforce reviewer access and validate scores. [PostgreSQL tests](../backend/tests/Integration/CallbackAndRecordingTest.php) · [Verification report](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

## Settings verification · 4 December 2026

Audio Library can save WAV and metadata atomically. Soundboard groups persist clip order and use the existing local playback endpoint. Media publication and live call playback remain open. See [verification commands and evidence](../docs/PROJECT_STATUS.md#settings-workflows--4-december-2026).
