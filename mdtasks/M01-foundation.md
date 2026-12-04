# M01 — Foundation

**Goal:** Establish reproducible application and development boundaries.
**Module dependencies:** None
**Status:** BLOCKED

Laravel and the React console run on loopback. The existing development database and isolated test database passed verification. Later module migrations and tests are recorded separately in the current report. A persistent Redis service and formal M01 approval are outstanding. [Foundation completion report](../docs/PROJECT_STATUS.md)

## Architecture context

Bootstrap an independently installable PHP/Laravel API for native Windows. The React/TypeScript console consumes its versioned health contracts. Use the developer-selected local PostgreSQL database for forward migrations, a separate test database, isolated Redis and a mock provider. The M01 mock establishes local configuration and health. Deterministic telephony events and the native adapter belong to M04.

## Tickets

### M01-T01 — Repository and architecture
**Status:** REVIEW  
**Owner:** Unassigned  
**Depends on:** None

**Context:** Establish reproducible application and development boundaries.
**Implementation scope:** Initialize the Laravel backend, PHP module boundaries, shared OpenAPI contracts, linting and architecture decision records. Prepare an independent React/TypeScript foundation console with offline fixtures and an explicit local API source, and document the native Windows toolchain.
**Acceptance criteria:** CI builds; module boundaries documented; no secrets committed.

**Evidence.** The architecture revision has been reviewed. Herd PHP 8.5.13 resolved and installed the Composer lock. Strict validation, platform checks, native lint, PHPUnit, frontend build and contract checks passed. Hosted CI and linked PR evidence remain outstanding under the instruction against GitHub operations. [Independent review](../docs/M01_READINESS_REVIEW.md) · [Verification evidence](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [x] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M01-T02 — Local infrastructure
**Status:** BLOCKED  
**Owner:** Unassigned  
**Depends on:** M01-T01

**Context:** Establish reproducible application and development boundaries.
**Implementation scope:** Provide isolated PostgreSQL, Redis and mock provider configuration. Validate environment settings, run application-owned Laravel migrations, emit structured logs, and expose separate liveness and readiness checks.
**Acceptance criteria:** Fresh checkout starts in lab; health checks pass.

**Evidence.** Read-only catalog checks identified one pending migration in the existing development database. Laravel applied it once and the repeat run made no changes. The dedicated test database passed an independent authenticated PHPUnit check. Laravel liveness, degraded readiness, redaction and correlation passed. Real Redis and T01 sign-off are outstanding. [Lab evidence](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [x] Implementation or design artifact reviewed.
- [ ] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.

### M01-T03 — API conventions
**Status:** LOCALLY_VERIFIED  
**Owner:** Unassigned  
**Depends on:** M01-T02

**Context:** Establish reproducible application and development boundaries.
**Implementation scope:** Define versioned Laravel JSON routes, success/error envelopes, pagination and request IDs. Apply request validation and global exception rendering, publish the OpenAPI specification and exercise example endpoints with automated foundation tests.
**Acceptance criteria:** Generated specification validates; example endpoints pass contract tests.

**Evidence.** Artisan's export matched the canonical document byte-for-byte. OpenAPI, PHPUnit and the live HTTP contract suite passed. Chrome displayed the actual Laravel liveness and readiness responses and correlated IDs through Vite. The contract criteria have local evidence. Closure awaits the T02 prerequisite and review evidence. [API verification](../docs/PROJECT_STATUS.md)

**Definition of done:**
- [x] Implementation or design artifact reviewed.
- [x] Relevant unit/contract/integration tests pass.
- [x] API/schema documentation updated where applicable.
- [x] Authorization, audit and error paths verified.
- [ ] PR and test evidence linked.
