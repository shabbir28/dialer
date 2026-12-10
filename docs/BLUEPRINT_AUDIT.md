# Dialvora blueprint audit (2026-12-11)

Source: the "Complete VICIdial Replacement Blueprint" the owner pasted. It is a proposal, not a verified inventory. Each row below was checked against the repo by listing modules, routes and migrations; "Exists" means the code is present, not that it was exercised against live telephony.

| Blueprint area | Status | Evidence / gap |
|---|---|---|
| Hierarchy Platform > Organization > Branch > Team > Agent | Partly | Organizations, branches, teams and memberships exist. No Department level. |
| User levels 0-10 | Partly | Roles owner/manager/viewer plus permission strings and Policies. The VICIdial listing derives a level in the UI only. No stored level. |
| Granular permissions (view/create/edit/delete/export/assign/approve/monitor) | Mostly | Per-domain `*.read` / `*.manage` permissions. Export and approve are not separate everywhere. |
| Sidebar structure | Exists | Grouped sidebar plus the VICIdial-style admin frame. |
| Dashboard and filters | Exists | Overview with date range filters. |
| Campaign management and lifecycle | Exists | Campaign registry with versions, approval and publish. |
| Dialing modes | Partly | Manual, auto/predictive-style settings exist as mock/synthetic; production dialing is out of scope (AGENTS.md). |
| Agent panel / softphone | Exists | Softphone, notes panel, dispositions, transfers, call history with recordings. |
| Agent state machine | Exists | `AgentObservation` transitions (available, paused, connected, wrap_up, offline). Not verified against a live provider. |
| Scripts, audio library, soundboards | Exists | Configuration registers. |
| Lead management | Exists | Lists, import, DNC, custom fields, lead filters. Consent evidence is under M06. |
| Inbound queues and IVR | Exists | Queues, IVR, numbers. |
| Real-time monitoring | Exists | Monitoring module (observed data only). |
| Dispositions | Exists | Disposition codes with categories and flags. |
| Telephony management | Exists | Carriers, phones, servers, SIP inventory (mock/observed). |
| Reports | Exists | Reports module with exports. |
| QA | Partly | Templates, per-recording versioned evaluations and `qa.review` permission exist. Missing: category weights, separate critical-compliance flag, assigned / supervisor review / agent feedback workflow. |
| Security and compliance | Partly | See M02, M06 and the status file; 2FA not verified. |
| Shifts and workforce management | Missing | No tables or pages. |
| Advanced features (AI, omnichannel, white label) | Out of scope for now | After the core is stable. |

## Proposed order (one ticket at a time, per AGENTS.md)

1. QA: category weights and a critical-compliance flag that a good score cannot override.
2. QA workflow states: assigned, evaluated, supervisor reviewed, feedback sent.
3. Stored user level mapped to roles and permissions (no change to existing access).
4. Department level in the hierarchy.
5. Shifts and schedules.

Out of scope in this development scope: live calls, production telephony, provider writes (AGENTS.md).
