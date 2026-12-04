# Custom VICIdial — MDTask backlog

## Scope and decisions

The 20 modules and 63 tickets describe a Laravel management API and an independent React/TypeScript client. PostgreSQL owns the application data. VICIdial retains its native MariaDB schema and Asterisk retains telephony execution. For M01, use the mock provider and isolated lab services. Later native reads require verified interfaces and authorization. Native writes and call control require separate authorized specialist review.

| Area | Adopted architecture |
| --- | --- |
| Backend | PHP, Laravel, Eloquent, PostgreSQL and Laravel migrations |
| Identity | Sanctum, organization-scoped RBAC and Laravel Policies |
| Asynchronous work | Laravel Queues, Redis cache, Laravel Reverb and Echo |
| Client | React, TypeScript, Vite and Tailwind CSS |
| Contracts and tests | Versioned REST, OpenAPI and PHPUnit or Pest |
| Operating environment | Native Windows development. Future deployments target Ubuntu, Nginx and PHP-FPM. |

Work through the active tickets in `mdtasks/`. The extracted `dialer-mdtasks/` documents mirror this revision and the original ZIP preserves the supplied baseline. Follow the [project instructions](../AGENTS.md) and [module dependency register](../docs/architecture/MODULE_DEPENDENCIES.md).

The [revision report](../docs/ARCHITECTURE_REVISION.md) maps the original backlog to these decisions. The [M01 console](../frontend/README.md) supports independent fixture playback and the real loopback Laravel probes. The [completion report](../docs/PROJECT_STATUS.md) records the remaining gates.

## Ticket workflow

Use TODO (not started), IN_PROGRESS, LOCALLY_VERIFIED, SIMULATED, BLOCKED, REVIEW and DONE (completed). Record simulation and outstanding external evidence explicitly. Each ticket started TODO in the supplied backlog. Assign owners during sprint planning. Record the PR, test evidence, applicable API/schema changes and review sign-off before DONE. Check [project status](../docs/PROJECT_STATUS.md) for module verification and pending release gates. The owner authorized continued local module work independently of deferred release evidence.

Keep Laravel controllers, services, repositories, DTOs and tests organized by module. Keep business logic in injected services. Enforce organization scope, audit and explicit data ownership across modules, and verify each native capability before relying on it.

## Module index

| Module | Dependencies | Tickets | File |
|---|---|---:|---|
| M01 Foundation | None | 3 | [M01-foundation.md](M01-foundation.md) |
| M02 Identity and access | 01 | 3 | [M02-identity-and-access.md](M02-identity-and-access.md) |
| M03 Organizations and teams | 02 | 3 | [M03-organizations-and-teams.md](M03-organizations-and-teams.md) |
| M04 Provider adapter | 01,02 | 4 | [M04-provider-adapter.md](M04-provider-adapter.md) |
| M05 Agent management | 03,04 | 3 | [M05-agent-management.md](M05-agent-management.md) |
| M06 Compliance | 03,04 | 4 | [M06-compliance.md](M06-compliance.md) |
| M07 Lead and list management | 03,06 | 3 | [M07-lead-and-list-management.md](M07-lead-and-list-management.md) |
| M08 Campaign management | 05,06,07 | 3 | [M08-campaign-management.md](M08-campaign-management.md) |
| M09 Call domain | 04,05,06 | 3 | [M09-call-domain.md](M09-call-domain.md) |
| M10 Inbound and IVR | 04,06,09 | 3 | [M10-inbound-and-ivr.md](M10-inbound-and-ivr.md) |
| M11 SIP and carrier inventory | 04,06 | 3 | [M11-sip-and-carrier-inventory.md](M11-sip-and-carrier-inventory.md) |
| M12 Routing policy | 06,10,11 | 3 | [M12-routing-policy.md](M12-routing-policy.md) |
| M13 Dialing domain | 04,06,08,09 | 3 | [M13-dialing-domain.md](M13-dialing-domain.md) |
| M14 Callbacks and dispositions | 06,07,09 | 3 | [M14-callbacks-and-dispositions.md](M14-callbacks-and-dispositions.md) |
| M15 Recordings and QA | 02,09 | 3 | [M15-recordings-and-qa.md](M15-recordings-and-qa.md) |
| M16 Live monitoring | 04,05,09 | 3 | [M16-live-monitoring.md](M16-live-monitoring.md) |
| M17 Reporting and analytics | 09,14,15,16 | 3 | [M17-reporting-and-analytics.md](M17-reporting-and-analytics.md) |
| M18 Billing and rates | 09,11,17 | 3 | [M18-billing-and-rates.md](M18-billing-and-rates.md) |
| M19 Integrations | 02,06,07,09,16 | 3 | [M19-integrations.md](M19-integrations.md) |
| M20 System administration and release | 01,02,04,06,16,17,19 | 4 | [M20-system-administration-and-release.md](M20-system-administration-and-release.md) |

## Execution order

Start with M01 and its review, then M02 and M03/M04. Complete M05/M06 before dependent lead, campaign and call work. M10–M12 cover inbound metadata, infrastructure and routing. M13 covers dialing simulation. M14–M16 supply callback, recording and operational information for reporting. Deliver M17–M20 as their listed prerequisites clear. M06 gates each module that depends on compliance.

## Global blockers

Open questions include the installed VICIdial revision and its supported interfaces, licensing, deployment topology, jurisdiction and consent policy, workload targets, team capacity and release authority. Record the evidence and reviewing owner as each is resolved. Use synthetic source data while native contracts are unverified. Production calling, publishing and deployment require separate authorization.
