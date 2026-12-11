# Dialvora Software Mode: Gap Audit and Roadmap

Written for: the project owner. Date: 2026-12-11. Scope: Software Mode and the shared backend only; VICIdial Classic Mode is untouched. Everything is local; nothing was pushed, deployed or sent to telephony.

## How this audit was done, and its limits

Evidence is source code, routes (`php artisan route:list`, 339 operations), migrations (39), the configuration catalog (`backend/resources/configuration-catalog.json`), campaign options (`backend/resources/campaign-options.json`), the test files, and browser runs. A page that loads is **not** treated as proof of completeness.

- Status words: **complete** (UI + API + table + test found), **partial**, **missing** (no table, route or option found by search), **mock** (sample data or mock provider), **unverified** (code exists, no test or live run seen).
- Not done: I did not read all 50 page components line by line, and I ran no end-to-end flow with populated data (the lab holds 1 user and 3 calls). Rows marked "unverified" need that run. "Missing" means a search of `backend/app`, `routes`, `database/migrations`, `config` and the two resource JSON files found nothing.
- No completion percentage is given.

Corrections to the review you pasted, found in source:

| Claim | Source says |
| --- | --- |
| Branch management "not documented" | Exists: `app/Modules/Organizations/Branch.php`, routes `organizations/{org}/branches` (GET, POST, PATCH, DELETE), `OrganizationDirectoryTest` |
| Teams / user groups | Exist: `Team.php`, routes `teams`, page `/user-groups` |
| Campaign change history | Exists: draft, approve, publish and comparison routes under `campaigns/{record}/versions`, table `campaign_configuration_versions`, `CampaignPublishTest` |
| Login activity history | Exists in part: `identity_audit_events` and `GET identity/audit` (`Identity/AuditTrail.php`) |
| 8 hidden pages | There were 9 (also `/organization-structure`). All 9 are now in the sidebar (see section 3) |
| Sidebar groups in the user guide | The guide's table used page titles. Real groups are in `frontend/src/management-navigation.ts` (corrected in USER_GUIDE.md) |

## 1. Matrix (module level)

Columns: UI = frontend module; Backend = routes/controllers; DB = tables; Perm = permission or policy; Tests = test files. Priority P0 to P3 as defined in your prompt.

| Module | Feature | UI | Backend | DB | Perm | Tests | Status | Evidence | Pri |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Identity | Login, session, CSRF, logout | yes | `routes/identity.php` (auth/*) | users, sessions | Sanctum | IdentityHttpTest, SessionValidityTest | complete | login throttle `identity-login` | - |
| Identity | Login throttling response | - | `IdentityServiceProvider.php:56` | cache | - | none for the 6th attempt | **broken**: 6th attempt in a minute returns HTTP 500 instead of 429 (reproduced locally and on the public server) | cause not yet found | P0 |
| Identity | Users, roles, custom roles | /identity/users, /roles | `identity/users`, `identity/roles` | users, identity_platform_roles | identity.users.* | PlatformAccessTest, OrganizationRolesTest, UserDeleteTest | complete (functionality of granular actions unverified) | `PlatformRole.php`, `OrganizationRole.php` | - |
| Identity | Revoke sessions (admin) | yes | `POST identity/users/{user}/revoke-sessions` | sessions | identity.users.manage | partial | partial: no self-service "my sessions" list | - | P1 |
| Identity | Two-factor auth, password reset | none | none | none | - | none | **missing** (searches for totp, 2fa, mfa, password_reset, forgot: 0 files) | - | P0 |
| Identity | Login history | partial | `GET identity/audit` | identity_audit_events | audit read | IdentityHttpTest | partial: no per-user "last logins" view | `AuditTrail.php` | P2 |
| Organizations | Organizations, branches, teams, memberships | /organizations, /organization-structure, /user-groups | `organizations/*`, `branches`, `teams`, `memberships` | organizations, teams, memberships | organizations.* | OrganizationDirectoryTest | complete (hidden before; now in sidebar) | `app/Modules/Organizations` | - |
| Organizations | Departments, supervisor and team-leader hierarchy | none | none | none | - | none | **missing** (search for department/supervisor found only Branch and chat text) | - | P1 |
| Workforce | Shifts, time clock, user aliases | none | none | none | - | none | **missing** (0 files) | REPORTS_AUDIT.md: no clock-in/out tables | P1 |
| Security | IP allow-list | /security | `security/ip-allowlist`, `EnforceIpAccess` | ip_access_policies | system | IpAccessTest | complete | `SystemAdmin/IpAccess*.php` | - |
| Campaigns | Create, edit, archive, assign users | /campaigns | `routes/campaigns.php` | campaigns, campaign_assignments | campaigns.* | CampaignAccessTest | complete | - | - |
| Campaigns | Versioned config, approve, publish, comparison (change history) | yes | versions routes | campaign_configuration_versions, campaign_version_options | campaigns.manage | CampaignPublishTest | complete | `campaign-options.json` (12 groups) | - |
| Campaigns | Clone campaign | none | no route | - | - | none | **missing** | - | P2 |
| Campaigns | Scheduling and calling hours | option only | `enforce_hours` option; time-conditions kind | configuration_records | - | ConfigurationRegistryTest | partial: no per-campaign schedule or state call-time model | - | P1 |
| Campaigns | Lead recycle, list mix, auto-alt dial, presets, AC-CID, state call times | none | none | none | - | none | **missing** (no option keys, tables or routes; the Classic notices are accurate for the shared backend) | `campaign-options.json` has no recycl/retry/attempt/mix/preset/state keys | P1 |
| Campaigns | Dispositions, pause codes (campaign-scoped) | yes | catalog kinds with `campaign_id` | configuration_records, call_dispositions | callbacks/agents | DispositionActivityTest | complete | `configuration-catalog.json` | - |
| Leads | Lists, import review, search, filters, vendors | yes | `lead-lists` (16 routes), `lead-search`, `lead-filters` | lead_lists, lead_records, lead_import_reviews | leads.* | LeadTest, LeadBulkTest | complete | - | - |
| Compliance | Consent, suppression, DNC, blacklist, eligibility, retention review | /dnc, /blacklist, /compliance | `compliance/*` (11) | consent_records, contact_suppressions | compliance.* | ComplianceTest | complete (fail-closed eligibility tested) | `Compliance/` | - |
| Callbacks | Schedule, cancel | /callbacks | `callbacks` | requested_callbacks | callbacks.* | CallbackAndRecordingTest | complete | - | - |
| Telephony | Carriers, SIP profiles, caller-id sources, extension profiles | yes | `carrier-assets` (11) | carrier_assets, versions | carriers.* | TelephonyPlanTest | complete as configuration only | provider is mock | - |
| Telephony | Real Asterisk or provider calls, live inbound, CDR sync, failover, capacity | UI only | `Provider/AsteriskCallProvider.php` (read) | - | - | AsteriskCallProviderTest, ProviderReadTest | **mock**; no live verification by design | AGENTS.md: mock provider only | P0 (gate) |
| Inbound | Numbers, IVR, queues, conferences, voicemail, routing policies | yes | `inbound` (11), `routing-policies` (6) | inbound_destinations, flows, routing_* | inbound.*, routing.* | InboundFlowTest, RoutingAndDialingTest, NumberWebhookTest | complete as configuration; Routing page was hidden, now linked | - | - |
| Inbound | Music on hold library | none | `hold_music` setting and conference `alone_music` field only | audio-library kind exists | - | none | **missing** as a managed model (audio library could back it) | - | P2 |
| Dialing | Simulations | /dialing | `dialing` (3) | dialing_simulations | dialing.* | RoutingAndDialingTest | complete as simulation; was hidden, now linked | - | - |
| Agents | Registry, portal, softphone, extension, DIDs | yes | `agents` (7), `softphone` (21), `agent-portal` | agent tables, softphone_calls | agents.* | AgentRegistryTest, Softphone*Test | complete against mock | - | - |
| Recordings and QA | Metadata, grants, playback, templates, evaluations | /recordings | `recordings` (6), `qa-templates` (2) | recording_metadata, qa_templates, qa_evaluations, recording_access_grants | recordings.* | CallbackAndRecordingTest, QaScoreTest | partial: scoring with weights and critical rule is done; no workflow | `Recordings/QaScore.php` | see QA |
| QA workflow | Assignment queue, states, supervisor approval, agent acknowledgement, disputes, coaching notes, history | none | create evaluation only | none beyond evaluation row | - | none | **built (slice 3)** | `qa-reviews`, `qc-codes` endpoints; page `/qa-reviews` | done |
| Reports | 20 working VICIdial-style reports and 6 sidebar reports | yes | `reports/operations` | softphone_calls, call_records, agent_observation_events, identity_audit_events | agents.read / monitoring.read | VicidialReportsTest, ReportTest | complete for sources that exist; **23 links have no data source** | `docs/REPORTS_AUDIT.md` | P1 |
| Reports | Exports | yes | `reports/exports` | report_exports | reports.* | ReportTest | partial: CSV of the visible page only | REPORTS_AUDIT.md next item 5 | P2 |
| Reports | 17 rehearsal reports | yes | `reports/rehearsal` | none | - | ReportTest | **mock** (`mock-report-replay`) | `ReportRehearsal.php` | label kept |
| Monitoring | Real-time, snapshot, subscriptions | /monitoring | `monitoring/*` (4) | agent_observation_events | monitoring.read | MonitoringTest, MonitoringRealtimeTest | complete against mock/observations | - | - |
| System | Health metrics (database latency, failed jobs, worker heartbeat, thresholds), settings | /system, Server Health | `system/metrics`, `system/settings` | system_health_settings, system_worker_heartbeats, failed_jobs | system.* | SystemAdminTest | partial: no CPU, RAM, disk, Redis, uptime, channels | `SystemAdmin/SystemController.php` | P2 |
| Billing | Rates, reconciliation, summary | /billing | `billing/*` (5) | billing_rates, billing_reconciliations | billing.* | FinanceIntegrationTest | complete; was hidden, now linked | - | - |
| Integrations | Clients, subscriptions, deliveries, mappings, API keys | /integrations, /api-keys | `integrations/*` (11) | integration_*, personal_access_tokens | integrations.* | FinanceIntegrationTest | complete (webhooks exist as subscriptions) | - | - |
| Chat / AI | Assistant | /assistant | `chat` (7) | chat_* | - | ChatAssistantTest | complete | - | - |
| Enterprise | Notification centre, backup centre, feature flags, data-retention settings UI | none | none (retention review exists in Compliance) | none | - | none | **missing** (0 files for notification, backup, feature_flag) | - | P3 |

## 2. Configuration modules (Task 8)

| Item | In shared backend? | Recommendation |
| --- | --- | --- |
| User Aliases, State Call Times, QC Codes, Shifts | no | build when the matching workflow is built (aliases with workforce, state call times with campaign calling policy, QC codes with QA, shifts with workforce) |
| Music On Hold | no managed model | small model reusing `audio-library` |
| Status Groups, Queue Groups | no | build only if a report or routing rule needs them; queues exist as inbound configuration |
| Templates, Screen Labels, Screen Colors, Settings Containers | no | unnecessary for Software Mode (VICIdial screen-skin concepts); keep the Classic notice |
| CID Groups | partly: `caller-id-sources` has a `pool` field and `cid-apis` exist | treat as covered; confirm with a pool test |
| IP Lists | covered by the IP allow-list in Security | no new model |
| VM Message Groups, Extension Groups, Filter Phone Groups | no | defer (P3) |

## 3. Existing pages missing from navigation (done in this change)

Nine pages already existed and had permissions and tests. They were added to the nearest existing group in `frontend/src/management-navigation.ts`, with icons and tints, without creating any new page:

| Page | Sidebar group | Permission it needs |
| --- | --- | --- |
| Dialing | Campaigns | dialing.read |
| Compliance | Lists & DNC | compliance.read |
| Provider | Outbound | provider.read |
| Routing | Inbound | routing.read |
| Organizations | Access | organizations.read |
| Org Structure | Access | organizations.read |
| Billing | Administration (new group) | billing.read |
| Integrations | Administration | integrations.read |
| System | Administration | system.read |

The larger regrouping in your proposed sidebar (Workforce Management, Quality Assurance and similar groups) is a roadmap item, not done here, because those groups would be empty until their features exist.

Executed: frontend `tsc`, 43 tests, Vite build, browser smoke over all 59 sidebar links and 70 VICIdial items (no console errors, no HTTP 5xx). Not executed: opening each of the nine pages as a user with and without its permission (the sidebar hides a link when the permission is missing, by existing code).

## 4. Prioritised tickets with acceptance criteria

**P0**
1. *Login throttle returns 500.* Find the exception behind the 6th sign-in attempt per minute (`IdentityServiceProvider.php:56`, `ApiErrors.php`). Accept: the 6th attempt returns 429 `too_many_requests` with `Retry-After`; a PHPUnit test sends 7 attempts and asserts the codes; no raw error in the body.
2. *Two-factor authentication and password reset.* Accept: TOTP enrolment with recovery codes, enforced for the admin roles, reset flow with a single-use expiring token, audit events, no secrets in logs, tests for each failure path.
3. *Provider readiness gate.* Accept: a written, reviewed contract for the M04 provider boundary and a checklist for live enablement; nothing live is enabled without specialist and compliance sign-off.

**P1**
4. *QA workflow.* States (assigned, in review, submitted, approved, disputed, closed), assignment queue, evaluator permission, supervisor approval, agent acknowledgement and dispute, coaching notes, history. Accept: migration, policies, API in OpenAPI, tests for each transition and for forbidden transitions, weighted score and critical-failure rule unchanged.
5. *Workforce hierarchy and shifts.* Departments, supervisor and team-leader links, shifts, time clock and user aliases on top of the existing membership model. Accept: organization scope derived from membership, no change to role checks, tests for cross-organization isolation.
6. *Report data sources.* Time-clock tables first (unlocks 3 reports), then a transfer-events table (Fronter-Closer), then DID and IVR events on call records, then per-lead dial attempts. Accept: each report reads real rows, no placeholder numbers, metric definitions added to REPORT_METRICS.md.
7. *Campaign policy.* Clone, per-campaign schedule, state call times, lead recycle, list mix, presets. Accept: fail-closed eligibility and consent unchanged, covered by tests that a suppressed or out-of-hours lead is never eligible.

**P2**
8. *Server health collection.* Add a host metrics source (CPU, RAM, disk, uptime, Redis, channels); show "Not collected" until it exists. Accept: no invented values.
9. *Report exports.* Full-result CSV and Excel with permission checks, row cap and audit.
10. *Configuration models.* Music on hold, QC codes, queue groups as needed by tickets 4 and 6.
11. *Populated fixtures and responsive layout tests.* Accept: a seed that creates synthetic campaigns, lists and calls; mobile screenshots of every sidebar page.
12. *Clone and campaign comparison UI polish; self-service session list; per-user login history.*

**P3**
13. Notification centre, backup and recovery centre, feature flags, retention settings UI, custom report builder, scheduled reports.

## 5. Production readiness (Task 10)

| Item | State |
| --- | --- |
| Mock provider boundary | in place; `EnvironmentGuardTest` and `AsteriskCallProviderTest` exist; live use disabled by design |
| Redis-specific tests | not executed (lab uses the local services; release gate) |
| Populated-data testing | not executed (lab holds 1 user, 3 calls) |
| Mobile and responsive | not executed |
| Security tests | route security check passes (339 operations); no penetration or load test |
| Load and concurrency | not executed |
| Hosted CI | workflow authored (`.github/workflows/foundation.yml`, Windows frontend and contract job); no hosted run seen |
| Release gates and linked PRs | open |
| Pending migration | `2026_12_11_000200_add_weights_and_critical_to_qa_templates` not yet applied on the live server |
| Deployment | none; 13 local commits unpushed before this one (14 with it) |

## 6. Recommended final sidebar

Keep the existing links. Add groups only when their features exist: Workforce (after ticket 5), Quality Assurance (after ticket 4), Administration (created now with Billing, Integrations, System). Reports stay one group; the missing reports appear only when their data source exists.

## 7. Awaiting your approval

Nothing in sections 4 and 5 has been implemented except the navigation change in section 3. Say which ticket to start; the suggested order is 1, 4, 5, 6.
