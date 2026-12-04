# VICIdial feature parity and product boundaries

The upstream project describes separate agent and management interfaces. Its commercial site describes blended traffic and inbound distribution. Its screenshot gallery distinguishes the dashboard, agent/call reporting, administrative change log, campaigns, forms and the agent screen. These are the reference points for the local product. They do not establish the capabilities, version or licensing of any installed native environment. [Project feature catalog](https://vicidial.org/vicidial.php) · [Software overview](https://vicidial.com/open-source/) · [Official interface gallery](https://www.vicidial.com/vicidial-screenshots/)

## Mapping to the current application

API entries below abbreviate registered route families. Tenant resources are under `/api/v1/organizations/{organization}`. Exact methods, paths and contracts are in the [API register](API_IMPLEMENTATION_STATUS.md). The screen column names the local operator destination.

| Native feature or product area | Module | Existing API family | Local screen | Local status and gap | Native/specialist requirement |
|---|---|---|---|---|---|
| Platform availability | M01 | health, ready | System health | Local process and dependency probes. Native dialer availability unknown. | Redis and native operators |
| User login, access levels, admin change log | M02 | auth, identity/users, identity/audit | Sign in, users, audit | Working Sanctum login, RBAC and audit. Native user levels and campaign ACLs unmapped. | Identity mapping review |
| User groups, agent teams and shifts | M03 | organizations, branches, teams, memberships, settings | User groups and organization structure | Local memberships, teams and settings. Native shift enforcement absent. | Group and shift mapping |
| Asterisk and dialer interface | M04 | provider | Provider inventory | Synthetic read contract. Installed revision and supported interfaces unknown. | Authorized native inventory |
| Agent sessions and pause states | M05 | agents, agent simulations | Agents, agent console | Scoped registry and simulated states. Browser training assignment is an example. No native seat login. | Agent session mapping |
| DNC lists and eligibility | M06 | compliance/consents, suppressions, eligibility | Compliance | Local consent and scoped suppression. No approved native sync or jurisdiction rules. | Privacy/legal and telephony owners |
| Lists, lead fields and imports | M07 | lead-lists, records, imports | Lists and leads | Local lists, custom fields, import preview and quarantine. No native list loading or recycling. | Approved list synchronization |
| Campaign settings and scripts | M08 | campaigns and versions | Campaigns, scripts and forms | Local desired configuration and approval. Script rehearsal is illustrative. No native script editor, hotkeys or campaign activation. | Native configuration and content review |
| Call logs, legs and statuses | M09 | calls, call detail, fixture-replays | Call history | Synthetic correlated events and timelines. No live channel control or native CDR ingestion. | Source/time mapping |
| In-groups, DIDs, IVRs and queues | M10 | inbound/destinations, flows, history | Inbound and IVR | Local destination approval, menu validation and observed history. No active ACD, voicemail or load balancing. | Dialplan and ownership review |
| Phones and carrier trunks | M11 | carrier-assets, versions, comparison | Carrier inventory | Local metadata and approved versions. No device provisioning, registration or trunk activation. | Carrier specialist |
| Inbound routing and queue priorities | M12 | routing-policies, versions, simulations | Routing policy | Local drafts and previews. No running skills-based routing or queue reassignment. | Routing specialist |
| Preview, predictive and blended dialing | M13 | dialing simulations | Dialing simulations, agent preview | Local simulation. No scheduler, pacing engine, calls, transfers or conferencing. | Native capability inventory |
| Scheduled callbacks and call outcomes | M14 | callbacks, dispositions, disposition-categories | Callbacks, dispositions | Local records and atomic opt-out suppression. No native agent callback delivery. | Native disposition mapping |
| Recording and quality control | M15 | recordings, grants, evaluations, qa-templates | Quality control | Scoped sample playback and review. No live audio, native recording capture or approved media storage. | Media and legal owners |
| Real-time agent and call report | M16 | monitoring/snapshot, monitoring/subscriptions | Supervisor monitoring | Real private refresh transport with synthetic observations. No listen-in, barge or customer audio. | Native observation specialist |
| Historical reports and exports | M17 | reports/daily, reports/exports | Supervisor reports, dashboard | Scoped local aggregates and CSV. No sales ticker, forecasting or automated report delivery. | Metric mapping and Redis |
| Usage and carrier rates | M18 | billing/rates, billing/reconciliations, billing/summary | Billing and rates | Local reconciliation. This is a custom administrative extension. | Finance review for settlement |
| Web APIs and integrations | M19 | integrations and scoped summary | Integrations | Scoped tokens, mapping preview and synthetic delivery. No native agent-control API or external CRM delivery. | Per-integration authorization |
| System configuration and release | M20 | system/settings, system/metrics | System administration | Local health/settings/alerts and restore drill. No live switch provisioning, production deployment or native recovery evidence. | Operations and release owners |

## Native features without a local equivalent

The upstream catalog also covers inbound email, customer and internal chat, workforce time clock, multilingual interfaces, phone controls, alternate-number dialing, music on hold, audio soundboards, third-party conferencing, queue-position announcements and remote phone-only agents. These have no corresponding verified local API or working management screen. Native group shift rules, automated report scheduling, sales reporting, live recording and forecasting require separate requirements and validation before parity can be claimed. No production provider was consulted for this comparison.

| Additional native feature | Related module | Local API | Local screen | Current capability and missing behavior | Review required |
|---|---|---|---|---|---|
| Agent transfer, conference, manual dial and alternate numbers | M09, M13 | dialing/simulations | Agent station, dialing simulations | Call-state rehearsal. No live transfer, bridge or origination. | Telephony and compliance |
| Inbound email, customer chat and internal messaging | M10, M19 | None for messaging | None | No inbox, chat queue or agent message transport. | Channel owner and privacy |
| Time clock and shift enforcement | M03, M05 | None for attendance | Organization structure | Teams and membership only. No time clock. | Workforce and identity |
| Multilingual agent interface | M02, M05 | None for locale catalogs | Agent station | English training material. No translation inventory. | Content and accessibility |
| Music on hold, audio soundboards and queue announcements | M10, M15 | None for prompts or playback on a call | IVR flow drafts, recording metadata | Routing preview and calibration sample only. No native audio management. | Media and dialplan |
| Remote phone-only agent | M05, M11 | None for phone login | Agent registry, carrier inventory | Inventory and training. No phone-only login. | Endpoint and identity |
| Call listening, whisper and barge | M16 | monitoring/snapshot | Supervisor console | Read-only synthetic monitoring. No audio access or intervention. | Legal and telephony |
| Scheduled reports, sales ticker and forecasting | M17 | reports/daily, reports/exports | Operational reports | On-demand historical aggregates and export. No scheduling, sales feed or forecasting engine. | Reporting and data owners |
