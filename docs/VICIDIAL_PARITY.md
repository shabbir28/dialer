# VICIdial admin menu parity

Checked on 12 December 2026 against the top-level menu and sub-menus of a VICIdial 2.x admin (read-only; only menu titles were compared, no values were copied).
"Built" means the screen exists with the VICIdial layout and fields. "Effect" notes whether its settings change behaviour here or are stored only.

## Built

| VICIdial menu | Here | Effect |
| --- | --- | --- |
| Users (show, add, copy, search, stats, status, time sheet) | Users | Many settings applied; others stored |
| Campaigns (show, add, copy, statuses, hotkeys, lead recycle, auto-alt dial, list mix, pause codes, presets, AC-CID) | Campaigns | About 70 of 236 settings applied; the rest stored |
| Lists (show, add, search lead, add lead, add/delete DNC, load new leads) | Lists | Applied: call time, reset, expiration, DNC, loader templates |
| Scripts, Filters | Scripts, Filters | Applied |
| Inbound (in-groups, DIDs, call menus, filter phone groups) | Inbound | Stored (routing belongs to Asterisk) |
| User Groups | User Groups | Applied: reports, campaigns, shifts, IP whitelists, transfers |
| Remote Agents | Remote Agents | Stored |
| Admin (call times, shifts, phones, templates, carriers, servers, conferences, system settings, screen labels/colors, system statuses, status groups, CID groups, voicemail, music on hold, VM message groups, settings containers, IP lists, queue groups) | Admin | Shifts, status groups, CID groups, screen labels, IP lists, call times applied; the rest stored |
| Reports: Real-Time Campaign Summary, Whiteboard, Outbound Calling, Outbound Summary Interval, Inbound, Inbound Daily, Inbound Summary Hourly, Lead Source, Lists Pass, Lists Campaign Statuses, Called Counts, Campaign Status List, Agent Time/Status/Performance Detail, Team Performance, Performance Comparison, Single Agent Daily (+Time), User Group Login, User Group Hourly, User Time Sheet | Reports | Applied |
| Copy In-Group, Copy Call Menu, Copy DID, Copy User/Campaign | Inbound / Users / Campaigns | Applied (copies the settings into a new record) |
| Bulk Group Change | User Groups | Applied (moves selected users between groups) |
| Administration Change Log, System Summary, Inbound Summary | Reports `admin-activity`, Dashboard, Reports `inbound-agents` | Applied |
| Campaign agent-screen settings added with effect: Manual Dial Override, Timer Action (MESSAGE_ONLY), Agent Screen Clipboard Copy, Script on top of Dispo, Agent Pause Max Exceptions, Agent Pause After Next Call Link, Comments Dispo Screen, CRM Popup (link) | Campaigns / Softphone | Applied |
| Timeclock (clock in/out, User Timeclock Report, Group Timeclock Status, Timeclock Detail) | Admin > Timeclock | Applied; the user group's Force Timeclock Login Y / ADMIN_EXEMPT blocks the softphone until the user clocks in |

## Not built yet (build order)

Nothing else from the menu can be built inside the development scope.

Checked: VICIdial's Extension Groups is not a separate screen. It is a column and field of the Remote Agents list, which Remote Agents here already has. The Audio Store uploads files onto the Asterisk server, which is a provider write; the Audio Library here keeps the clips in the application.

## Cannot be built here (no data or outside the development scope)

* Inbound Report by DID, Inbound DID Report, Agent DID, IVR reports, Callmenu Agent, Inbound Service Level, Inbound Forecasting, Fronter-Closer reports: calls are not linked to a DID, in-group, IVR or queue wait.
* Server Performance, Maximum System Stats, VERM: need Asterisk server statistics.
* Auto/predictive dialing, hopper, drop handling, AMD, safe harbor, inbound routing, voicemail and music-on-hold playback: need Asterisk and provider writes, which the development scope forbids.
