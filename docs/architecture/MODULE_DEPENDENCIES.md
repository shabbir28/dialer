# Module dependencies

The backlog contains 20 modules and 63 tickets. The prerequisites below are the direct dependencies from the supplied module files. Each module’s first ticket inherits its module prerequisites. Each subsequent ticket depends on its immediate predecessor. M01–M20 identify planned boundaries within one Laravel backend.

| Module and source tickets | Direct prerequisites | Tickets | Contract or deliverable |
| --- | --- | ---: | --- |
| [M01 Foundation](../../mdtasks/M01-foundation.md) | None | 3 | Versioned API contract, lab bootstrap and health probes |
| [M02 Identity and access](../../mdtasks/M02-identity-and-access.md) | M01 | 3 | Authenticated identity, permission checks and privileged-action audit |
| [M03 Organizations and teams](../../mdtasks/M03-organizations-and-teams.md) | M02 | 3 | Tenant, branch, team and membership scopes |
| [M04 Provider adapter](../../mdtasks/M04-provider-adapter.md) | M01, M02 | 4 | Provider capability record, mock fixtures and normalized observations |
| [M05 Agent management](../../mdtasks/M05-agent-management.md) | M03, M04 | 3 | Scoped agent registrations and observed session state |
| [M06 Compliance](../../mdtasks/M06-compliance.md) | M03, M04 | 4 | Consent, suppression, contact eligibility and privacy rules |
| [M07 Lead and list management](../../mdtasks/M07-lead-and-list-management.md) | M03, M06 | 3 | Local lists, lead provenance and import reconciliation |
| [M08 Campaign management](../../mdtasks/M08-campaign-management.md) | M05, M06, M07 | 3 | Campaign metadata, approved drafts and comparisons |
| [M09 Call domain](../../mdtasks/M09-call-domain.md) | M04, M05, M06 | 3 | Deduplicated calls, legs, event history and timelines |
| [M10 Inbound and IVR](../../mdtasks/M10-inbound-and-ivr.md) | M04, M06, M09 | 3 | Inbound metadata, validated flow drafts and queue history |
| [M11 SIP and carrier inventory](../../mdtasks/M11-sip-and-carrier-inventory.md) | M04, M06 | 3 | Carrier inventory and scoped health observations |
| [M12 Routing policy](../../mdtasks/M12-routing-policy.md) | M06, M10, M11 | 3 | Routing drafts and simulation results |
| [M13 Dialing domain](../../mdtasks/M13-dialing-domain.md) | M04, M06, M08, M09 | 3 | Simulated dialing lifecycle and release gates |
| [M14 Callbacks and dispositions](../../mdtasks/M14-callbacks-and-dispositions.md) | M06, M07, M09 | 3 | Callback requests, disposition history and atomic opt-outs |
| [M15 Recordings and QA](../../mdtasks/M15-recordings-and-qa.md) | M02, M09 | 3 | Recording permissions and QA records |
| [M16 Live monitoring](../../mdtasks/M16-live-monitoring.md) | M04, M05, M09 | 3 | Tenant-authorized event subscriptions and freshness-aware snapshots |
| [M17 Reporting and analytics](../../mdtasks/M17-reporting-and-analytics.md) | M09, M14, M15, M16 | 3 | Metric definitions, historical reports and expiring exports |
| [M18 Billing and rates](../../mdtasks/M18-billing-and-rates.md) | M09, M11, M17 | 3 | Rate versions, cost discrepancies and finance reports |
| [M19 Integrations](../../mdtasks/M19-integrations.md) | M02, M06, M07, M09, M16 | 3 | Scoped API clients, signed events and authorized CRM mappings |
| [M20 System administration and release](../../mdtasks/M20-system-administration-and-release.md) | M01, M02, M04, M06, M16, M17, M19 | 4 | Operational telemetry, recovery evidence and release runbooks |

## Foundation review

1. **M01-T01** establishes the repository, PHP module boundaries, linting, shared contracts and architecture decisions. Retain CI evidence, module documentation and the secrets check.
2. **M01-T02** consumes the repository foundation. Verify startup, environment validation, application migrations, structured logging, and health on a fresh native Windows lab with dedicated PostgreSQL, Redis and the mock provider.
3. **M01-T03** consumes that local environment. Validate the published OpenAPI artifact and exercise the versioned JSON contract, including error responses, request IDs, request validation and pagination.
4. Use the verified M01 runtime as the basis for owner-authorized local module development. Track Redis and hosted release evidence separately. A prepared migration, test or configuration example still requires execution evidence for its acceptance criteria.

## Ownership across modules

- M01 configures mock-only local operation. M04 owns provider capabilities, observation contracts, deterministic event fixtures and future read-only integration. Domain controllers and jobs consume the PHP interface through Laravel’s container.
- M06 owns contact eligibility. M07 compares snapshots through the M04 boundary available through M06. M15’s recording consent checks use the policy defined in M06, a transitive dependency through M09.
- M09 owns normalized call history. M16 publishes observed updates via Reverb and Echo. M17 defines reporting projections and M18 reconciles financial records from historical inputs.
- M01 supplies baseline logs and probes. M20 extends them with private operational metrics, alerts, recovery drills and release evidence.
- React consumes the versioned API and authorized broadcasts. It has no direct access to Redis, PostgreSQL, MariaDB or telephony interfaces.

## Unresolved decisions

| Review point | Evidence needed | First affected work |
| --- | --- | --- |
| Native capability and licensing | Installed VICIdial/Asterisk revisions, authorized read interface, license inventory, and a named specialist | M04-T01 and subsequent provider-backed work |
| Consent and privacy | Applicable jurisdiction, authoritative policy, evidence requirements and retention periods | M06-T03/T04 and consumers of eligibility or restricted media |
| Media ownership | Approved storage, access-grant mechanism and retention authority | M15-T01/T02 |
| Operational sizing | Deployment topology, workload and recovery objectives, and accepted monitoring thresholds | M16–M20 sizing and release work |
| Delivery authority | Named ticket owners, reviewers, team capacity and release authority | Sprint scheduling, ticket sign-off and M20 release |

Fixture-backed contracts support local development while decisions remain open. Production activation, external publishing and deployment require separate authorization.
