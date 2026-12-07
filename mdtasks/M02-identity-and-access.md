# M02 — Identity and access

**Goal:** Protect all application resources.
**Module dependencies:** 01
**Status:** LOCALLY_VERIFIED

## Architecture context

Laravel Sanctum authenticates first-party SPA sessions and scoped API tokens. Laravel Policies enforce RBAC against the resource and organization on each request. Laravel services own revocation and privileged-action auditing in the application PostgreSQL database.

## Local implementation and verification

Use PostgreSQL-backed Sanctum sessions, then enforce resource policies and persist audited administrative writes. [Identity lifecycle and provisioning](../docs/architecture/IDENTITY.md)

[HTTP verification](../backend/tests/Integration/IdentityHttpTest.php) · [Session tests](../backend/tests/Unit/SessionValidityTest.php) · [Chrome workflow](../frontend/tests/identity-browser.mjs) · [OpenAPI module](../backend/resources/openapi/modules/identity.json) · [Security verification](../docs/SECURITY_VERIFICATION.md)

The evidence covers isolated development and synthetic records. Formal review and linked PR evidence remain open.

The role editor and PostgreSQL tests now cover direct and team assignments, permission intersections and conflicts. Users can assign saved extensions and export the authorized directory. [Administration review](../docs/MORPHEUS_MODULES.md)

The Users editor separates Profile, Access and Extension. Workspace access uses the existing organization membership policy. An organization owner can set the member's role and group. [Administration review](../docs/MORPHEUS_MODULES.md)

Both Add user and Edit user offer Admin and Super Admin in the Access tab. The platform Roles screen lists both roles, with organization permissions available from its own view. The API accepts only these two platform roles for assignments. Existing audit accounts retain their previous access until a Super Admin explicitly changes their assignment. [Identity lifecycle and provisioning](../docs/architecture/IDENTITY.md)

## Tickets

### M02-T01 — Identity lifecycle
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 01

**Context:** Protect all application resources.
**Implementation scope:** Implement authentication, session expiry and revocation.
**Acceptance criteria:** Expired and revoked sessions rejected.

**Evidence.** An independent PHP HTTP process returned 419 for login without CSRF and 401 for an anonymous, expired, revoked or replayed session. The middleware tests also cover absolute expiry and account deactivation.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M02-T02 — RBAC
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M02-T01

**Context:** Protect all application resources.
**Implementation scope:** Define granular permissions and resource-level authorization.
**Acceptance criteria:** Cross-role and unauthorized access tests pass.

**Evidence.** The real HTTP suite exercised admin, auditor and operator roles, role escalation denial, self-demotion and self-deactivation denial, account updates, pagination and unknown parameters. Chrome exercised role assignment and account deactivation through the administration screen.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M02-T03 — Audit trail
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M02-T02

**Context:** Protect all application resources.
**Implementation scope:** Record privileged actions with actor, scope and correlation ID.
**Acceptance criteria:** Sensitive values redacted; audit records queryable.

**Evidence.** The HTTP test queried the audit feed as an auditor, denied an operator, checked the exact allowlist, and verified actor, target and request correlation. Chrome exercised the audit view after account mutations.

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
