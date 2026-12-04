# M19 — Integrations

**Goal:** Enable restricted and auditable external data exchange.
**Module dependencies:** 02,06,07,09,16
**Status:** LOCALLY_VERIFIED

## Architecture context

Issue scoped Sanctum tokens and enforce resource access with Laravel Policies. Queue signed webhook deliveries with bounded retries and deduplication. Apply field allowlists and organization scope to CRM mappings.

## Local implementation and verification

Issue a hashed, tenant-bound Sanctum credential, deliver an allowlisted event to an isolated signed receiver and enforce explicit import/export field maps.

[PostgreSQL verification](../backend/tests/Integration/FinanceIntegrationTest.php) · [Chrome workflow](../frontend/tests/domain-browser.mjs) · [OpenAPI module](../backend/resources/openapi/modules/billing-integrations.json) · [Security verification](../docs/SECURITY_VERIFICATION.md)

The evidence covers isolated development and synthetic records. Formal review and linked PR evidence remain open.

Organization API keys now cover 33 of the 49 reference grants. The additional operations cover groups, member lookup and queue preferences. Laravel tests exercise token scope, organization and destination-kind restrictions. [Administration review](../docs/MORPHEUS_MODULES.md)

New keys start with every operation unset. The operator explicitly selects grants before creation, and can review available operations and expiry in the register. [Administration review](../docs/MORPHEUS_MODULES.md)

The local API Reference shows the running OpenAPI contract with operation search, authentication details, per-operation key grants, request examples and response schemas. [Developer reference](../docs/MORPHEUS_ROUTING_COMPARISON.md#local-developer-reference)

## Tickets

### M19-T01 — API clients
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 02,06,07,09,16

**Context:** Enable restricted and auditable external data exchange.
**Implementation scope:** Issue scoped credentials with expiry and revocation.
**Acceptance criteria:** Secrets shown only at creation; revoked keys rejected.

**Evidence.** The suite verified one-time disclosure, hash-only storage, org binding, token abilities, expiry and revocation. A bearer was rejected on a cookie-only route. Chrome exercised one-time display and revocation.

The permission editor exposes 27 enforceable operation grants. The route-to-grant check covers all 34 scoped call-control operations. Isolated PostgreSQL tests verified that grant changes take effect on the same key, wrong-organization access is denied, missing permissions return 403 and revoked keys return 401. The development database received an additive nullable public-prefix column. [API registry and verification](../docs/API_IMPLEMENTATION_STATUS.md)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M19-T02 — Webhook events
**Status:** SIMULATED  
**Owner:** Unassigned  
**Depends on:** M19-T01

**Context:** Enable restricted and auditable external data exchange.
**Implementation scope:** Implement signed delivery of approved non-sensitive events.
**Acceptance criteria:** Replay protection, retries and redaction tested.

**Evidence.** The local receiver verified timestamped HMACs, rejected stale or bad signatures, deduplicated receipts and bounded repeated failures at three attempts. Chrome observed a signed delivery through Laravel’s local synchronous queue. Persistent Redis-worker retries and external transport remain separate release checks.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M19-T03 — CRM mapping
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M19-T02

**Context:** Enable restricted and auditable external data exchange.
**Implementation scope:** Define authorized field mappings and import/export contracts.
**Acceptance criteria:** Unauthorized fields and cross-tenant mappings rejected.

**Evidence.** The API rejected unapproved fields, restricted previews to approved fields, and allowed read-only auditor preview while denying credential issuance. Chrome created an export map and verified the exact transformed record. The mapping lookup is scoped to the resolved organization.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
