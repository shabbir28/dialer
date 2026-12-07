# M03 — Organizations and teams

**Goal:** Model organizational boundaries and membership.
**Module dependencies:** 02
**Status:** REVIEW

## Architecture context

Model organizations, branches, teams and membership in PostgreSQL with Laravel migrations and Eloquent relationships. Apply organization scope before lookup and enforce Laravel Policies on mutations. Versioned settings belong to the organization that owns them.

## Local implementation plan

1. Create organization, branch, team, membership and settings tables. Use tenant-scoped unique keys and composite foreign keys for nested records.
2. Check the signed-in actor’s organization membership before every lookup. Owners manage memberships and the organization itself. Managers edit the structure and settings. Viewers have read access. Serialize changes to membership and retain an owner.
3. Require an expected version for settings changes. Preserve the prior values in immutable history. Verify constraint failures, role boundaries, foreign identifiers, history and stale updates in the isolated PostgreSQL database.
4. Connect the organization management screen to these endpoints, including validation, confirmation and error states.

The User Groups register links team membership to the applicable organization roles. A credential scoped to group management can maintain groups within its organization. [Administration review](../docs/MORPHEUS_MODULES.md)

User Groups has a dedicated register with member counts and a shortcut to organization permissions. Changes to organization membership roles require an owner. [Administration review](../docs/MORPHEUS_MODULES.md)

The group editor records a purpose, shows Agent members and configures supported call restrictions. Owners and managers can assign an existing active Agent to a group in the same workspace without granting a new membership or changing its role. The API rejects foreign team IDs, non-Agent targets and unapproved policy keys. [Group evidence](../docs/PROJECT_STATUS.md#agent-portal-and-user-groups--8-december-2026)

## Tickets

### M03-T01 — Organization model
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** Module prerequisites 02

**Context:** Model organizational boundaries and membership.
**Implementation scope:** Implement organizations, branches, teams and membership schemas.
**Acceptance criteria:** Foreign keys and scoped uniqueness verified.

**Local evidence.** Isolated PostgreSQL enforced scoped unique keys and rejected cross-tenant foreign keys even on direct writes. Both database profiles passed additive migration checks. [PostgreSQL tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/organizations.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M03-T02 — Management API
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M03-T01

**Context:** Model organizational boundaries and membership.
**Implementation scope:** Expose scoped CRUD and membership endpoints.
**Acceptance criteria:** Cross-organization reads and mutations denied.

**Local evidence.** Directory and membership APIs enforced the combination of active platform permission and resource membership. The tests cover foreign IDs, last-owner protection and an auditor with an owner membership. [PostgreSQL tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/organizations.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M03-T03 — Settings
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M03-T02

**Context:** Model organizational boundaries and membership.
**Implementation scope:** Add versioned organization settings and validation.
**Acceptance criteria:** Invalid settings rejected; history preserved.

**Local evidence.** Settings tests rejected invalid timezones and stale revisions and preserved the prior value, actor and correlated audit entry. [PostgreSQL tests](../backend/tests/Integration/OrganizationDirectoryTest.php) · [API contract](../backend/resources/openapi/modules/organizations.json)

**Definition of done:**
- [ ] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
