# Architecture revision report

**3 December 2026.** The architecture now specifies a modular Laravel application, a separate React client and an application-owned PostgreSQL database. The revision covers all 21 backlog documents, 20 modules and 63 original tickets. M01 remains the review gate for business features. The frontend preparation uses the M01 contract and synthetic responses so that it can be built and tested independently.

## Decisions and their consequences

| Area | Superseded or baseline decision | Adopted design and module impact |
| --- | --- | --- |
| Backend | NestJS, server-side TypeScript and Node application services | PHP 8.4 or 8.5 with Laravel 13. Modules own their controllers, validators, application services, persistence and tests. The service container supplies dependencies. TypeScript remains the browser language. |
| Data | Prisma for custom metadata, with VICIdial retaining MariaDB | Eloquent and Laravel migrations manage the application's PostgreSQL schema. Separate development and test databases hold application data. VICIdial owns native records and Asterisk owns call execution. |
| Jobs and cache | BullMQ | Laravel Queues handle background work. Redis supplies queue and cache connections. M17 exports recheck access at execution and expire according to policy. |
| Real-time updates | Socket.IO | Laravel Reverb delivers authorized events. Laravel Echo consumes scoped updates and reconnect snapshots in M16. |
| Identity and scope | Identity, permission, revocation and audit tickets | Sanctum provides the planned session and token mechanisms. RBAC and Laravel Policies enforce resource and organization access in M02 and dependent modules. |
| HTTP and testing | Shared contracts and backend Jest tests | Versioned REST and OpenAPI define request IDs, errors, validation and pagination conventions. PHPUnit tests the Laravel pipeline. Node tooling checks the contract and the frontend's synthetic examples. |
| Client | Frontend work follows backend contracts | React, TypeScript, Vite and Tailwind CSS form a separate npm project. The foundation console supports offline fixture replay and live local Laravel probes. Authentication, live monitoring and call controls retain their module gates. |
| Environment and release | Reproducible lab and reviewed deployment | Native Windows development uses separate PostgreSQL and Redis processes. Ubuntu, Nginx and PHP-FPM are the future deployment targets. Developer setup requires neither containers nor WSL. |

Version compatibility and package sources are recorded in the [stack matrix](architecture/TECH_STACK.md). The [system design](architecture/SYSTEM_ARCHITECTURE.md), [database ownership](architecture/DATABASE_ARCHITECTURE.md), [API contract](architecture/API_ARCHITECTURE.md), [security model](architecture/SECURITY_ARCHITECTURE.md) and [telephony boundaries](architecture/TELEPHONY_BOUNDARIES.md) describe the resulting interfaces.

## Source comparison

The original local archive `dialer-mdtasks.zip` is retained with SHA-256 `7e2f5ffa2621bbebf3e746e8688458215aeb86533bba66bd887935e0c48de668`. The active [backlog](../mdtasks/README.md) and the supplied local extraction in `dialer-mdtasks/` have matching file contents. A read-only comparison opened each Markdown entry from the ZIP, matched its basename to both working trees and checked fields in their original order after normalizing line endings and trailing whitespace.

| Check | Observed result |
| --- | --- |
| Document inventory | All 21 active documents changed relative to the archive. All 21 active files matched the SHA-256 digest of the corresponding extracted copy. |
| Backlog index | All 20 original module index rows matched, including module IDs, direct dependencies, ticket counts and filenames. |
| Modules | All 20 ID/title headings, goal statements and module prerequisite lines matched. |
| Tickets | All 63 unique ID/title headings, ticket contexts, prerequisite lines and acceptance-criteria statements matched. The original order was preserved. |
| Completion requirements | All 315 original definition-of-done items matched in order, five per ticket. |
| Implementation wording | 58 of 63 scope lines matched the archive. The three M01 scopes specify the Laravel, lab and API foundation. M16-T02 names Reverb and Echo. M17-T03 names Laravel Queues and keeps permission checks and expiry. |

M01's module and three tickets carry evidence and outstanding gates. The 60 later tickets remain TODO. The [dependency register](architecture/MODULE_DEPENDENCIES.md) gives the full graph, and the [implementation plan](IMPLEMENTATION_PLAN.md) gives the review sequence.

## File-by-file revision

The index and every module received architecture-specific guidance. The retained requirements below identify the functional work behind each module. Ticket-level acceptance wording is available in each linked file.

| Revised file | How the revised architecture preserves its requirements |
| --- | --- |
| [README.md](../mdtasks/README.md) | Names the Laravel and React stack, native data ownership, ticket workflow, module sequencing, evidence and release gates. Retains the module index and open decisions. |
| [M01 Foundation](../mdtasks/M01-foundation.md) | Laravel workspace, linting, architecture decisions and a Windows build. Isolated PostgreSQL, Redis and mock provider underpin startup and health checks. OpenAPI still covers errors, pagination, request IDs and contract examples. |
| [M02 Identity and access](../mdtasks/M02-identity-and-access.md) | Sanctum sessions and tokens support expiry and revocation. Policies check RBAC and resource scope. Privileged actions retain actor, scope, correlation and redaction requirements. |
| [M03 Organizations and teams](../mdtasks/M03-organizations-and-teams.md) | Eloquent relationships and migrations model organizations, branches, teams and memberships. Scoped uniqueness, cross-organization denial and versioned settings remain required. |
| [M04 Provider adapter](../mdtasks/M04-provider-adapter.md) | A PHP interface isolates revision and license inventory, verified capabilities, read-only observations, deterministic fixtures and reconciliation of unknown, duplicate or stale observations. |
| [M05 Agent management](../mdtasks/M05-agent-management.md) | Application-owned mappings distinguish agents from provider IDs. The read model carries timestamps, identifies unknown and offline states, and validates simulated transitions. |
| [M06 Compliance](../mdtasks/M06-compliance.md) | PostgreSQL stores consent and suppression evidence. A Laravel eligibility service must deny on missing evidence or policy. Retention, deletion, access restrictions and jurisdiction review remain mandatory. |
| [M07 Lead and list management](../mdtasks/M07-lead-and-list-management.md) | Form Requests and scoped persistence support custom fields, provenance, dry-run import, deduplication and quarantined rows. Reconciliation compares authorized snapshots without native mutation. |
| [M08 Campaign management](../mdtasks/M08-campaign-management.md) | Eloquent stores scoped metadata, versioned drafts, approvals and history. The API exposes gaps between desired and observed state. A comparison cannot activate a campaign. |
| [M09 Call domain](../mdtasks/M09-call-domain.md) | Laravel projects calls, legs and deduplicated events into PostgreSQL, handles missing or reordered events, and serves scoped, redacted timelines with deterministic pagination. |
| [M10 Inbound and IVR](../mdtasks/M10-inbound-and-ivr.md) | PostgreSQL stores owned DID, queue and flow metadata. A PHP validator checks draft graphs, fallback paths, destinations and loops. Observed history includes freshness. |
| [M11 SIP and carrier inventory](../mdtasks/M11-sip-and-carrier-inventory.md) | Eloquent stores scoped endpoint, server and carrier inventory. Secrets remain outside API responses. Health distinguishes unknown and offline. Configuration changes require review and rollback planning. |
| [M12 Routing policy](../mdtasks/M12-routing-policy.md) | Versioned drafts reference approved destinations. Synthetic policy runs produce deterministic decisions and audit traces. Live publication requires operational approval. |
| [M13 Dialing domain](../mdtasks/M13-dialing-domain.md) | PHP models the synthetic dialing lifecycle. Native mode and scheduler ownership stay with VICIdial. Capability, compliance, specialist and isolated-lab review remain release gates. |
| [M14 Callbacks and dispositions](../mdtasks/M14-callbacks-and-dispositions.md) | Eloquent stores requested times, consent scope, cancellations and outcomes. Opt-outs update suppression atomically. Authorized history reads do not initiate calls. |
| [M15 Recordings and QA](../mdtasks/M15-recordings-and-qa.md) | Policies govern private recording references and short-lived playback grants. Access audit, required consent, scope, retention, reviewer permissions and revision history remain in scope. |
| [M16 Live monitoring](../mdtasks/M16-live-monitoring.md) | Versioned normalized events support deduplication and ordering. Reverb and Echo carry read-only, authorized updates and reconnect snapshots. Disconnections and stale observations need explicit states. |
| [M17 Reporting and analytics](../mdtasks/M17-reporting-and-analytics.md) | PostgreSQL queries use defined metrics, denominators, timezones and deterministic pagination. Laravel Queues generates scoped exports with access checks, expiry and PII controls. |
| [M18 Billing and rates](../mdtasks/M18-billing-and-rates.md) | Immutable rate versions and explicit currencies support historical reconciliation, rounding checks and permission-scoped reports. Discrepancies stay auditable. |
| [M19 Integrations](../mdtasks/M19-integrations.md) | Scoped Sanctum credentials support expiry, one-time secret display and revocation. Signed webhooks, replay controls, retries, field allowlists and tenant-scoped CRM mappings remain required. |
| [M20 System administration and release](../mdtasks/M20-system-administration-and-release.md) | Private monitoring covers the API, workers, Reverb, PostgreSQL and Redis. Restore exercises, security review, migration and rollback plans, specialist approval and release evidence remain prerequisites. |

## Foundation boundary and verification

The Laravel foundation defines three reads under `/api/v1`. Liveness reports that the request pipeline responds. Readiness checks PostgreSQL and Redis, with a documented 503 when a dependency is unavailable. The third endpoint serves the raw OpenAPI document. One authored migration creates `failed_jobs` in the application database. M01's mock setting keeps telephony out of these probes. The frontend consumes the same versioned contract. [OpenAPI document](../backend/resources/openapi/v1.json) · [Frontend setup](../frontend/README.md)

**Verified independently of PHP.** The archive comparison above passed. Node validated the OpenAPI document, its three paths and seven response examples. A static parser accepted the PHP sources. A newly initialized PostgreSQL 18.4 cluster authenticated `dialer_app` to its own empty `dialer_dev` and `dialer_test` databases on port 55432. The cluster was shut down and removed. The [project status](PROJECT_STATUS.md) records the current frontend checks and test counts. The [environment report](ENVIRONMENT.md) contains the database observations.

**At the time of the architecture revision**, application control blocked the standalone PHP 8.4.28 build. Herd subsequently provided an approved PHP 8.5.13 runtime. The [current M01 status](PROJECT_STATUS.md) supersedes the earlier runtime assessment. The [Windows guide](ENVIRONMENT.md) and [verification runbook](M01_BACKEND_VERIFICATION.md) document the native lab. The [CI workflow](../.github/workflows/foundation.yml) specifies Windows checks and separate PostgreSQL/Redis integration.

## Open decisions

| Decision | Where it must be resolved |
| --- | --- |
| Installed VICIdial revision, licensing, available read interfaces and native ownership | M04 capability inventory and authorized lab evidence |
| Applicable jurisdictions, consent evidence, suppression and retention policy | M06 compliance and privacy review |
| Deployment topology, workloads, alert thresholds, recovery objectives and service supervision | M16 and M20 operational planning |
| Ticket owners, team capacity, acceptance reviewers and release authority | Sprint planning and M20 release review |

The [persistent project instructions](../AGENTS.md) and [development standards](architecture/DEVELOPMENT_STANDARDS.md) apply to subsequent work. M02–M20 and any integration with live telephony require their documented prerequisites and approvals.
