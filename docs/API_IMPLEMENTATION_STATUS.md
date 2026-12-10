# API implementation status

`POST /api/v1/organizations/{organization}/campaigns` accepts an optional `parent_id` to create a group of a live top-level campaign in the same organization, and campaign records return `parent_id`. `GET /campaign-assignments` lists which members are assigned to which campaigns, limited to campaigns the caller can see. `PUT /campaign-assignments/{user}` replaces one member's campaigns with an audited, CSRF-protected write. A member sees only assigned campaigns and the groups of an assigned campaign, and others respond as not found; Super Admin is not restricted. [Campaign assignments contract](../backend/resources/openapi/modules/campaign-assignments.json) · [Campaign contract](../backend/resources/openapi/modules/configuration-review.json)

Super Admin reads and replaces the site-wide IP policy using GET and PUT on `/api/v1/security/ip-allowlist`. Updates require CSRF, the current revision and an allowed current IP when enabling the policy. Network denial returns HTTP 403 with `ip_not_allowed`. [Security contract](../backend/resources/openapi/modules/security.json)

At wrap-up, `GET /api/v1/organizations/{organization}/softphone/dispositions` returns a clean `label` and a separate nullable `campaign_name` in menu order. Super Admin receives global and campaign-specific choices for the current workspace. Other members receive eligible global choices, subject to agent group permissions. `POST /softphone/calls` accepts an optional `disposition_id`. Call history preserves the original label. [Softphone contract](../backend/resources/openapi/modules/softphone.json)

Super Admin can list workspace lines through `GET /softphone/extensions` and select a persistent personal line with `PUT /softphone/extension`. Other roles retain their assignment rules. The call list accepts an optional UTC date window. The overview returns permission-scoped published campaign, inbound observation and outbound simulation totals. [Softphone](../backend/resources/openapi/modules/softphone.json) · [Overview](../backend/resources/openapi/modules/overview.json)

Under the workspace softphone resource, `PUT /extension` checks the previous assignment and changes the signed-in manager’s line in one transaction. `PUT /presence` sets the member’s availability, and `GET /extension` includes its current state. `POST /dial` accepts an optional expected extension and rejects a changed line or paused membership before dispatch. [OpenAPI](../backend/resources/openapi/modules/softphone.json) · [Local verification](PROJECT_STATUS.md#softphone-extension-selection-and-availability--8-december-2026)

Softphone rehearsal history accepts RFC 3339 timestamps with an explicit zone, stores them at whole-second precision and returns them in UTC. Duration is an integer number of seconds. Uncompleted calls use zero duration and a null transfer destination. [Softphone contract](../backend/resources/openapi/modules/softphone.json) · [Integration tests](../backend/tests/Integration/SoftphoneCallTest.php)

The platform role directory lists custom Softphone roles and limits role creation to Super Admin. Creating a custom-role user requires workspace authorization and an explicit organization ID. The role code and display name are returned by the identity APIs. Restricted Settings catalogs require the additional Settings permission, with a separate read-only reference endpoint for campaign and lead workflows. [Identity contract](../backend/resources/openapi/modules/identity.json) · [Configuration contract](../backend/resources/openapi/modules/configuration-catalog.json)

The session report query at `POST /api/v1/organizations/{organization}/reports/operations` returns scoped columns, result pages, totals and applicable filter options for nine historical reports. It requires both `reports.read` and the source permission in the selected organization. The PostgreSQL suite passed 71 tests with 3,096 assertions and validated 1,031 responses against 213 operations. The route security check covered all 216 operations. [Report contract](../backend/resources/openapi/modules/reports.json) · [Historical report comparison](MORPHEUS_HISTORICAL_REPORTS.md)

The scoped monitoring report reads recent agent and call states, sampled concurrency and permitted mapped campaign counters. Auto mode can use labeled local fixtures when there are no recent workspace observations. [Monitoring contract](../backend/resources/openapi/modules/monitoring.json) · [Report walkthrough](REPORT_WORKFLOWS.md)

Conference creation and updates accept an optional write-only `access` object for guest and host PIN changes. Conference responses include boolean configuration flags. The same version check covers room settings and PIN changes, and closed rooms are excluded from the inbound destination picker. [Configuration contract](../backend/resources/openapi/modules/configuration-catalog.json)

The session Inbound workspace can preview and import up to 250 numbers, normalize repeated entries and leave new DIDs as drafts. The destination register offers an opt-in settings projection. Settings updates can save the destination name with its expected revision. Scoped external queue operations retain their existing request contract. [Inbound contract](../backend/resources/openapi/modules/inbound.json) · [Settings contract](../backend/resources/openapi/modules/resource-settings.json)

Session carrier-asset POST and PATCH can save the inventory record and its local profile in one transaction. PATCH requires the expected profile version when a profile is supplied. The existing configuration operations validate caller ID CSV pools and restrict Remote Agent destination selectors to available records in the actor's organization. [Carrier inventory contract](../backend/resources/openapi/modules/configuration-review.json) · [Configuration catalog contract](../backend/resources/openapi/modules/configuration-catalog.json)

The lead search request accepts a workspace projection for operator results. The single-lead read includes contact and custom data, along with permission-dependent linked calls, consent and save history. The organization Hopper is read-only and derives its entries from mapped synthetic campaigns. [Lead search and Hopper](../backend/resources/openapi/modules/lead-search.json) · [Lead profile](../backend/resources/openapi/modules/leads.json)

The session campaign index includes current and working configuration summaries. PATCH on a campaign can save metadata and a new configuration revision atomically when the client supplies the expected revision. Comparison responses expose a timestamped synthetic operations snapshot for mapped campaigns with monitoring permission. Hopper subjects also require lead-read permission. Grant-specific external campaign listing retains its existing response. [Campaign contract](../backend/resources/openapi/modules/configuration-review.json)

Do Not Call and Blacklist accept audited removals of explicit entries reviewed by the client. Do Not Call also exposes a paginated removal log. The archive flag on lead list requests is optional and restricted to authenticated workspace routes. List settings PUT can save the list name with its revision. [Compliance contract](../backend/resources/openapi/modules/compliance.json) · [List contract](../backend/resources/openapi/modules/leads.json)

The contact center interface correction reuses the existing Laravel operations and schema. The admin dashboard reads organization overview, campaign publication, inbound history and outbound simulation totals. The agent training exercise has no provider write interface. See the [product audit](PHASE02_AUDIT.md) for route, response and browser evidence.

The local Laravel router registers **316 operations across 214 paths** under `/api/v1`. The counts exclude Laravel's implicit HEAD handling. [Published OpenAPI 3.1 specification](../backend/resources/openapi/v1.json)

| Contract source | API scope | Paths | Operations |
|---|---|---:|---:|
| [foundation.json](../backend/resources/openapi/foundation.json) | Public probes and raw contract | 3 | 3 |
| [security.json](../backend/resources/openapi/modules/security.json) | Site-wide IP allowlist | 1 | 2 |
| [access-roles.json](../backend/resources/openapi/modules/access-roles.json) | Organization role definitions and scoped assignments | 2 | 4 |
| [resource-settings.json](../backend/resources/openapi/modules/resource-settings.json) | Versioned lead-list, queue and DID preferences | 2 | 4 |
| [agent-portal.json](../backend/resources/openapi/modules/agent-portal.json) | Agent portal access and workspace | 3 | 3 |
| [disposition-activity.json](../backend/resources/openapi/modules/disposition-activity.json) | Call disposition activity and export | 2 | 2 |
| [agents.json](../backend/resources/openapi/modules/agents.json) | Agent registry and replay | 4 | 7 |
| [softphone.json](../backend/resources/openapi/modules/softphone.json) | Workspace line selection, availability, browser registration, dial, wrap-up choices and private history | 16 | 19 |
| [billing-integrations.json](../backend/resources/openapi/modules/billing-integrations.json) | Immutable rates, usage, API clients, signed receipts and CRM mappings | 11 | 17 |
| [Key operation contracts](../tests/compose-key-operations.mjs) | Organization-scoped resource access, simulated call actions and event configuration | 73 | 108 |
| [callbacks.json](../backend/resources/openapi/modules/callbacks.json) | Callbacks, dispositions and opt-outs | 4 | 7 |
| [calls.json](../backend/resources/openapi/modules/calls.json) | Call observations and timelines | 3 | 3 |
| [compliance.json](../backend/resources/openapi/modules/compliance.json) | Consent, suppression and blacklist intake, audited removals, eligibility and retention review | 9 | 11 |
| [configuration-review.json](../backend/resources/openapi/modules/configuration-review.json) | Campaign and carrier registries, extension CSV import, desired versions and approval | 13 | 19 |
| [configuration-catalog.json](../backend/resources/openapi/modules/configuration-catalog.json) | Typed organization configuration and read-only operational references | 3 | 5 |
| [local-media.json](../backend/resources/openapi/modules/local-media.json) | Local audio clips and ordered soundboard assignments | 2 | 4 |
| [lead-search.json](../backend/resources/openapi/modules/lead-search.json) | Private lead search and organization-wide synthetic hopper read | 2 | 3 |
| [lead-filter-preview.json](../backend/resources/openapi/modules/lead-filter-preview.json) | Tenant-scoped count for local lead filter drafts | 1 | 1 |
| [dialing.json](../backend/resources/openapi/modules/dialing.json) | Mode inventory and simulation results | 2 | 3 |
| [identity.json](../backend/resources/openapi/modules/identity.json) | CSRF, sessions, user administration, custom platform roles and audit | 10 | 14 |
| [inbound.json](../backend/resources/openapi/modules/inbound.json) | Destination registry, number import, route target directory, queue observations and IVR graphs | 8 | 11 |
| [leads.json](../backend/resources/openapi/modules/leads.json) | Lists, lead metadata, individual details, CSV import and provider comparison | 6 | 11 |
| [monitoring.json](../backend/resources/openapi/modules/monitoring.json) | Realtime report, scoped snapshots and private channel authorization | 3 | 3 |
| [organizations.json](../backend/resources/openapi/modules/organizations.json) | Organizations, branches, teams, settings and membership | 11 | 24 |
| [overview.json](../backend/resources/openapi/modules/overview.json) | Organization dashboard aggregates and alerts | 1 | 1 |
| [provider.json](../backend/resources/openapi/modules/provider.json) | Capability inventory and normalized fixture reads | 1 | 1 |
| [recordings.json](../backend/resources/openapi/modules/recordings.json) | Metadata, expiring playback grants and QA | 5 | 8 |
| [reports.json](../backend/resources/openapi/modules/reports.json) | Daily metrics, agent time, scoped historical reports, synthetic report replay and private aggregate exports | 6 | 7 |
| [routing.json](../backend/resources/openapi/modules/routing.json) | Policy drafts and route previews | 3 | 6 |
| [telephony-preview.json](../backend/resources/openapi/modules/telephony-preview.json) | Organization-scoped trunk rehearsal and channel, peer and OpenSIPS routing simulation | 2 | 2 |
| [system.json](../backend/resources/openapi/modules/system.json) | Private metrics, alerts and settings | 2 | 3 |

## Authentication and observed behavior

Seven public operations cover liveness, readiness, raw OpenAPI, CSRF bootstrap, login and the two voice demo operations. Browser administration uses 200 cookie-protected operations. The 109 key-authenticated operations include the legacy organization summary and 108 scoped operations under `/api/v1/call-control`. For the call-control operations, send the key in `X-API-Key` or as an `Authorization: Bearer` credential. Each operation declares its required grant in OpenAPI. The authenticated key determines the organization. The route security check compares Laravel middleware, published grants and authentication requirements.

Authorization is enforced on the server at both platform and resource scope. Mutations validate input and write redacted activity records. Session and bearer credential responses are private. Monitoring requires private channel authorization and a fresh scoped snapshot. Native carrier, routing and calls remain simulated. See the [security verification record](SECURITY_VERIFICATION.md).

## Reproduce verification

From the repository root with the approved PHP on PATH:

```powershell
node tests/compose-openapi.mjs --write
node tests/validate-openapi.mjs
$catalog = Join-Path $env:TEMP ('dialer-routes-' + [guid]::NewGuid() + '.json')
php backend/artisan route:list --json > $catalog
node tests/verify-route-contract.mjs $catalog
node tests/verify-route-security.mjs
npm.cmd --prefix tests run test:http -- http://127.0.0.1:8000 503
npm.cmd --prefix frontend run test:routes-browser
```

For database-backed response validation, install the test package lock, select the isolated testing profile and run the following from `backend`. The validator compares actual Laravel responses to their documented operation and status through an in-memory pipe, and reports aggregate coverage and any unobserved route templates. It does not save response bodies or credentials.

```powershell
$env:DIALER_VERIFY_OPENAPI = '1'
try { php vendor/bin/phpunit tests/Integration } finally { Remove-Item Env:\DIALER_VERIFY_OPENAPI }
```

The isolated PostgreSQL integration suite validated 985 responses and observed success on 211 operations. The running application served the matching OpenAPI artifact. The earlier loopback check returned 200 for liveness and 503 for dependency readiness. Readiness returns 200 once its PostgreSQL and Redis checks succeed together. [Verification report](PROJECT_STATUS.md#inbound-numbers-workflow--4-december-2026)
