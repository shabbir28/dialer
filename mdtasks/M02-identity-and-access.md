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

The sign-in redesign passed desktop and mobile browser checks with the existing CSRF and session flow. Add User can assign an available extension while creating the account. Workspace membership, account creation and assignment are audited in one transaction. Browser and PostgreSQL tests verify a new extension assignment and reject unavailable or out-of-scope profiles. [Verification](../docs/PROJECT_STATUS.md#sign-in-and-user-extension-assignment--8-december-2026)

The Access tab offers built-in and custom roles according to the actor's permissions. Super Admin can add named Softphone roles to the persistent platform directory. Admin can create users with those custom roles in a workspace where Admin can manage members. Custom roles grant access to the simulated Softphone and the user's workspace list. Admin can manage Dispositions under Settings. Existing audit accounts retain their audit access until explicitly reassigned. [Identity lifecycle and provisioning](../docs/architecture/IDENTITY.md)

The built-in Agent role opens the Agent portal. Admin can create Agents in managed workspaces with optional group and extension assignments. PostgreSQL tests verified tenant isolation and denied access to the Users, Roles, Campaigns and Teams APIs from Agent sessions. [Agent access evidence](../docs/PROJECT_STATUS.md#agent-portal-and-user-groups--8-december-2026)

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

The Roles table offers a full-page View action. Super Admin can rename custom roles and delete unassigned ones after confirmation. The backend checks the current role name and all account assignments, including inactive accounts, inside the write transaction. [API and authorization tests](../backend/tests/Integration/PlatformAccessTest.php)

The platform role register opens both built-in and custom roles by stable role ID. The browser regression covers a legacy custom role also named agent, assignment labels and direct permission links after sign-in. [Verification](../docs/PROJECT_STATUS.md#agent-portal-and-user-groups--8-december-2026)
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M02-T01

**Context:** Protect all application resources.
**Implementation scope:** Define granular permissions and resource-level authorization.
**Acceptance criteria:** Cross-role and unauthorized access tests pass.

**Evidence.** The HTTP suite covers the built-in, legacy audit and custom Softphone roles, including denied privilege escalation, workspace boundaries, deactivation controls and scoped settings. Chrome verified the Roles editor, the Access dropdown, Admin role assignment and Softphone-only navigation. [Platform access tests](../backend/tests/Integration/PlatformAccessTest.php)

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
