# Report workflows · 4 December 2026

The Morpheus Reports index shows 32 titles across five categories. The review checked the index, the Realtime Report filters and tiles, Activity Feed, Concurrency History and System Status. The table records what each title opens in Custom Dialer and where a native source or definition is still required. Reference data stays in Morpheus.

The follow-up opened the 27 Performance, Inbound, Calls & Audio and Billing reports individually. Its [historical report comparison](MORPHEUS_HISTORICAL_REPORTS.md) records the controls observed and supersedes the historical entries in this initial walkthrough.

| Report | Custom Dialer workflow | Remaining provider evidence |
| --- | --- | --- |
| Realtime Report | Open the dashboard directly. Choose a campaign, refresh interval or data source. Review trends, carrier stats, campaigns, waiting calls and agent activity. | Actual campaign and carrier attribution, dialing limits, live PBX telemetry and customizable widgets. |
| Activity Feed | Read scoped call and agent observations with type, search and count controls. | Native queue, control and persistence events. |
| Concurrency History | Review a chart and timestamped samples, adjust the recent interval and export the selected samples. | Native sampler, exact peak counts and observed history beyond two hours. |
| Live Calls | Filter fresh open calls by direction and find queue, age and observed state. | Caller identifiers, bridged channels, agent and trunk attribution and transfer state. |
| System Status | Review observed infrastructure freshness, and follow the link to application health. | Measured node and gateway occupancy and registration. |
| Campaign Performance | Compute sample attempt, connect and abandon rates, talk time and sales. | Campaign attribution for stored calls and native outcome definitions. |
| Agent Performance | Aggregate measured wait, talk, pause and wrap-up time. | Native calls, disposition counts and agent assignment. |
| Agent Report | Select a local agent and view measured daily activity. | Agent-linked calls and transfers. |
| Agent Timesheet | Split measured intervals at local midnight. | Native check-in and check-out sessions. |
| Agent Time Detail | Show measured state totals and shares per agent and day. | Customer, dead-call and additional native states. |
| Remote Agent Performance | Compute sample offers, connections and talk time. | Remote buyer outcomes and SIP responses. |
| Disposition Summary | Open the authorized disposition history. | Date-bounded distribution, talk-time and outcome share. |
| Disposition Report | Open recorded disposition entries. | Agent-by-code matrix and campaign or group filters. |
| Transfers | Group sample transfers by result. | Actual transfer events and control attribution. |
| Fronting & Closing | View sample fronter, closer and sales outcomes. | Agent handoff and conversion events. |
| Transfer Performance | Break down sample transfer rates by list and trunk. | Native list, caller ID, AMD and transfer attribution. |
| AMD Report | Group sample results by campaign and verdict. | Native verdicts and per-call funnel. |
| Caller ID Sources | Open configured number pools and mappings. | Carrier feedback and per-number performance. |
| Schedule Adherence | Compare sample planned and attended time. | Shift roster, time policy and native login intervals. |
| Callbacks | Open authorized callback requests and statuses. | Campaign and agent attribution and honored rates. |
| Skipped Leads | Group sample skipped leads by campaign and agent. | Native skip events. |
| Inbound SLA | Calculate sample queue answer, abandonment and 20-second service level. | Native queue-arrival and answer timestamps. |
| Inbound Calls | Open the local inbound Queue history directly. | Native DID, wait, agent and recording joins. |
| IVR Analytics | Aggregate sample digit selections and invalid inputs by menu. | Native keypress events. |
| Call History | Open scoped call records, legs and events. | Native call and transfer chain sources. |
| Call Recordings | Open authorized recording metadata and quality reviews. | Provider audio delivery and production media storage. |
| Call-Control Audit | View sample action, call and outcome records. | Native control events. |
| API Audit | View sample CID API results and latency. | Authorized CID requests, enablement controls and retention policy. |
| Lead Journey | View sample status and field changes with actors. | Complete field history and external source reconciliation. |
| Admin Activity | Open the authorized local audit log. | Native configuration change observations. |
| SIP Report | Show sample answer rate, setup delay and SIP result by trunk. | Native SIP responses and source IP attribution. |
| Billing & Usage | Open rates, observed usage and reconciliation. | Approved CDR rates and provider cost attribution. |

## Realtime measurement

The workspace report covers calls started in the preceding two hours. The active call and agent panels use observations from the last two minutes. Calls with an open answered leg are connected. An active inbound call with a queue and no open answered leg is waiting. Concurrency counts observed open legs at ten-minute sample boundaries. An incomplete leg is excluded. Neither a missing outcome nor a stale observation is counted as a verified drop, active channel or online agent. Call and agent projections are capped at 500 recent rows and the UI discloses when capped.

Auto mode opens the labeled Service desk sample if the local mock workspace has no recent call or agent observations. Workspace mode displays the scoped records even when empty. Historical samples and carrier statistics use the existing synthetic fixture source. Stored calls do not currently carry a campaign or trunk identifier. Mapped campaign counters come from the provider read contract, and the interface leaves unobserved breakdowns blank.

Run `node frontend/tests/identity-browser.mjs --reports --monitoring` after building the frontend to verify the report directory and private refresh against isolated PostgreSQL and loopback Reverb.
