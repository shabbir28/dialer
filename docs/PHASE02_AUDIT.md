# Contact center product and interface audit

3 December 2026. This review covers the existing Windows development application and its isolated PostgreSQL test profile. The [VICIdial parity matrix](VICIDIAL_FEATURE_PARITY.md) maps the native product to all 20 local modules. The [screenshot gallery](../.local/phase02/index.html) pairs the earlier UI with the corrected desktop and mobile screens.

## Screen inventory

Each row identifies the actual scope of the destination. The route sweep signed in to Laravel and opened every administrator destination in native Chrome. Operations listed here describe the workflows available on that page. The verification section identifies which workflows were exercised end to end.

| Destination | Route | Workflow and data boundary |
|---|---|---|
| Sign in | `/sign-in` | Standalone authentication with email and password validation, visibility toggle, CSRF and session error feedback. |
| Dashboard | `/admin` | Organization totals, latest observed agent states, seven UTC call days, campaign publication, inbound records, outbound rehearsals, alerts and service health. |
| Users and roles | `/admin/identity/users` | Account status, roles, session revocation and deactivation through the identity API. |
| My access | `/admin/access` | Authenticated account and effective platform permissions. |
| Organizations | `/admin/organizations` | Membership directory and organization administration. |
| Organization structure | `/admin/organization-structure` | Branches, teams, membership roles and versioned organization settings. |
| Agent registry | `/admin/agents` | Agent mappings and synthetic observed state transitions. |
| Campaigns | `/admin/campaigns` | Register, version drafts, publication state and synthetic provider comparisons. |
| Leads and lists | `/admin/leads` | Custom fields, lead records, CSV preview/apply and quarantine. |
| Compliance | `/admin/compliance` | Consent, DNC suppression and scoped retention review. |
| Call history | `/admin/call-history` | Correlated synthetic calls, legs and ordered events. |
| Inbound and IVR | `/admin/inbound` | Entry DIDs, queue inventory, draft approval, flow graphs and observed queue history. |
| Carrier inventory | `/admin/carriers` | Server, SIP endpoint and carrier metadata, version review and simulated comparison. |
| Routing policies | `/admin/routing` | Policy versions and deterministic previews. |
| Dialing simulations | `/admin/dialing` | Eligibility checks and stored rehearsal outcomes. |
| Callbacks | `/admin/callbacks` | Scoped callback request and cancellation with eligible contact choices. |
| Dispositions | `/admin/dispositions` | Outcome categories, recorded outcomes and opt-out effects. |
| Recordings and QA | `/admin/recordings` | Sample metadata, scoped playback grants, QA templates and evaluations. |
| Live monitoring | `/admin/monitoring` | Snapshot, provider freshness and private subscriptions. Source observations are synthetic. |
| Reports | `/admin/reports` | Dated aggregate charts with labeled counts, tabular detail, range selection and authorized exports. |
| Billing and rates | `/admin/billing` | Rate versions, charges by currency and reconciliation of synthetic usage. |
| Integrations | `/admin/integrations` | Scoped client credentials, synthetic deliveries and field mapping previews. |
| Provider observations | `/admin/provider` | Read-only adapter observations and capability data from the fixture provider. |
| Audit trail | `/admin/identity/audit` | Searchable redacted administrative events. |
| System administration | `/admin/system` | Private service checks, alert indicators and operational thresholds. |
| System health | `/admin/foundation`, `/foundation` | Explicit choice of in-memory fixture responses or actual loopback probes. |
| Script preview | `/admin/scripts` | Training example shared with the agent station. There is no native script editor. |
| Agent station | `/agent` | Synthetic assignment, script, status, temporary notes, call-state and disposition rehearsal. |
| Supervisor console | `/supervisor` | Separate supervision layout, organization selection and authorized monitoring. |
| Supervisor reports | `/supervisor/reports` | The existing scoped reporting API in the supervision layout. |
| Permitted modules | `/tools` | Directory for an operator or auditor to reach additional modules allowed by their permissions. |
| Offline lab | `/lab` | In-memory chart, table and foundation fixture exercises. |

## Changes and verification

- Protected entry routes resolve the session before rendering administrative navigation. Sign-in and sign-out use Laravel Sanctum. The browser exercised both operator and auditor landings, checked an account with no membership and verified that the user management link was absent.
- A failed organization directory read now has a distinct error state and retry action. An isolated browser context delayed the membership read, interrupted it, retried it and observed the authorized agent registry. QA template failures also support retry.
- Callback and recording selectors now follow the paginated directory to its end. A complete directory supplies the options for leads, calls, templates and evaluations. No additional operations or migrations were required.
- The route sweep covers 29 protected screens at 1920, 1440, 1280, 1024, 768 and 390 px. Login was captured independently at 1440 and 390 px. The report chart now labels dates and counts. Mobile station selectors fit long organization names.
- Chrome drove account creation, editing, role change, revocation, deactivation, audit search and logout. Separate flows exercised campaign and carrier drafts, rate versions, usage reconciliation, credential issue/revoke, synthetic delivery, CRM mapping preview, agent exercise reset and private Reverb disconnect/recovery.
- The suite exercises shared table search, empty results, column visibility, sorting, available filters and pagination, mobile navigation, keyboard search and theme persistence. The [route result](../.local/phase02/after/authenticated-routes.json) records the actual requests and responsive checks. Expected guest 401s and degraded readiness are accounted for in the harness. Visual inspection covered desktop and mobile screenshots.
- PHPUnit passed 73 tests with 220 assertions. The separate PostgreSQL integration suite passed 37 tests with 1,196 assertions, including actual success responses for all 136 auth/domain operations and 375 schema-validated responses. The health, readiness and raw specification operations were exercised against the local HTTP server.
- Native PHP lint passed on 187 files. Route registration and OpenAPI matched on 139 operations across 91 paths, including 78 CSRF-protected writes. Four shared contract tests and 14 frontend tests passed. TypeScript and the production build passed. The database postflight verified the 19 migrations and 47 public tables on development and test profiles.

The final Chrome run validated **206 local HTTP responses across 62 operation/status combinations**, with zero contract failures, unexpected browser errors or external HTTP requests. On 15 destinations it opened and closed 13 management dialogs and checked two prerequisite messages. The empty callback and disposition registers prompted for an authorized lead before enabling entry. [Dialog results](../.local/phase02/after/dialog-checks.json) · [Browser results](../.local/phase02/after/authenticated-routes.json)

## Evidence and limits

The existing browser harness provisions short-lived synthetic accounts in the restricted test database and removes its own records. Screenshots show those accounts and synthetic records. The before capture produced 50 comparable screenshots of the 25 original destinations. Its response observer lost one body during a navigation. The corrected harness waits for outstanding reads and validates the response bodies before moving on. Newly introduced layouts have after images only.

Browser coverage is representative of real UI workflows. The Laravel tests provide broader write, negative-case and organization-isolation coverage than clicking the UI alone. The training script and agent assignment are illustrative. Notes and dispositions in the agent station last for that exercise. The administrative disposition register is persistent. Actual call origination, native agent login, SIP provisioning, production data, and native VICIdial writeback were outside this review.

Degraded readiness is expected until an approved Redis service is verified. Approved native version/license inventory, jurisdictional retention rules, private media and external delivery arrangements, hosted CI, linked review and formal release approval remain open. See the [project status](PROJECT_STATUS.md) and [local run instructions](../README.md).
