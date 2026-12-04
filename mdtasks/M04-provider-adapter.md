# M04 — Provider adapter

**Goal:** Isolate native VICIdial and Asterisk dependencies.
**Module dependencies:** 01,02
**Status:** IN_PROGRESS

## Architecture context

Define a PHP interface for provider reads, bind implementations through Laravel’s service container and test normalizations with synthetic fixtures. VICIdial owns its MariaDB schema and Asterisk owns runtime call state. Only the adapter may consume approved read interfaces after installed capabilities and authorization are verified.

## Local implementation plan

1. Inventory evidence by capability. The installed VICIdial/Asterisk revisions, licenses, native functions and native schema are unverified pending specialist inspection of an authorized lab.
2. Define server-side read contracts for health, campaigns and agents. Bind only a deterministic synthetic adapter. Normalize unknown values, malformed responses and transport errors without exposing provider data or credentials.
3. Project ordered, scoped fixture observations by provider identity and event time. Verify repeated, unknown and stale events in contract tests and surface provenance and freshness in the provider screen.

## Capability evidence

| Capability | Verified local evidence | Native status |
|---|---|---|
| Health, campaign and agent reads | Synthetic fixtures only | Unverified pending installed revision, schema, license and read authorization |
| Provider error and timeout handling | Synthetic failure scenarios | Native behavior unverified |
| Native dialing, SIP and external communications | Outside the local adapter | Unsupported |

## Tickets

### M04-T01 — Source and license audit
**Status:** BLOCKED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 01,02

**Context:** Isolate native VICIdial and Asterisk dependencies.
**Implementation scope:** Inventory installed revision, license, schemas, available native functions and ownership boundaries.
**Acceptance criteria:** Capability matrix records verified versus unsupported features.

**Local evidence.** The capability inventory identifies supported synthetic reads and unavailable native actions. A specialist still needs an authorized lab to verify the installed native revision, license, schema and interfaces. [Provider contract tests](../backend/tests/Unit/ProviderReadTest.php) · [Scoped API tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/provider.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [ ] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M04-T02 — Read-only adapter
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M04-T01

**Context:** Isolate native VICIdial and Asterisk dependencies.
**Implementation scope:** Implement server-side authentication, response normalization and read-only health/campaign/agent queries.
**Acceptance criteria:** Contract fixtures cover native errors and timeouts; credentials never logged.

**Local evidence.** Fixture health, campaign and agent reads passed. Timeout, access denial and malformed data produced redacted failures. Native authentication and real read behavior need authorized specialist verification. [Provider contract tests](../backend/tests/Unit/ProviderReadTest.php) · [Scoped API tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/provider.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M04-T03 — Mock provider
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M04-T02

**Context:** Isolate native VICIdial and Asterisk dependencies.
**Implementation scope:** Provide deterministic simulated events and state fixtures.
**Acceptance criteria:** CI requires no live telephony connection.

**Local evidence.** The local provider binding returned repeatable health, agent and campaign observations from deterministic fixtures. Hosted CI for the original acceptance criterion remains deferred. [Provider contract tests](../backend/tests/Unit/ProviderReadTest.php) · [Scoped API tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/provider.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M04-T04 — Reconciliation contract
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M04-T03

**Context:** Isolate native VICIdial and Asterisk dependencies.
**Implementation scope:** Define provider mappings, unknown states and freshness metadata.
**Acceptance criteria:** Duplicate and stale observations handled without overwriting newer data.

**Local evidence.** Scoped reconciliation handled unknown/offline states, duplicates, stale observations, conflicting event IDs and foreign or malformed input. The test sources were synthetic. [Provider contract tests](../backend/tests/Unit/ProviderReadTest.php) · [Scoped API tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/provider.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
