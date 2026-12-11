# VICIdial Reports workspace: functional status (2026-12-11)

Scope: the Reports home of the VICIdial-style frame (`/admin/vicidial`) and the pages its links open. Evidence: source read (`backend/app/Modules/Reports`, `Monitoring`, `frontend/src/modules/vicidial`, `reports`), PHPUnit, and browser runs against the local lab (HTTP status and console errors per link). No telephony was used; the provider is the mock.

## Counts (43 links on the Reports home)

| Result | Links |
|---|---|
| Opens a report that reads this workspace's own tables (all PARTIAL, see below) | 20 |
| No report behind the link (shows a notice, no data invented) | 23 (includes the three repeated VERM links) |
| COMPLETE (verified end to end against live telephony) | 0 |

Nothing is marked COMPLETE: the lab has no live telephony, so no report has been reconciled against real call data.

## Matrix of links that open a report

| VICIdial link | Opens | Source tables | Status | Main gaps |
|---|---|---|---|---|
| System Summary | `system-summary` | sessions, agent_registrations, call_records, softphone_calls, campaigns, users, lead_lists, inbound_destinations | PARTIAL | No telephony-server, Redis or DB health values here (see Server Performance); agent states are last observations |
| Real-Time Main / Campaign Summary | `/monitoring` | sessions, agent_registrations, call_records, softphone_calls | PARTIAL | Live data is observed/mock; no server filter, fullscreen or stale-data banner verified |
| Inbound Report | `inbound-calls` | call_records, call_legs | PARTIAL | Observed calls only; no DID or agent breakdown |
| Inbound Service Level | `inbound-sla` | call_records, call_legs | PARTIAL | Target and denominator are defined (answered within target / offered with a queue) |
| Inbound Daily / Summary Hourly | `calls-by-day` / `calls-by-hour` (inbound) | softphone_calls | PARTIAL | Agent softphone calls only, no queue/DID dimension |
| Outbound Calling / Summary Interval | `calls-by-day` / `calls-by-hour` (outbound) | softphone_calls | PARTIAL | Softphone calls only; no auto-dial attempts, list or campaign dimension |
| Call History | `/call-history` | softphone_calls | PARTIAL | Page CSV only, no hangup cause or SIP code |
| Recordings | `/recordings` | recording_metadata | PARTIAL | Playback is private and audited; no bulk download |
| Agent Time Detail / Status Detail / User Time Sheet | `agent-time` | agent_observation_events | PARTIAL | From provider observations, not login/logout sessions |
| Agent Performance Detail / Single Agent Daily / User Stats | `agent-calls` | softphone_calls | PARTIAL | Per agent over the range; no per-day split for one agent, no occupancy |
| Disposition Summary | `agent-dispositions` | softphone_calls.disposition | PARTIAL | Free-text disposition codes, no campaign split |
| Server Performance | `server-health` | database, failed_jobs, jobs | PARTIAL | CPU, memory, disk, load, Redis and channels are reported as "Not collected" |
| Administration Change Log | `admin-activity` | identity_audit_events | PARTIAL | Actor ID rather than name; no previous or new values |

## Update 2026-12-11: time clock and group hourly

Four more links now run on real rows: User Timeclock Report, User Group Timeclock Status Report, User Timeclock Detail Report (table `time_clock_entries`) and User Group Hourly Report (softphone calls joined to the member's user group). User Time Sheet now opens the timeclock report. **24 of 43 links** have a data source; 19 do not. Time clock data exists only for members who clock in through the new Time Clock page; nothing is imported or invented.

## Links with no report behind them

VERM (3 links), Real-Time Whiteboard, Inbound Report by DID, Inbound DID, Inbound IVR, Inbound Forecasting, Outbound IVR, Outbound Lead Source, Fronter-Closer, Lists Pass, Lists Campaign Statuses, Called Counts List IDs, Campaign Status List, Team Performance Detail, Performance Comparison, User Group Login, Maximum System Stats. (The four time-clock and group-hourly links listed in the update above were removed from this list.)

Why: the data they need does not exist in this application yet.
- Time clock: clock-in/out now exists; break tracking and an automatic clock on login do not.
- Fronter-Closer and transfers: no transfer table beyond the softphone `transferred_to` text.
- DID and IVR reports: call records carry a queue code only, no DID or IVR selection events.
- Forecasting: needs history that only live traffic produces.
- Lead source, lists pass, called counts: auto-dial attempts are not stored per lead.

## Other report pages that exist in the `/reports` catalog (not linked from the VICIdial home)

17 mock-replay reports (SIP, AMD, Transfers, IVR Analytics and others) use `mock-report-replay` sample data. Daily volume and Agent Time use the `local-synthetic` source label. Do not treat these as production data.

## Metric definitions in use

- Connected = a softphone call whose outcome is `completed`. Contact % = connected / all calls, one decimal; no calls shows no percentage.
- Talk seconds = duration of connected calls. Average talk = rounded mean of those.
- Inbound SLA = answered within target seconds / offered calls that have a queue; target is user-selected (10/20/30/60).
- Day and hour buckets use the selected time zone; the range is capped at 31 days.
- Decisions still needed from the business: occupancy, abandonment (needs a defined ring/queue timeout), transfer success, sales per hour.

## Next (ordered)

1. Per-day split and occupancy for one agent.
2. (Done 2026-12-11: time-clock table and three Time Clock reports.) Next: break tracking and a login/logout session source.
3. Transfer events table, then Fronter-Closer and Transfer reports.
4. DID and IVR events on call records, then the DID and IVR reports.
5. CSV export of the full result (currently the visible page), and Excel.
6. A host metrics source (node exporter or similar) for the Server Performance report.
