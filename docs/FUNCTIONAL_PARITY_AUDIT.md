# Dialvora Functional Parity Audit (against the VICIdial reference)

Written for: the project owner. Date: 2026-12-11. Local only; nothing pushed, deployed or sent to telephony. Companion to [SOFTWARE_MODE_AUDIT.md](SOFTWARE_MODE_AUDIT.md) (matrix, tickets) and [REPORTS_AUDIT.md](REPORTS_AUDIT.md); this file adds the **consumer test** and the VICIdial-mode gaps.

## 1. The test used

A setting counts as **complete** only if some code acts on it. A saved field with no consumer is **configuration only**. Campaign options were measured mechanically, then the result was checked by hand.

Method: every key in `backend/resources/campaign-options.json` (121 keys in 12 groups) was searched as a quoted string in all of `backend/app/**/*.php`, excluding the option catalog itself. Limits: a static search cannot see a key read through a computed name; I looked for that (`permit_`, `notice_` and similar prefix concatenation) and found none. Options are stored as one JSON blob per campaign version (`campaign_version_options.options`, written in `ConfigurationReview/RegistryController.php:240`). The frontend references (`CampaignEditor.tsx`, `CampaignWorkspace.tsx`) are the edit form and workspace, not behavior.

## 2. Result: campaign settings

| Group | Keys | Keys with any backend consumer |
| --- | --- | --- |
| General | 36 | 3 |
| Trunks and caller ID | 10 | 5 |
| Answering machines | 1 | 0 |
| Recording and audio | 10 | 1 |
| Compliance | 4 | 0 |
| Transfers | 6 | 0 |
| Assignments | 4 | 2 |
| Advanced | 27 | 0 |
| Preview | 3 | 0 |
| Blended | 1 | 0 |
| Press-1 | 3 | 0 |
| Pacing | 16 | 2 |
| **Total** | **121** | **13** |

The 13 consumers are mostly the real-time view (`Monitoring/MonitoringRealtime.php`: dial mode, requested status, trunks, ring time, dial level, abandon wait) and `RoutingPolicy/CampaignRoutePreference.php`.

**Classification: the campaign module is CONFIGURATION ONLY for about 108 of 121 settings.** Versioning, approval, publish and comparison work (`CampaignPublishTest`), but publishing a version changes what is stored, not what a call or an agent does. That is expected while the provider is a mock and no dialer engine exists, but it must not be described as parity. Examples with no consumer found:

- Compliance: `require_consent`, `enforce_hours`, `approved_manual_only` (consent and calling hours are enforced by the separate Compliance module through `compliance/eligibility`, not by these campaign options).
- Agent permissions: all `permit_*` (manual, transfer, three-way, pause, search, skip, callback, hangup, record, hold, DTMF and others).
- Dialing: `hopper_target`, `hopper_refill`, `lead_order`, `dial_multiplier`, `abandon_ceiling`, `dial_spacing`, `wrap_limit`, `safe_harbour`.
- Press-1, preview, blended, answering-machine, transfer buttons, whisper, beep and mute settings.

Required before any of these is called complete: a named consumer (policy, service or event handler), a test that changes the value and observes a different outcome, and, for compliance keys, a test that the setting can never weaken the Compliance module's fail-closed result.

## 2a. First consumers added (2026-12-11, slice 1)

`backend/app/Modules/Campaigns/CampaignPolicy.php` now applies published campaign options to the people assigned to the campaign. Rules: only assigned campaigns count; Super Admin and unassigned members are not restricted (existing organizations behave as before); with several campaigns the most restrictive value wins; options only remove abilities and never bypass Compliance; `enforce_hours` fails closed (missing or unreadable time condition counts as closed).

| Option | Now acts on |
| --- | --- |
| `permit_manual`, `allow_manual` (false) | removes `manual_dial` from the agent's dialer permissions (`AgentDialerPolicy::state`), so manual dial, Active mode and the agent portal refuse it with 403 |
| `permit_transfer`, `permit_quick_transfer` | removes `transfer` |
| `permit_pause` | removes `pause` |
| `permit_hangup` | removes `hangup` |
| `permit_callback` | removes `callback_disposition` |
| `permit_threeway`, `permit_conference`, `permit_join` | removes `threeway` (warm transfer start and merge, 403) |
| `permit_record` | removes `record` (pause and resume recording, 403) |
| `permit_transfer` now also guards `queue-transfer` and `transfer` | the queue and blind transfer endpoints refused it before only in the UI |
| `enforce_hours` + `time_condition` | outside the time condition (weekly, holiday and custom rules, time zone aware) manual dialing and Active mode are refused |
| `approved_manual_only` | `SoftphoneDialController` refuses (403) a manual dial whose number is not eligible, instead of simulating it |

Also fixed: `SoftphoneDialController` never checked the `manual_dial` permission, so a group that had manual dial switched off could still start a call through that endpoint. It now calls `authorize($state, 'manual_dial')`.

Deliberately not consumed: `require_consent`. Consent for Active mode is already mandatory (`SoftphoneAutoLead`) and a campaign toggle must not be able to switch it off. It stays enforced regardless of the option.

Still **configuration only**: `permit_pause_code`, `permit_search`, `permit_modify`, `permit_skip`, `permit_voicemail`, `permit_park`, `permit_hold`, `permit_dtmf` (the platform has no agent-facing endpoint for them yet: hold, DTMF and park happen in the browser phone, and there is no lead search, edit or skip endpoint for agents), and all dialing, hopper, pacing, press-1, preview and blended settings. Consumers with a backend reference: 13 before, 23 of 121 now (counting the options above).

Executed: new `CampaignPolicyTest` (6 tests), a new softphone dial test (assigned member: unchanged when unassigned, refused with approved-numbers-only, refused with manual dial denied, allowed again when the options relax), PHPUnit 130, integration suite (see PROJECT_STATUS.md). Not executed: a real call; the provider is the mock.

## 2b. Time clock and shifts (2026-12-11, slice 2)

New: tables `shifts` and `time_clock_entries` (migration `2026_12_11_000300`; one open clock-in per member enforced by a partial unique index; clock-out cannot precede clock-in), module `app/Modules/TimeClock`, routes `organizations/{org}/time-clock` (show, entries, clock-in, clock-out; self only) and `organizations/{org}/shifts` (list, create, change, archive; `agents.read`/`agents.manage`), four reports (`timeclock`, `timeclock-detail`, `timeclock-status`, `group-hourly`) on the existing report engine, and a Time Clock page in Software mode that VICIdial mode reuses (Admin > Shifts, Users > Time Sheet, the Time Clock Reports, User Group Hourly Report). One backend serves both modes.

What a shift does: it records expected hours for user groups. It is **configuration only** and does not block sign-in or compare against clock-ins yet (shift enforcement is not built, on purpose, so nobody is locked out by a data error). Clock-in is manual; there is no automatic clock on login and no break tracking.

Executed: `TimeClockTest` (4 tests: personal and exclusive clocking, audit events, database one-open rule, shift validation, isolation and archive, report values in the report time zone), OpenAPI (239 paths), route parity (347 operations) and security, tsc, 43 frontend tests, build, and a browser run (clock in, clock out, create a shift, open the four reports in the VICIdial frame) with no console errors or failed API calls. Not executed: a real agent day across time zones on populated data.

## 3. Module register

Status words: COMPLETE, PARTIAL, UI ONLY, CONFIGURATION ONLY, MOCK, MISSING, BROKEN, UNVERIFIED. "Both modes" is satisfied everywhere that the VICIdial frame calls the same `/api/v1` endpoints as Software Mode (checked in `frontend/src/modules/vicidial/listings.tsx`); no second engine exists.

| Module | Status | Evidence and gap |
| --- | --- | --- |
| Campaigns: CRUD, versions, approve, publish, comparison, assignments | COMPLETE | `routes/campaigns.php`, `CampaignPublishTest`, `CampaignAccessTest` |
| Campaigns: settings behavior | CONFIGURATION ONLY (108 of 121) | section 2 |
| Campaigns: clone, per-campaign schedule, state call times, recycle, list mix, auto-alt, presets, AC-CID, hotkeys | PARTIAL (slice 7) | clone (`POST campaigns/{id}/clone`) and state call times done; per-campaign schedule was already covered by the `time_condition` option with Weekly and Holiday rules; presets and AC-CID done (slice 8); lead recycle done for Active mode (slice 10); list mix and hopper done for Active mode (slice 11); auto-alt, hotkeys still MISSING |
| Campaigns: hopper | MISSING | `hopper_*` keys have no table or worker |
| Users: time sheet | PARTIAL | manual clock in/out only (section 2b) |
| Users | PARTIAL | CRUD and roles tested; VICIdial "level" is display only, not an authorization level (kept that way on purpose) |
| User groups (teams) | PARTIAL | `Team.php`, `teams` routes; group hourly report, shift enforcement, allowed-report restriction missing |
| Lists and leads | COMPLETE for import, review, search, filters, vendors | `LeadTest`, `LeadBulkTest`; list statistics and lead history partly through reports |
| Scripts | PARTIAL | `agent-scripts` catalog kind; versioning and variable preview not verified |
| Filters | COMPLETE as structured filters | `lead-filters` kind with `rules`; consent and suppression remain in Compliance |
| Inbound: numbers, IVR, queues, conferences, voicemail, routing | CONFIGURATION ONLY | `InboundFlowTest`; routing is a mock provider concern, not verified against a PBX |
| Inbound: filter phone groups, queue groups, line controls | MISSING | no model |
| Remote agents | PARTIAL | `remote-agents` kind; extension groups and session history missing |
| Quality control | DONE (slice 3) | weighted score and critical flag, review queue and states, QC codes, supervisor approval, agent acknowledge and dispute, coaching notes; automated tests pass, no real-call verification |
| Admin: audio library, dial patterns, time conditions, carriers, SIP profiles, conferences | CONFIGURATION ONLY | catalog kinds exist |
| Admin: shifts | CONFIGURATION ONLY | see section 2b |
| Admin: state call times, templates, screen labels and colors, status groups, CID groups, music on hold, VM message groups, settings containers, queue groups, user aliases | PARTIAL (slices 7 and 9): state call times enforced; status, CID, queue and VM message groups and music on hold exist as registry only, no runtime consumer; templates, screen labels and colors, settings containers, user aliases MISSING | see SOFTWARE_MODE_AUDIT.md section 2 for which are worth building |
| Agent workspace | MOCK | softphone and agent portal run against the mock provider; state machine tested (`SoftphoneAutoTest`, `AgentPortalTest`) but not against real call events |
| Reports | PARTIAL | 20 of 43 links on real data; 23 without a source |
| Shared engines | see below | |

Engines from your list, checked against code:

| Engine | Status |
| --- | --- |
| Authentication, Permission, Audit | COMPLETE (`Identity`, policies, `identity_audit_events`); two-factor DONE (slice 4, authenticator app plus recovery codes); password reset still MISSING (needs an outbound mail channel) |
| Campaign, Lead, Eligibility (consent, DNC) | COMPLETE for storage and checks; Eligibility is fail-closed and tested (`ComplianceTest`) |
| Agent state | PARTIAL: states stored on memberships; transitions driven by mock events |
| Telephony | MOCK |
| Inbound routing | CONFIGURATION ONLY |
| Callback, Recording | COMPLETE for metadata and scheduling; live recordings unverified |
| Reporting | PARTIAL |
| QA | PARTIAL |
| Notification | MISSING |
| System monitoring | PARTIAL (database, queue, worker heartbeat; no host metrics) |
| Background workers | PARTIAL (queue and heartbeat exist; no dialer, hopper or campaign worker) |

## 4. Dependency diagram

```
Organization -> Membership/Team (user groups) -> User
      |
      +-> Campaign (versioned) --- Lead List -> Lead -> Consent / Suppression (Compliance, fail-closed)
      |        |  \                                         ^
      |        |   +-- Script, Filter, Disposition, Pause Code (catalog kinds)
      |        +------ Carrier asset / Caller ID source / Transfer destination
      |        +------ Inbound number -> IVR/Queue (routing policy) -> Agent
      v
Agent (softphone) -> Call record/legs/events -> Recording -> QA template -> Evaluation
                                  |
                                  +-> Reports engine (only reads rows that exist)
Provider boundary (M04): mock only; Campaign options reach it only through MonitoringRealtime and CampaignRoutePreference today.
```

Missing links in this diagram, in order of impact: Campaign options to a dialer/hopper worker; call events to agent state (real); time clock and transfer events to the reports.

## 5. What "add everything missing to VICIdial mode" means

The VICIdial frame already shows a notice for 23 items. Each is blocked by a missing model, not by the frame. Adding the page without the model would be a UI-only stub, which this audit classifies as incomplete, so each item below needs backend first:

| VICIdial item | Needs first |
| --- | --- |
| Time Sheet, User Timeclock reports | time clock table and API |
| Group Hourly Report | group-level aggregation over agent sessions (data exists; needs a report) |
| Lead Recycle, Auto-Alt Dial, List Mix, Presets, AC-CID | campaign policy models, plus a consumer in the eligibility path |
| Shifts, State Call Times, Templates, Status Groups, Queue Groups, CID Groups, Music On Hold, VM Message Groups, Settings Containers, IP Lists, Screen Labels, Screen Colors | one model each (IP Lists is covered by the Security allow-list; Templates, Screen Labels, Screen Colors and Settings Containers are not recommended) |
| Filter Phone Groups, Extension Groups | one model each, tied to inbound and remote agents |

## 6. Prioritised tickets (acceptance criteria)

**P0**
1. Give the compliance-relevant campaign keys a consumer. Accept: `enforce_hours`, `require_consent`, `approved_manual_only` change the eligibility result; tests prove a campaign cannot weaken a Compliance denial.
2. Two-factor authentication and password reset (see SOFTWARE_MODE_AUDIT.md ticket 2).

**P1**
3. Agent permission consumer: policy that reads `permit_*` for the softphone actions. Accept: a test per permission, denied action returns 403 and is audited.
4. Time clock, shifts and user groups hourly report, then the Time Sheet and Timeclock reports.
5. QC codes, queue and workflow states.
6. Campaign policy: clone, schedule, state call times, then recycle, list mix, auto-alt and presets, each with a consumer in the eligibility path.
7. Hopper model and worker (needed before dial-mode settings mean anything), tested only against the mock provider.

**P2**
8. Music on hold, queue groups, CID groups, status groups, extension groups, filter phone groups, VM message groups.
9. Script versioning and variable preview.
10. Host metrics source for Server Performance.

**P3**
11. Remaining optional enterprise items (notification centre, backup centre, feature flags).

## 7. Verification state

Evidence here is source code and the two searches above; I ran no new test. Existing results from today: PHPUnit 130, integration 158, frontend 43, browser smoke 59 Software links and 70 VICIdial items. The checklist of 84 "independently verified" items in your reference is **0 of 84** today: none of them has an end-to-end run with populated data against a real telephony path.

Not done: field-by-field comparison against a specific VICIdial 2.14 revision (needs that source), and any real-call behavior.
