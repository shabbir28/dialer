# Custom Dialer implementation and verification

## Super Admin disposition campaign labels · 8 December 2026

At Softphone wrap-up, Super Admin sees all active dispositions in the selected workspace. The dropdown shows each disposition with its campaign and labels global entries “All campaigns”. Submitting the record ID keeps the plain disposition label in Settings and call history, including when a global and a campaign-specific disposition share a name. Other roles keep their existing scope and callback permissions. The change requires no migration. [API regression tests](../backend/tests/Integration/SoftphoneCallTest.php)

Chrome selected “Brief sent · Service desk” after a simulated call and verified “Brief sent” in history. Local verification passed 80 Foundation tests, 97 PostgreSQL integration tests (4,302 assertions), 31 frontend tests, four shared contract checks, TypeScript and the production frontend build. OpenAPI validation covered 1,437 integration responses. Verified locally. [Browser regression](../frontend/tests/domain-browser.mjs)

## Security IP allowlist · 8 December 2026

Super Admin can stage exact IPv4 and IPv6 addresses, add the address observed by the server with **Allow my IP** and turn site-wide enforcement on or off. Saving the policy checks the editor's IP and current revision. API checks cover sign-in, existing sessions, stateless integrations, OpenAPI and monitoring authorization. PostgreSQL stores the policy. The audit trail records changes and operator recovery without recording address lists.

The additive migration ran against the verified local development and test databases. Both started with enforcement off. Desktop and mobile Chrome exercised enrollment, activation, reload and removal. A second real loopback source received HTTP 403 while the allowed browser remained connected. Native Nginx 1.30.7 and PHP-CGI passed the configuration check and served the production React build in the isolated test. The allowed source received HTML, JavaScript and CSRF responses and a synthetic WebSocket upgrade (101). The excluded source received 403 on all four requests. External access to the internal check returned 404 and the operational health probe remained available. The test restored the policy to off. Public ingress deployment and verification remain pending. [Setup and recovery](SECURITY_IP_ACCESS.md) · [Access tests](../backend/tests/Integration/IpAccessTest.php)

The final run passed 80 Foundation tests, 96 PostgreSQL integration tests (4,270 assertions), 31 frontend tests, four contract fixtures, native PHP lint and the production build. OpenAPI validation covered 1,429 integration responses. All 302 registered operations matched the published contract and middleware checks.

## Configured Softphone dispositions · 8 December 2026

Settings → Dispositions supplies the standalone Softphone wrap-up list. Active records marked All campaigns appear in menu order. Agent group permissions govern callback choices. A nullable JSONB column on `softphone_calls` holds the selected code and label so history survives renames and archival. Calls can still be saved without a disposition.

Local verification passed 80 Foundation tests, 93 PostgreSQL integration tests, 31 frontend tests, four shared contract checks, TypeScript, the Vite build and PHP lint. The integration suite validated 1,397 responses against OpenAPI. Laravel route and middleware parity covered all 300 operations across 201 paths. [API regression tests](../backend/tests/Integration/SoftphoneCallTest.php) · [Agent permission tests](../backend/tests/Integration/AgentPortalTest.php)

Chrome created a disposition through Settings, selected it after a simulated transfer and verified its label in the saved history row. The old “Information provided” choice was absent. [Browser test](../frontend/tests/domain-browser.mjs)

## Super Admin lines and refresh performance · 8 December 2026

Super Admin selects a personal softphone line from active, numbered extensions in the current workspace. A selection survives reload and keeps the inventory assignment intact. When the line belongs to someone else, the browser uses a separate registration identity. Reserved numbers and live-provider eligibility checks still apply. The forward migration adds one nullable foreign key to the existing membership. [Softphone contract](../backend/resources/openapi/modules/softphone.json)

Dashboard totals now come from the authorized overview response. The dashboard no longer downloads the campaign directory, inbound history, outbound simulations or the Softphone module on refresh. The Softphone requests call history for the selected dates. HTML displays an accessible loader through session startup. The Nginx asset snippet enables gzip and long-lived caching of hashed bundles, while the HTML revalidates. [Asset configuration](../infrastructure/nginx/custom-dialer-assets.conf)

Local Chrome recorded 9 → 6 dashboard API requests. The four previous KPI endpoints issued 45 SQL statements combined on an isolated workspace, and the consolidated endpoint issued 25. The entry bundle decreased from 486.13 to 416.49 kB before compression. All 80 Foundation tests, 92 integration tests, 31 frontend tests and four shared contract checks passed. The suite validated 1,374 API responses. Chrome verified the loader before JavaScript and during session recovery, line selection and restricted-role access. The public site served an uncompressed 486,218-byte entry bundle before release. Three short production samples found no active query over one second or lock waits. Historical production statement timing was unavailable.

## Softphone extension selection and availability · 8 December 2026

Settings → Softphone lists workspace inventory for members with carrier read access. A member with workspace management and carrier management permission can confirm a change to their own line. The transaction releases the previous assignment and claims the available extension together. Occupied, disabled and unconfigured lines cannot be selected. Softphone-only members see their own line.

Pause and Resume persist on the member’s workspace membership. Pausing blocks new softphone dial requests and browser registration. The selector and availability control lock during a call and wrap-up. New extension forms suggest an editable number from the workspace inventory, starting at 1001 in an empty workspace. The existing PostgreSQL schema supports these changes.

Local verification used the mock provider, isolated PostgreSQL and Chrome. The browser exercise creates 1001 and 1002, switches between them, reloads the selected line and verifies that pause survives a reload. TypeScript, the production build, 31 frontend tests, four shared checks, 80 Foundation tests and 92 PostgreSQL integration tests passed. OpenAPI validated 1,363 integration responses. Chrome also verified the desktop and mobile layouts and the active-call controls using synthetic calls. The two new session-protected PUT operations bring route parity to 298 operations across 199 paths. Public deployment is pending. [Backend regression tests](../backend/tests/Integration/SoftphoneDialTest.php) · [Browser regression](../frontend/tests/identity-browser.mjs) · [Numbering tests](../frontend/tests/extension-number.test.mjs)

## Platform role actions · 8 December 2026

The Roles table opens a full permission page from View. Super Admin can rename a custom role and confirm deletion of an unassigned role. PATCH and DELETE reject stale role names. Deletion checks active and inactive assignments. Both writes record the actor and request ID in the audit trail. Built-in roles are protected. This update requires no migration.

The React build and 29 frontend tests passed. The 80 Foundation tests and 90 isolated PostgreSQL integration tests passed. OpenAPI validation covered 1,346 integration responses, and all 296 registered operations matched the contract. Chrome verified rename, cancel, confirmed deletion, assigned-role protection, Admin view-only actions and keyboard navigation. [Role API tests](../backend/tests/Integration/PlatformAccessTest.php) · [Browser workflow](../frontend/tests/identity-browser.mjs)

**4 December 2026.** All 20 modules have a local implementation, a simulated workflow, or both. The local application runs on Laravel, React and PostgreSQL. Production release and formal ticket closure remain open. The [63-ticket register](../mdtasks/README.md) is authoritative for individual acceptance criteria, dependencies and review state.

## Agent portal and User Groups · 8 December 2026

The Roles register opens a role by row, keyboard-accessible name or View role action. Each role has a bookmarkable permission page. Older custom names that match built-in names identify the Softphone assignment in both the register and the user editor. Isolated Chrome tests covered both Agent entries, the five permission sections, mobile access, reload, browser Back and return after sign-in. The React build, 29 frontend tests and four shared contract checks passed. [Role navigation regression](../frontend/tests/identity-browser.mjs)

The Agent platform role opens `/agent` with the assigned extension, workspace availability and personal simulated call history. Admin can create Agent accounts in managed workspaces. Agent sessions cannot open administrative pages or read operating reports, campaigns, leads or another workspace's data. The Roles page shows this boundary under the Agent role.

User Groups extend organization teams with a purpose, Agent membership and seven supported dialer restrictions. The restrictions cover manual dial, incoming calls, transfer, hangup, pause, callback disposition and personal call history. Changes are checked on the next server request. The reference Agent role had permission enforcement off. The comparison used its administration screens and the saved group. Reference-only controls that the current simulation cannot perform were left out. [Identity design](architecture/IDENTITY.md)

The forward migration was applied once on the isolated test database and the repeat reported zero pending. The combined release preserves the existing Browser Phone workflow and prevents duplicate endpoint provisioning when configuration files use Windows line endings. The Agent role is denied live dial and WebRTC provisioning and uses simulation only. PHP lint, the React build, 29 frontend tests, four shared contract checks, 80 Foundation tests and 89 PostgreSQL integration tests passed. OpenAPI validated 1,328 responses, and route security matched 294 operations. Chrome verified extension and group assignment, the Agent's sign-in, denied controls, availability, call history and the absence of live phone requests. [Chrome workflow](../frontend/tests/identity-browser.mjs) · [Integration verification](../backend/tests/Integration/AgentPortalTest.php)

## Sign-in and user extension assignment · 8 December 2026

The sign-in page now uses a compact form with responsive light and dark layouts. The simulated telephony notice and lab preview link were removed from sign-in. Chrome verified the page at desktop and mobile widths, form validation, password visibility, and the Laravel CSRF and session flow.

The Users editor loads active, unassigned extension profiles from the selected workspace. Add User can save an account, workspace membership and extension assignment in one audited transaction. Chrome verified creation in Extensions, selection in Add User and the linked number in the new user's Softphone. PostgreSQL tests verified that another workspace's extension and an already assigned extension are rejected without creating an account. The change introduces no migration. [Browser workflow](../frontend/tests/identity-browser.mjs) · [PostgreSQL verification](../backend/tests/Integration/PlatformAccessTest.php)

The React production build, 29 frontend tests, 4 shared contract tests, 80 PHP Foundation tests and 83 PostgreSQL integration tests passed. The integration suite validated 1,273 HTTP responses against OpenAPI. PHP lint passed for the changed backend files. The Chrome domain workflow also verified assignment and unassignment in Edit User.


## Custom Softphone roles · 8 December 2026

Super Admin can add custom Softphone roles on the Roles page. The Access tab offers saved roles when creating or editing a user. Admin can create custom-role users in a workspace where Admin can manage members. Admin can manage Dispositions in Settings and use operational modules within assigned workspaces. The backend prevents Admin from assigning either built-in role or changing Super Admin accounts. Custom-role accounts land on the simulated Softphone and can reach only their own workspace list and phone data.

The isolated test database passed the role migration, and the existing loopback development database applied its two pending forward migrations for the call-control ledger and custom roles. Both database ledgers had zero pending migrations on repeat. The React production build and 29 tests passed. PHP Foundation passed 73 tests and the PostgreSQL suite passed 81 tests, validating 1,255 HTTP responses against OpenAPI. Route checks matched 288 operations across 191 paths. Chrome verified the role workflow and checked 64 authenticated routes. [Identity design](architecture/IDENTITY.md)

## Platform roles · 8 December 2026

The Add user dialog and platform Roles view offer Admin and Super Admin. Admin uses the assigned organization's permissions. Super Admin retains platform user administration and organization provisioning. Existing audit accounts retain restricted access until explicitly reassigned. Existing database role values and organization memberships preserve the previous grants. The API and OpenAPI contracts expose the two assignable platform roles.

Verified locally with the Vite production build, 29 frontend tests, four shared contract checks, 73 Foundation tests and 79 isolated PostgreSQL integration tests. The integration suite validated 1,189 HTTP responses against OpenAPI, including role creation, promotion, denied escalation and preserved audit access. Chrome verified both dropdown options, user creation and role changes, and access to the organization permissions editor. [Identity design](architecture/IDENTITY.md)

## Date filters and call-control parity · 7 December 2026

**Date filters.** Record tables have a search box and a date dropdown (Today by default, Yesterday, 7 days ago, 14 days ago, 1 month ago, custom range, all time). Six list endpoints accept a half-open UTC `from`/`to` window. Rate history is versioned configuration, so it has no date filter.

**Call-control parity.** All 49 reference permission choices are implemented under `/api/v1/call-control` (108 key-authenticated operations, OpenAPI 188 paths). Call actions, MoXML, originate, click-to-call, AMD and conference moderation are simulations recorded in `call_control_actions` (forward migration `2026_12_07_000100`, applied to `dialer_test` and `dialer_dev`, second run applies 0). Downloads return synthetic silent audio. Event push stores configuration only. No provider is contacted. The method and path of each operation were derived from the reference titles, so they should be compared with the reference once it can be inspected.

**Softphone live dial (8 December 2026).** `POST /api/v1/organizations/{organization}/softphone/dial` places a call from the signed-in member's own softphone-enabled extension through the same provider, contact check and lab-number allowlist as click-to-call. The Softphone page calls it when a full phone number is dialed and shows what really happened (live, or simulation and why); the rehearsal screen still runs beside it. Live calling stays off until the server `.env` sets `DIALER_CALL_PROVIDER=asterisk` with a manager secret and `DIALER_LAB_DESTINATIONS`. Executed: `SoftphoneDialTest` (4 tests, 28 assertions), 80 foundation tests, 84 integration tests (3,631 assertions, OpenAPI-validated), contract tests, type check, 29 frontend tests, build and the `--routes` browser suite. Not executed on this commit: a real call, which also needs UDP forwarding to the carrier path.

**Browser phone (8 December 2026).** The Softphone page acts as the phone itself for every member with an enabled softphone extension. `GET /api/v1/organizations/{organization}/softphone/webrtc` returns the WebSocket address and credentials of the member's own extension, only while `DIALER_CALL_PROVIDER=asterisk`, with `Cache-Control: no-store`. Each extension's secret is derived (HMAC of the number with `ASTERISK_SOFTPHONE_SECRET`), so nothing is stored per agent or in the repository. On first use the service appends the extension's WebRTC endpoint to the generated file named by `ASTERISK_SOFTPHONE_ENDPOINTS_FILE` (mode 0640, owner www-data, group asterisk; `ASTERISK_SOFTPHONE_RESERVED` lists plain-SIP numbers such as 1002 that are never generated). A systemd path unit on the server (`dialer-asterisk-reload.path`) reloads `res_pjsip` when the file changes, so the call server needs no extra manager rights. The page registers over `wss://<host>/ws` with SIP.js (retrying briefly while a new endpoint loads), accepts only the ring that follows its own Call press (anything else gets 486), and follows the real call (connect, mute, hang up) instead of the rehearsal timers. Server side (outside the repo): Asterisk HTTP on 127.0.0.1:8088, `transport-ws`, DTLS-SRTP, ICE host candidate 192.168.122.133 mapped to the public address, plain-SIP test extension 1002, Nginx `/ws` proxy; backups in `/etc/asterisk/backup-webrtc-*`. Executed: WebSocket upgrade through the public domain returns 101; appending an endpoint to the generated file made Asterisk load it within 3 seconds; `SoftphoneDialTest` (5 tests, 52 assertions OpenAPI-validated), contract tests, type check, build. Deployed as c784e38 (CI skipped by owner decision). Executed on the live site with headless Chrome and a fake microphone: the browser phone registered over `wss` and its extension 1001 rang and was answered when Call was pressed for the lab number; the call ran until the carrier leg timed out. `chan_sip` is switched off on the server (`noload`, backup `/etc/asterisk/backup-webrtc-agents-modules.conf`) because it answered the WebSocket first and refused the endpoint. Blocker: a packet capture shows Asterisk sending six INVITEs to the carrier (108.61.203.154:5060) and receiving no answer, so the carrier leg does not complete; the host's inbound UDP 5060 and 10000-20000 forwarding is still unconfirmed. Real two-way audio is therefore not yet proven.

**New server (8 December 2026).** The staging stack was rebuilt on a fresh Ubuntu 24.04 host with a directly assigned public IP (37.27.133.29), without NAT: PHP 8.4, PostgreSQL 16 (`dialer_stage`, data restored from the previous server), Redis, Nginx (HTTPS on a self-signed certificate for the IP, `/ws` and `/app/` proxies), Asterisk 20 with the same dialer configuration (chan_sip disabled, no external-address or ICE mapping needed), Reverb and queue worker units, the release layout of `custom-dialer-deploy`, and a firewall that opens only SSH, 80, 443, UDP 5060 from the carrier and UDP 10000-20000. Executed: sign-in, health and ready return 200, the WebSocket upgrade returns 101, AMI login succeeds, and the browser phone registers from headless Chrome. A call from the Softphone reached the carrier and the carrier answered `100 Trying` then `403 Forbidden` (Q.850 cause 54, incoming call barred), which means the carrier now sees the traffic but 37.27.133.29 is not yet allowed on the trunk. Not executed: a completed call and two-way audio, until the carrier allows the new IP. The previous server and the domain `dialvora.docrevrcm.com` are unchanged.

**Cutover to the new server (8 December 2026).** The workspace now runs at https://dialvora.goconnectivo.com on the new host (Let's Encrypt certificate, auto-renewal dry run passed). After the carrier allowed the new IP, a Softphone call to the lab number was answered (`183` then `200 OK`), carried about 1,500 RTP packets in the capture and ended normally, and the owner confirmed hearing it. A fresh copy of the database was restored into the new server before the switch (users 2, migrations 27, softphone calls 22, call actions 32, matching the old server); the previous new-server database was kept as `dialer_stage_before_cutover` and the old server's final dump is kept in `/root` on the new server. The previous server was then cleaned: app releases, Reverb and queue units, Nginx sites, Asterisk (purged), certificates, the `dialer_stage` database and role, and the secret and log files were removed. The operating system, SSH and the general packages remain there.

**Browser phone sound fix (8 December 2026).** The first live calls connected but nothing was heard. Capture and Asterisk debugging found three causes, all now fixed: (1) the call server has no Opus codec, yet the generated browser endpoints offered `opus`, so Chrome picked a codec Asterisk could not bridge to the carrier; endpoints now offer only `ulaw,alaw` (`WebRtcEndpoints`, with a test). (2) The browser was given no ICE servers, so it advertised only its private LAN address and the server sent sound to 10.10.20.x; the page now uses the server's own STUN service (`stun:<host>:3478`, coturn in STUN-only mode, UDP 3478 open) so the browser reports its public address. (3) The WebSocket transport was declared with `bind=127.0.0.1`, which made the browser leg's RTP/ICE socket loopback-only, so no STUN or media packet from outside was ever answered; the transport is now `bind=0.0.0.0` (Asterisk restart). Verified with headless Chrome against https://dialvora.goconnectivo.com: ICE and the connection reach `connected`, the candidate pair succeeds and is nominated (16 requests, 16 responses), and about 600 RTP packets flow in each direction between the browser and the server during a call. Not verified by ear: the headless browser uses a fake microphone.

**Noise reduction switch (8 December 2026).** The Softphone has a "Noise reduction" switch (on by default, remembered per computer in `localStorage`) that controls the browser's background-noise suppression on the microphone; echo cancellation and automatic gain control stay on. It can also be changed during a live call through `applyConstraints` on the sending track. Executed against https://dialvora.goconnectivo.com with headless Chrome: the microphone is opened with `echoCancellation`, `autoGainControl` and `noiseSuppression` true and Chrome reports all three active, the in-call button switches to off, and the choice persists after a reload. Not executed: a listening comparison with real background noise. A stronger machine-learning filter (RNNoise) is not added.

**Live click-to-call adapter (owner-authorized, 8 December 2026).** `AsteriskCallProvider` (behind `CallProvider`) places click-to-call through a loopback Asterisk Manager login: Asterisk rings the agent's extension first, then the `dialer-out` context dials the destination through the carrier trunk. It is off by default (`DIALER_CALL_PROVIDER=mock`). Turning it on is checked at startup by `EnvironmentGuard`: loopback host only, a manager secret of at least 16 characters, and a non-empty `DIALER_LAB_DESTINATIONS`. `OriginateGuard` still refuses suppressed, revoked and expired subjects first; only numbers listed in `DIALER_LAB_DESTINATIONS` (the owner's own phone) are dialed without consent evidence, and every other number stays a simulation with `dispatched: false`. All other call operations remain simulations. Executed: 80 foundation and unit tests (including a fake manager server over a real TCP socket, login failure, header-injection and unreachable-server cases) and 79 integration tests (3,538 assertions, OpenAPI-validated). Not executed: a real call. Server side (Asterisk 20 on the lab host): carrier trunk and test extension `1001` in PJSIP, DID routing to `1001`, a local-only manager login and the `dialer-out` context were added in separate include files with backups; the app itself has not yet been deployed with this code.

**Provider contract, contact check and live stream.** `CallProvider` (M04 write contract) has only `MockCallProvider`, which contacts nothing and reports `dispatched: false`. Originate and click-to-call first pass `OriginateGuard` (M06): a number that matches a lead is checked for suppression, revocation and expiry (refused with 422), and any number without usable consent evidence is accepted only as a simulation with the reason in `eligibility`. `CallEventBroadcaster` publishes `call.changed` hints (identifiers and state only) to `private-organization.{id}.calls` after commit when Reverb settings exist, and `POST /call-control/inbound-events-ws/auth` signs only the key's own organization channel (409 when not configured). Executed: `CallControlParityTest` (6 tests, 360 assertions), 73 foundation tests, 78 integration tests (3,515 assertions), contract tests and route security (109 key operations). Not executed: a live Reverb server round trip (no Reverb process or Redis here); the signing and the publish guard are tested without a socket.

Executed on PHP 8.3: `CallControlParityTest` (4 tests, 317 assertions, every response validated against OpenAPI), 73 foundation tests, 76 integration tests (3,468 assertions), shared contract tests, PHP syntax check, route-security check, frontend type check, 27 frontend tests and build. Browser suites base, `--routes`, `--reports`, `--domains`, `--dashboard`, `--monitoring` and `workspace-browser` all passed. Not covered: Redis, hosted CI and a linked PR remain open.

## Table pagination · 5 December 2026

Record tables share one pagination bar (range summary, rows per page, numbered, first, previous, next and last buttons), shown for empty tables too. Included in commit 5c02793.

Executed on PHP 8.3: frontend type check, 25 unit tests, build, `node tests/workspace-browser.mjs`, and `node tests/identity-browser.mjs` with no flag, `--routes`, `--reports`, `--domains`, `--dashboard` and `--monitoring`; all passed. Base, routes and reports first stopped because the test API process did not start in time, and passed on rerun without code changes. Backend PHPUnit was not rerun for this frontend change. PHP 8.4, Redis, hosted CI and linked PR remain open.

## Frontend and backend audit · 7 December 2026

The audit exercised session login and permissions, organization membership, campaign and carrier drafts, lead and inbound screens, Softphone rehearsal, reporting, billing, integration receipts, monitoring and system health. The authenticated Chrome sweep covered 64 screens and validated 759 local responses across 112 OpenAPI operation and status combinations. The offline workspace passed at six viewport widths. A separate post-fix Chrome run verified report date validation, all 32 report destinations, CSV, call timeline and private Reverb reconnect. [Verification commands](../README.md) · [Authenticated route evidence](../.local/workspace-ui/authenticated-routes.json)

The report period dialog now rejects invalid dates and time zones before updating the report. The shared API client handles malformed or non-object JSON through its standard error path and retains HTTP status and request ID. Softphone history now accepts timezone offsets and fractional seconds in valid timestamps, normalizes to UTC at whole-second precision and rejects durations sent as strings. [Report regression test](../frontend/tests/identity-browser.mjs) · [API client regression test](../frontend/tests/workspace.test.mjs) · [Softphone regression tests](../backend/tests/Integration/SoftphoneCallTest.php)

The audit snapshot based on `5c02793` passed 73 foundation tests and 73 isolated PostgreSQL integration tests with 3,144 integration assertions on PHP 8.5.13. The integration pass validated 1,047 responses across 215 operations. Route parity and authorization checks covered 218 operations across 139 paths. PHP lint checked 246 files. TypeScript, the Vite production build, 26 frontend tests and four shared contract tests passed. The isolated database reported 24 applied migrations and zero pending. Redis-backed readiness and native telephony are still release gates. [API status](API_IMPLEMENTATION_STATUS.md) · [Known issues](KNOWN_ISSUES.md)

After integration with `e0110cb`, the branch passed 79 PostgreSQL integration tests with 3,527 assertions and 1,178 contract-validated responses, 28 frontend tests, the production frontend build and the authorization check for 285 operations. Chrome verified the report date dialog, report routes and private Reverb reconnect. The Ubuntu guide specifies a private staging deployment through SSH port forwarding for the current loopback configuration. [Ubuntu deployment guide](UBUNTU_DEPLOYMENT.md)

## Softphone rehearsal and full verification · 5 December 2026

The softphone now has a dial pad, simulated outbound and incoming calls, mute, hold, local tones, transfer, wrap-up, a local microphone level test and a saved per-member history. Two session operations and the forward migration `2026_12_05_002200_create_softphone_calls_table` were added. Percentage columns in operational reports are now cast to numbers, which PHP releases before 8.4 returned as text. No telephony provider is contacted.

Run on this workstation with PHP 8.3 and the local-only Composer profile, not the required PHP 8.4: 73 foundation tests and 72 PostgreSQL integration tests (3,132 assertions) passed. Contract validation covered 1,043 responses across 215 operations, and the three probes are covered by foundation tests. The route security check matched 218 operations. Shared contract tests, TypeScript, the Vite build, 24 frontend tests and the identity, domain, route, report, dashboard, monitoring and workspace browser suites passed. PHP 8.4 verification, Redis, hosted CI, review and a linked PR remain open.

## Reports layout · 4 December 2026

The directory presents all 32 destinations as compact report cards in their existing five groups. Source labels distinguish workspace observations, monitoring and sample data. Historical and sample reports use a single heading with actions, compact KPI cards and aligned filter controls. Small screens wrap controls and keep the column picker alongside the results heading. [Directory desktop](../.local/workspace-ui/reports-directory-cards-1440.png) · [Inbound SLA mobile](../.local/workspace-ui/inbound-sla-report-390.png)

Chrome at 1440 px and 390 px verified report cards, category filters, search, keyboard navigation, date changes, CSV and the call timeline. The TypeScript check, production build, 24 frontend tests and four shared contract tests passed. [Browser test](../frontend/tests/identity-browser.mjs)

## Historical reports · 4 December 2026

Opened each of the 16 Performance, three Inbound and seven Calls & Audio reports in the reference application, plus Billing & Usage. Custom Dialer now opens nine dedicated, organization-scoped PostgreSQL reports with date and source-specific filters, totals, paginated results and page CSV. Call History and Inbound Calls link to the authorized call timeline. The four agent-time reports use observed workspace state durations and offer date and agent filters. The 14 labeled sample reports have report-specific filters, totals and CSV. Transfer Performance supports five groupings, and Caller ID Sources offers its own sample breakdown. [Per-report comparison](MORPHEUS_HISTORICAL_REPORTS.md) · [Metric definitions](REPORT_METRICS.md) · [OpenAPI](../backend/resources/openapi/modules/reports.json)

Laravel passed 73 foundation tests with 220 assertions and 71 isolated PostgreSQL integration tests with 3,096 assertions. OpenAPI validation covered 1,031 responses across 213 operations in that integration run, and the route security check covered all 216 operations. PHP lint passed for 207 files. TypeScript, the production frontend build, 24 frontend tests and four shared contract tests passed. This change required no database migrations. [Report tests](../backend/tests/Integration/ReportTest.php) · [API verification](API_IMPLEMENTATION_STATUS.md)

Chrome opened all 32 reports and verified filters, sample grouping, CSV, call timeline and private Reverb reconnection. The historical and sample views were reviewed at 1440 px and 390 px. Native campaign and caller attribution, transfer and AMD events, IVR keypresses, and SIP outcomes still need approved telemetry. The Inbound SLA uses the first observed call start. The native queue-entry timestamp remains unavailable. [Call History desktop](../.local/workspace-ui/call-history-report-1440.png) · [Inbound SLA mobile](../.local/workspace-ui/inbound-sla-report-390.png)

The loopback Reports, liveness and OpenAPI URLs returned HTTP 200. The development PostgreSQL schema reports 23 applied migrations and zero pending. Readiness still returns HTTP 503. The configured Redis loopback port has no listener. [Environment](ENVIRONMENT.md)

## Realtime reports · 4 December 2026

The report directory opens Realtime Report, Activity Feed, Concurrency History, Live Calls and System Status directly. The workspace report reads scoped observations and keeps stale data separate from active calls and agents. A labeled sample renders in Auto mode when local mock workspaces have no recent observations. The directory opens other authorized operating views directly and loads 14 sample reports with CSV export. The per-report comparison lists missing native data and workflow differences. [Report walkthrough](REPORT_WORKFLOWS.md) · [OpenAPI](../backend/resources/openapi/modules/monitoring.json)

The full PostgreSQL integration suite passed 70 tests with 2,986 assertions and validated 1,006 responses across 212 OpenAPI operations. The new monitoring test exercises the workspace/sample distinction, freshness and tenant isolation. TypeScript, the production build, 24 frontend tests and the 215-operation route security check passed. [Monitoring tests](../backend/tests/Integration/MonitoringTest.php)

Chrome opened all 32 report destinations, rendered the 14 sample reports, checked the active call direction filter and exported concurrency CSV. The signed-in Reverb checks verified private subscription, event-driven refresh, disconnect and recovery. The realtime dashboard was reviewed at 1440 px and 390 px. [Desktop report](../.local/workspace-ui/realtime-report-1440.png) · [Mobile report](../.local/workspace-ui/realtime-report-390.png)

## Conference room settings · 4 December 2026

SIP Trunks links to the Conferences register. The Room tab groups the name, optional extension, seat limit and open/closed switch alongside separate guest and host PIN controls. PINs can be replaced or removed when editing. The API stores salted hashes in an internal organization record and returns configuration flags. Closing a room removes it from the inbound route picker. Native admission, participant activity and media remain open. [Configuration contract](../backend/resources/openapi/modules/configuration-catalog.json)

The isolated inbound and finance integration cases passed with OpenAPI response validation. They covered validation, PIN storage and redaction, version conflicts, cross-organization access and closed-room routing. PHP lint, the production frontend build, 24 frontend tests and the 214-operation route security check passed. [Inbound tests](../backend/tests/Integration/InboundFlowTest.php)

Chrome followed the SIP Trunks shortcut, created a room with two PINs, reopened it, removed the guest PIN and closed the room. The form was checked at 1440 px and 390 px. [Desktop form](../.local/workspace-ui/conference-room-form-1440.png) · [Mobile form](../.local/workspace-ui/conference-room-form-390.png)

## Inbound Numbers workflow · 4 December 2026

Reviewed the Morpheus number register, creation form, routing choices, screening and recording settings. Custom Dialer now has a compact Number, Description, Destination and Status register with filters and CSV/paste import. Operators can duplicate settings into a draft and activate or deactivate approved numbers. The editor assigns local queues, IVR drafts, extensions, voicemail boxes, conferences or time conditions, subject to organization membership and destination permissions. No database migration was required. [Reference comparison](MORPHEUS_MODULES.md) · [API contract](../backend/resources/openapi/modules/inbound.json)

The rehearsal previews first-match screening and custom `X-` captured fields using synthetic inputs. The existing blacklist and anonymous caller checks run before ordered rules. Recording eligibility requires consent. Campaign DNC, arbitrary caller-ID regex and time-window filters, remote screening, external gateways, programmable voice, native recording or header capture, and provider-side deletion or reload remain open. [Settings contract](../backend/resources/openapi/modules/resource-settings.json)

PHP lint and 73 foundation tests passed. The isolated PostgreSQL suite passed 68 tests with 2,903 assertions, including cross-organization rejection, version conflicts and deactivation with an unavailable destination. It validated 985 HTTP responses across 211 operations. TypeScript, the production frontend build, 24 frontend tests, four shared tests and the 214-operation route security check passed. Loopback Vite served the Numbers route and Laravel served the generated OpenAPI document. [Verification commands](API_IMPLEMENTATION_STATUS.md)

Chrome verified adding, editing, duplicating, activating, filtering and pasting numbers. It also verified changing a queue assignment to an IVR and previewing an area-code block. The route sweep covered 64 authenticated screens at six widths and 717 local OpenAPI responses across 110 operation/status combinations. [Desktop register](../.local/workspace-ui/inbound-numbers-register-1440.png) · [Mobile route editor](../.local/workspace-ui/inbound-number-route-390.png) · [Browser report](../.local/workspace-ui/authenticated-routes.json)

## Campaign routing and API reference · 4 December 2026

Compared Morpheus's visible campaign trunk roles and tenant-scoped Call-Control documentation with Custom Dialer. Route previews can use an active published campaign's preferred trunk for the chosen call kind, fall back within the same destination group and show the decision chain. The API Reference page reads the served OpenAPI and shows filtered operation groups, authentication, examples and response schemas. No database migration was needed. [Comparison and routing chain](MORPHEUS_ROUTING_COMPARISON.md) · [Local API Reference](http://127.0.0.1:5173/api-reference)

PHP lint passed on the changed backend files. Laravel passed 73 foundation tests and 67 PostgreSQL integration tests with 2,851 integration assertions. The integration run validated 966 API responses across 210 operations. TypeScript, the production build, 23 frontend tests, four shared tests and the 213-operation route security check passed. The API Reference and raw OpenAPI routes returned HTTP 200 on loopback, and the served specification matched the generated artifact. [Verification commands](API_IMPLEMENTATION_STATUS.md)

Chrome verified API operation search, key grant details, JavaScript examples and the expanded routing request schema at 1440 px and 390 px. The final authenticated route sweep checked 64 screens and validated 292 responses across 57 operation/status combinations. [Desktop API Reference](../.local/workspace-ui/api-reference-1440.png) · [Mobile API Reference](../.local/workspace-ui/api-reference-390.png) · [Browser report](../.local/workspace-ui/authenticated-routes.json)

## SIP trunk workflow · 4 December 2026

Compared the Morpheus register and all five trunk setup tabs. The local register offers lifecycle changes and a Test call preview. Routing filters check phone state, area code and line type together with the dialed prefix. The shared route planner skips filtered, draining and disabled trunks. The selected trunk preview reports the reason, the known free profile capacity and digits after the tech prefix. Billing accepts a decimal rate while preserving integer storage. The Advanced editor accepts custom X- header rows. Existing local revision review continues through Carrier Settings. No database migration was needed.

PHP lint passed on all changed PHP files. PHPUnit passed 73 foundation tests and 66 PostgreSQL integration tests with 2,798 integration assertions. The integration run validated 947 API responses across 210 operations. TypeScript, the production build, 23 frontend tests and four shared tests passed. The router matched 213 OpenAPI operations, and the running app served the updated contract. [Backend and OpenAPI verification commands](API_IMPLEMENTATION_STATUS.md) · [Browser runner](../frontend/tests/domain-browser.mjs)

Chrome verified trunk creation with filters and a custom header, lifecycle changes, the saved decimal rate and the synthetic test and failover flows. The full sweep checked 64 authenticated screens across six widths and validated 691 local HTTP responses across 107 operation/status combinations. [Browser report](../.local/workspace-ui/authenticated-routes.json) · [Routing desktop](../.local/workspace-ui/sip-trunk-routing-1440.png) · [Test call preview mobile](../.local/workspace-ui/sip-trunk-rehearsal-390.png)

Provider presets, native registration and reload, gateway variables, header templates, actual call origination and capacity measurement remain open. [Reference comparison](MORPHEUS_MODULES.md) · [Routing behavior](architecture/TELEPHONY_ROUTING.md) · [API contract](../backend/resources/openapi/modules/telephony-preview.json)

## Settings workflows · 4 December 2026

Reviewed all eleven signed-in Morpheus Settings destinations. Local changes cover routing and schedule previews, atomic WAV upload, grouped Soundboards, campaign assignments, Script variables, compact Disposition and Pause Code registers, typed Custom Fields, lead filter rules and match counts, a rehearsal Softphone keypad and organization presets. Existing settings records remain editable, including single lead rules and legacy hours. The new preview uses active organization lead lists and returns a count. No database migration was needed. [Screen-by-screen comparison](MORPHEUS_MODULES.md#settings-workflow-review) · [API implementation](API_IMPLEMENTATION_STATUS.md)

PHP lint passed for 198 files. The Laravel unit and feature suite passed 73 tests. The isolated PostgreSQL suite passed 65 tests with 2,741 assertions and validated 925 responses across 209 operations. TypeScript, 23 frontend tests, four shared contract tests and the production build passed. The route security check matched 212 OpenAPI operations across 134 paths. The local frontend and API liveness returned 200. Dependency readiness returned 503.

Chrome verified 64 signed-in routes at six widths, passing 384 layout checks and 384 single-page scroll checks. The browser suite validated 682 local responses across 106 OpenAPI operation/status combinations, with no recorded route failures. The Settings workflows were exercised on isolated data and captured at 1440 px and 390 px. [Browser report](../.local/workspace-ui/authenticated-routes.json) · [Lead Filters desktop](../.local/workspace-ui/settings-lead-filter-1440.png) · [Time Conditions mobile](../.local/workspace-ui/settings-time-condition-390.png) · [Soundboards mobile](../.local/workspace-ui/settings-soundboard-390.png)

The final Chrome recheck passed after tightening mobile condition rows and labeling each Global Settings tone control. It saved Global Settings with a transfer tone selected and captured the revised desktop and mobile editors. [Lead Filters mobile](../.local/workspace-ui/settings-lead-filter-390.png) · [Global Settings desktop](../.local/workspace-ui/settings-global-1440.png)

Re-run the checks with `npm.cmd --prefix frontend test`, `npm.cmd --prefix frontend run build`, `npm.cmd --prefix tests test`, `node tests/verify-route-security.mjs`, and the [isolated PostgreSQL, PHPUnit and OpenAPI commands](API_IMPLEMENTATION_STATUS.md). The isolated browser runner is `node frontend/tests/identity-browser.mjs --domains --routes`.

Native call execution, SIP/WebRTC registration, provider media, geography enrichment, live hopper application, automatic retention and formal release remain open. [Release gates](KNOWN_ISSUES.md)

## Inbound and Access administration · 4 December 2026

Numbers accepts pasted entries and CSV, previews normalized numbers and duplicates, and creates drafts for approval. The directory shows local destination settings in one paginated read. Queues and Numbers use full-page editors. IVR has the four setup sections and a caller-path preview. Conference rooms show configured seats and Voicemail opens the stored synthetic transcript.

Users has Profile, Access and Extension tabs. An organization owner can assign a member and their user group from Access. Roles and User Groups have dedicated registers. API keys start with no selected operations and the register shows expiration status. No database migration was needed. [Reference comparison](MORPHEUS_MODULES.md) · [API implementation](API_IMPLEMENTATION_STATUS.md)

The Laravel run passed 73 unit and feature tests and 62 PostgreSQL integration tests with 2,675 assertions. Integration checks validated 899 responses over 208 operations. TypeScript, 20 frontend tests, four shared contract tests and PHP lint passed. The router matched 211 OpenAPI operations. Production call handling, native recordings and voicemail, conference media, bulk user provisioning and the unsupported external API grants remain open.

The isolated Chrome workflow verified number import, queue approval and Press-1 preview, IVR creation, conference capacity, voicemail state, group creation, workspace access assignment, extension assignment, role editing and key creation, edit and revocation. [Numbers desktop](../.local/workspace-ui/inbound-numbers-register-1440.png) · [IVR mobile](../.local/workspace-ui/ivr-caller-view-390.png) · [Users Access editor](../.local/workspace-ui/access-user-editor-1440.png) · [User Groups mobile](../.local/workspace-ui/access-user-groups-390.png)

The final Chrome sweep checked 64 authenticated screens at six widths and validated 632 HTTP responses across 105 OpenAPI operation and status combinations. The isolated fixtures were cleaned after the run. [Browser report](../.local/workspace-ui/authenticated-routes.json)

## Lead Vendors and Outbound display review · 4 December 2026

Compared the signed-in reference registers and forms again. The six local screens now use their operational column order, separate search controls from table headers, show labeled totals and provide creation actions in the empty state. Transfer rows can update the saved local state directly. The Lead Vendors editor displays decimal amounts and sends the existing integer-cent field. Caller ID Sources, Transfer Destinations and SIP Trunks group related settings within each tab. No API or database schema change was needed. [Screen comparison](MORPHEUS_MODULES.md)

The domain browser checks passed for vendor cost round-trip, caller ID pools and strategy changes, transfer state updates, remote agent setup and trunk and extension inventory. At 390 px, the tests check usable search input width and ensure filter buttons receive pointer input. TypeScript, the Vite build, 20 frontend tests and four shared contract tests passed. The router matched 210 OpenAPI operations. [Desktop caller ID register](../.local/workspace-ui/caller-id-register-1440.png) · [Mobile SIP trunks](../.local/workspace-ui/sip-trunks-register-390.png)

The final Chrome sweep verified 64 authenticated screens at six widths and validated 596 local HTTP responses across 100 OpenAPI operation and status combinations. [Browser report](../.local/workspace-ui/authenticated-routes.json)

## Lead Vendors and Outbound · 4 December 2026

Lead Vendors now has a compact register and a grouped contact and commercial editor. Outbound includes a combined Caller ID source and mapping register, validated CSV number pools, separate transfer Routing, Trunk and SIP headers tabs, and Remote Agent Setup and Safety limits. The remote destination picker checks organization ownership and permissions. SIP Trunks and Extensions open their settings directly from inventory. They save metadata and a versioned local profile in one transaction. Extension CSV import/export and carrier revision review remain available. No new routes or schema migrations were needed. [Reference comparison](MORPHEUS_MODULES.md) · [API contracts](API_IMPLEMENTATION_STATUS.md)

Native registration, carrier reload, real calling, external Caller ID lookups and provider credentials remain outside the local workflow. The Caller ID import uses CSV. Redis verification, native VICIdial inventory, retention rules, hosted CI and release approval remain open.

Verification passed for 73 feature and unit tests, 61 PostgreSQL integration tests with 2,635 assertions, 20 frontend tests, four shared contract tests, TypeScript, the Vite build and PHP syntax checks. The isolated integration run checked 887 responses across 207 operations. The OpenAPI and route-security checks matched all 210 operations. The development UI and Laravel liveness both returned HTTP 200 on loopback.

Chrome verified the six updated workflows on isolated PostgreSQL fixtures, including switching a saved Caller ID source from a CID API mapping to Random. The `node frontend/tests/identity-browser.mjs --domains --routes` sweep checked 64 authenticated screens and 588 local HTTP responses across 100 OpenAPI operation/status combinations. It also checked session security, permission-aware navigation and browser errors. [Browser report](../.local/workspace-ui/authenticated-routes.json)

| Browser captures | Desktop | Mobile |
| --- | --- | --- |
| Lead Vendors | [Register](../.local/workspace-ui/lead-vendors-register-1440.png) | [Register](../.local/workspace-ui/lead-vendors-register-390.png) |
| Caller ID Sources | [Register](../.local/workspace-ui/caller-id-register-1440.png) | [Import editor](../.local/workspace-ui/caller-id-import-390.png) |
| Transfer Destinations | [Register](../.local/workspace-ui/transfer-destinations-register-1440.png) | [SIP headers editor](../.local/workspace-ui/transfer-sip-headers-390.png) |
| Remote Agents | [Register](../.local/workspace-ui/remote-agents-register-1440.png) | [Register](../.local/workspace-ui/remote-agents-register-390.png) |
| SIP Trunks | [Billing editor](../.local/workspace-ui/sip-trunk-editor-1440.png) | [Register](../.local/workspace-ui/sip-trunks-register-390.png) |
| Extensions | [Register](../.local/workspace-ui/extensions-register-1440.png) | [Settings editor](../.local/workspace-ui/extension-editor-390.png) |

## Search Lead · 4 December 2026

The search form follows the ten criteria in the reference screen. Operators can combine criteria, page through matching records, export up to 1,000 authorized matches and open a lead profile. Profiles show contact and custom data stored locally. Calls, consent and edit history use the existing organization records and their respective permissions. Calls reflect linked local dispositions. Notes display a stored notes field when the list defines one.

The Hopper shortcut opens a read-only, searchable view of timestamped synthetic queue entries across mapped campaigns. Native call history and Hopper actions still require provider integration. Search and details use Laravel and PostgreSQL. [Screen comparison](MORPHEUS_MODULES.md) · [Search results](../.local/workspace-ui/lead-search-results-1440.png) · [Mobile](../.local/workspace-ui/lead-search-results-390.png) · [Hopper](../.local/workspace-ui/lead-search-hopper-1440.png)

Verification passed on 73 feature/unit tests, 58 PostgreSQL integration tests (2,584 assertions), 20 frontend tests, TypeScript, the Vite build and PHP lint. The PostgreSQL checks validated 870 responses across 207 operations, including tenant isolation and suppression, call and consent field visibility. The served OpenAPI matches all 210 Laravel operations. Chrome verified combined search, CSV export, lead profiles, navigation back to a list and the Hopper filter. The full browser sweep checked 64 authenticated screens and 554 HTTP responses across 99 operation/status combinations. [Browser report](../.local/workspace-ui/authenticated-routes.json)

## Lead Lists, Do Not Call and Blacklist · 4 December 2026

Lead Lists now has a searchable register with Enabled, Disabled and Archived filters, a direct detail page and a full-page settings editor. The editor separates identity, dialing, calling windows and provenance. CSV import previews and quarantines records, while export reads authorized list fields. Archived lists remain visible through explicit workspace reads.

Do Not Call has a source breakdown, CSV export and a removal log. Blacklist has a separate register. Both accept single entries and reviewed bulk files or pasted references. Removal requires an audit reason and verifies the exact organization-owned entries the operator reviewed. Re-adding a subject reinstates the block. Local references apply across the organization and eligibility remains fail-closed. Campaign-specific suppression, native clearing and list dialing metrics remain open. [Screen comparison](MORPHEUS_MODULES.md) · [List editor](../.local/workspace-ui/lead-list-editor-1440.png) · [DNC](../.local/workspace-ui/dnc-register-390.png) · [Blacklist](../.local/workspace-ui/blacklist-register-1440.png)

Verification passed on 73 feature/unit tests, 57 PostgreSQL integration tests (2,532 assertions), 20 frontend tests, TypeScript, the Vite build and PHP lint. The integration run validated 854 responses across 205 operations. OpenAPI matches all 208 Laravel operations. Chrome exercised list creation and editing, CSV preview/apply and export, DNC and Blacklist removal and the DNC removal log. The browser sweep covered 64 authenticated screens and validated 542 HTTP responses across 96 operation/status combinations. [Browser report](../.local/workspace-ui/authenticated-routes.json)

## Campaign workflow · 4 December 2026

The local Campaigns register now follows the inspected Morpheus register, including status totals, search, filters, trunk roles, recording, agent groups and row actions. Opening a campaign goes directly to Overview, Lead lists, Hopper and Version history. New campaign and Edit settings open a full-page form. Preview, Blended and Press-1 have dedicated sections. Ratio, Blended and Press-1 expose Pacing. Inbound hides answering-machine settings. Assignments support ordered organization groups and custom fields. Local snapshots for mapped fixture campaigns refresh every 15 seconds on the overview and hopper. An unmapped campaign shows unavailable measurements.

The Laravel API checks the expected revision before saving a name and new draft together. Publishing still requires independent approval. Archive retains history. Native call execution, destructive hopper actions, arbitrary executable hooks and external event delivery remain outside the local workflow. [Module comparison](MORPHEUS_MODULES.md) · [Desktop editor](../.local/workspace-ui/campaign-editor-1440.png) · [Mobile editor](../.local/workspace-ui/campaign-editor-390.png)

Verification passed on 73 feature/unit tests, 56 PostgreSQL integration tests (2,482 assertions), 20 frontend tests, TypeScript, the production build and syntax checks on 220 PHP files. The integration run validated 837 responses across 202 operations. The browser exercised creation, conditional tabs, draft restoration, cancellation, saved edits, duplication, archival and filtered synthetic hopper entries. The 64-screen sweep checked 526 HTTP responses across 91 operation/status combinations. All 205 route declarations matched OpenAPI. Local liveness returned 200 and dependency readiness remained 503.

## Administration workflow review · 4 December 2026

### Current implementation

Lead lists, queues and numbers have organization-scoped settings with optimistic revision checks. Creation saves inventory and settings atomically. The editors can rehearse a calling window, queue gate or DID screening decision with synthetic inputs. An owner with user-management permission can define custom module roles and assign individual members and teams. The effective grant is the intersection of the platform grant and all applicable organization roles. Owner access is preserved. The UI receives the effective permissions when it loads memberships. Background report authorization, monitoring recipient selection and key-authenticated operations also check the organization. [Screen comparison](MORPHEUS_MODULES.md)

Additional changes include group CRUD and queue configuration with scoped keys, single and bulk suppression reasons, duplicate-safe blacklist import, typed field enforcement in lead entry and import, direct user extension assignment, directory CSV export, extension inventory import with review and custom X- headers on transfer profiles. No schema migration was required. The current contract has 205 operations on 129 paths, including 42 authenticated with API keys. Of 49 reference permission choices, 33 are supported locally. [API inventory](API_IMPLEMENTATION_STATUS.md)

All 73 feature/unit tests (220 assertions), 56 PostgreSQL integration tests (2,442 assertions), 20 frontend tests, TypeScript and the Vite build passed. The integration suite validated 822 responses and a success for each of 202 domain/auth operations. The loopback probe and specification checks covered the other three. PHP lint passed for 220 files. The isolated browser run visited 64 authenticated screens at six viewport widths and checked 507 HTTP responses against OpenAPI across 91 operation/status combinations. [Desktop queue editor](../.local/workspace-ui/queue-press-one-1440.png) · [Mobile queue editor](../.local/workspace-ui/queue-press-one-390.png). Liveness returned 200 and dependency readiness returned 503. Native media, Redis, operational retention and release approval remain open.

### Earlier comparison baseline

All 33 destinations available in the authorized Morpheus account were inspected individually. The local sidebar now follows that order. SIP trunk profiles, node balancing and custom dialplans are contextual tools. Local additions include reloadable configuration editors, filtered registers, scoped CID mapping selection and testing, extension assignment, an assignment-aware softphone rehearsal, a visual IVR digit editor, individual DNC intake and list-import shortcuts. [Screen-by-screen scope and gaps](MORPHEUS_MODULES.md)

The current build exposes 188 operations on 119 paths. All 73 feature/unit tests (220 assertions) and 49 PostgreSQL integration tests (2,236 assertions) passed. The integration run validated 749 responses across 185 operations and 338 operation/status combinations. All 199 application, route, migration and test PHP files passed syntax checking. All 16 frontend tests, TypeScript and the production build passed. Development liveness returned 200 and readiness returned 503. These updates use the existing database schema. [API coverage](API_IMPLEMENTATION_STATUS.md) · [Browser evidence](../.local/workspace-ui/authenticated-routes.json)

Redis, native provider inventory, operational retention, hosted CI and release approval remain open. Custom role editing, queue staffing and further per-destination gaps are listed separately in the comparison. Native calls remain simulated.

Chrome passed all 64 authenticated screens at widths of 390, 768, 1024, 1280, 1440 and 1920 px, checked 442 responses across 79 operation/status combinations and completed logout. The browser exercised each IVR tab, persisted pause-code preferences, a saved source-to-CID mapping and the signed-in member's softphone rehearsal. Browser failures and unexpected console errors were empty in the final run. [Dashboard](../.local/workspace-ui/authenticated-admin-1440.png) · [Desktop editor](../.local/workspace-ui/pause-code-behaviour-1440.png) · [Mobile editor](../.local/workspace-ui/pause-code-behaviour-390.png)

## SIP trunking and OpenSIPS planning · 3 December 2026

Outbound now includes **SIP Trunk Profiles** and **Load Balancing**. Settings includes **Custom Dialplans**. These screens save scoped, versioned records to the existing PostgreSQL schema. The route preview accepts optional OpenSIPS 3.6 dialog samples and synthetic peer offers. It reports node and trunk capacity for two-party or three-way bridges. The management configuration and simulation are locally verified. Live SIP registrations, actual channel counts, server load benchmarks and native provider interoperability still require an approved lab. [Walkthrough](architecture/TELEPHONY_ROUTING.md)

PHPUnit passed 73 feature/unit tests with 220 assertions and 47 integration tests with 2,141 assertions. The integration checks validated 713 responses covering 184 operations. PHP lint passed, as did TypeScript, the Vite build and 14 frontend tests. The route and security check matched 187 operations across 118 paths. Chrome exercised 36 administration sidebar destinations and 62 authenticated screens at six widths. The combined browser run validated 391 HTTP responses. The operator workflow created a server profile, trunk profile and dialplan entry, then verified 20 remaining node channels for a three-way route through the saved FreeSWITCH peer profile. Local liveness returned 200 and readiness returned 503. [API status](API_IMPLEMENTATION_STATUS.md) · [Browser evidence](../.local/workspace-ui/authenticated-routes.json) · [Desktop preview](../.local/workspace-ui/three-way-preview-1440.png) · [Mobile preview](../.local/workspace-ui/three-way-preview-390.png)

## Sidebar and workspace selection · 3 December 2026

Desktop and mobile navigation now present 33 distinct destination icons. The shared shell omits the lab badge and organization card. It automatically uses the existing verified membership selection. Administrators with multiple memberships can switch from the profile menu. Agent and supervisor consoles offer a workspace selector when more than one membership exists. Simulation and freshness labels remain beside the relevant operational data. TypeScript, the production build and all 14 frontend tests passed. [Desktop dashboard](../.local/workspace-ui/authenticated-admin-1440.png)

Chrome verified 33 distinct sidebar symbols, desktop and mobile navigation, 59 authenticated screens at six widths and 245 responses against OpenAPI. The empty test database also exercised the recording registration prerequisite. [Route results](../.local/workspace-ui/authenticated-routes.json)

## Bamisoro-inspired workspace · 3 December 2026

The React shell, login, signed-in dashboard and guest console now use the reference-based design system. Module tables, forms, filters, dialogs, search, notification and account controls share the new surface and interaction tokens. The signed-in dashboard groups its five KPIs, call trend, service probes, staffing distribution, audit history and configured inventory using the existing organization APIs. [Design decisions and comparison](../DESIGN.md) · [Dashboard before and after](../.local/phase02/design-final/dashboard-comparison.png) · [Mobile dashboard](../.local/phase02/design-final/dashboard-390.png) · [Sign-in](../.local/phase02/design-final/login-1440.png)

The final signed-in Chrome run exercised 59 screens at seven widths from 390 to 1920 px, with 413 layout checks and 413 single-page-scroll checks. It validated 270 Laravel responses across 53 operation/status combinations with no unexpected browser errors. Separate dashboard and login captures cover 1920×1080, 1440×900, 1366×768 and 390×844. Browser checks exercised cookie login, CSRF, role navigation, membership failure and recovery, creation, edits, revocation and logout with isolated PostgreSQL. [Browser record](../.local/phase02/design-final/authenticated-routes.json) · [Reports](../.local/phase02/design-final/authenticated-admin-reports-1440.png) · [API keys](../.local/phase02/design-final/authenticated-admin-api-keys-1440.png)

TypeScript, the Vite production build, 14 React-side tests, four shared contract checks, 73 Laravel feature/unit tests and 45 PostgreSQL integration tests passed. Integration validation covered 646 responses and 183 successful operations. The router matched all 186 published operations. Loopback liveness returned 200 and dependency readiness returned 503. Redis verification, native inventory, retention approval and formal release gates remain open.

## Organization API keys · 3 December 2026

Access → API Keys supports issuing a scoped credential, updating its grants without rotating the secret and revoking it. The UI shows 49 permission choices across 16 groups. The 27 enabled grants authorize 34 local operations. The remaining 22 have no supported key-authorized action. New scoped credentials reveal the secret once and accept either documented authentication header. Existing summary credentials retain their original scope and expiry until explicitly changed. A forward migration added a nullable display prefix to the development and isolated test databases.

PHPUnit passed 73 feature/unit tests and 45 PostgreSQL integration tests. The contract validator checked 646 Laravel responses with successful examples across 183 operations. Separate loopback checks verified the served OpenAPI, liveness (200), readiness (503) and rejection of a call-control read without a key (401). TypeScript and the production build passed, along with 14 frontend tests and four shared contract checks. Redis verification and release approval remain open. [API registry](API_IMPLEMENTATION_STATUS.md) · [Reference comparison](MORPHEUS_MODULES.md)

Chrome exercised the API documentation dialog, named credential creation, grant editing and revocation against isolated PostgreSQL. The permission-editor capture precedes issuance. PHP lint passed on 192 application, route, migration and test files. The router check matched all 186 published operations, including 87 CSRF-protected writes. [Permission editor screenshot](../.local/api-keys/permissions.png)

## Graphite operations dashboard · 3 December 2026

The administrator dashboard now groups call KPIs, telephony inventory, seven-day traffic and recent calls separately from staffing, campaign publication, health and compliance. The sidebar and top bar share the new compact theme. The chart and its accessible daily table use the same organization observations. Synthetic provider readings show freshness. Native channel counts and queue depth have no verified live source. [Dashboard design](../DESIGN.md)

TypeScript and the production build passed. The test run passed 14 frontend tests, four shared contract checks and OpenAPI validation on 98 paths. Chrome exercised the authenticated dashboard against isolated PostgreSQL at 1440, 1280, 1024 and 390 px, including keyboard chart switching, empty and populated states, theme switching, audit tabs and single-page scrolling. The guest and foundation checks passed at six widths. The development API returned 200 for liveness and 503 for dependency readiness. [Desktop](../.local/command-center/dashboard-1440.png) · [Laptop](../.local/command-center/dashboard-1280.png) · [Mobile](../.local/command-center/dashboard-390.png)

## Morpheus workflow parity · 3 December 2026

The local dashboard, report directory, campaign editor, lead search, vendor register, Audio Library and Soundboards now cover additional workflows observed in the authorized reference or identified in the earlier module comparison. The [comparison](MORPHEUS_MODULES.md) distinguishes database-backed workflows, synthetic replays, related local views and native capabilities. The [published contract](API_IMPLEMENTATION_STATUS.md) covers 151 operations across 98 paths. Reviewed additive migrations introduced campaign revision options and local audio storage and slot ordering on both the development and isolated test databases.

Chrome verified 59 signed-in screens at six widths, passing 354 layout checks and 354 single-page scroll checks. It validated 353 local HTTP responses across 75 OpenAPI operation/status combinations with zero unexpected browser errors. Campaign revisions, agent timesheets, report replays and synthetic audio workflows were exercised against isolated PostgreSQL. PHPUnit passed 73 feature/unit tests and 44 PostgreSQL integration tests. PHP lint passed on 200 files. TypeScript, 14 frontend tests, four shared fixture checks and the production build passed. [Browser results](../.local/phase02/reference/authenticated-routes.json) · [Campaign editor](../.local/phase02/reference/campaign-trunk-settings.png) · [Desktop reports](../.local/phase02/reference/authenticated-admin-reports-1440.png) · [Mobile reports](../.local/phase02/reference/authenticated-admin-reports-390.png)

## Compact module layouts and dashboard · 3 December 2026

The 33 primary destinations and 26 additional signed-in screens use the compact navigation, form, table and action styles. The dashboard combines a seven-day UTC call chart and recent activity with staffing, service health and compliance. Configuration registers show server totals and label page-specific metrics. Desktop navigation shares the page scrollbar. Opening a dialog or the mobile menu locks the background.

The local frontend and proxied Laravel health endpoint returned HTTP 200. Dependency readiness returned 503 with Redis verification open. TypeScript and the production build passed, along with 14 frontend tests, four shared fixture checks and OpenAPI validation across 94 paths. Native PHP lint passed on 190 files. PHPUnit passed 73 feature/unit tests and 38 isolated PostgreSQL integration tests. [Design system](UI_DESIGN_SYSTEM.md) · [Desktop dashboard](../.local/phase02/operations/authenticated-admin-1440.png) · [Mobile dashboard](../.local/phase02/operations/authenticated-admin-390.png) · [Mobile navigation](../.local/phase02/operations/mobile-navigation-390.png)

Chrome passed 354 layout and nested-scroll checks across 59 signed-in screens at 390, 768, 1024, 1280, 1440 and 1920 px. The final run validated 331 local API responses across 69 operation/status combinations and reported zero unexpected console or page errors. The separate fixture run passed keyboard, chart, table and theme interactions. [Browser results](../.local/phase02/operations/authenticated-routes.json) · [Mobile sign-in](../.local/phase02/operations/login-390.png)

## Morpheus module alignment · 3 December 2026

The admin sidebar matches the 33 destinations observed in the authorized reference account. Existing local workflows are available from workspace search and the profile directory. The configuration catalog and cross-list search add five API operations and one table through an additive migration applied to both verified PostgreSQL profiles. The API now exposes 144 operations. [Module scope and differences](MORPHEUS_MODULES.md) · [Menu map](FRONTEND_ARCHITECTURE.md#route-inventory)

The Laravel feature/unit suite passed 73 tests. The isolated PostgreSQL suite passed 38 tests with OpenAPI response validation enabled (1,618 assertions). All 14 frontend tests and four shared fixture checks passed. TypeScript, the production build, and native PHP lint passed. The signed-out lab passed six-width fixture, keyboard, theme, search and real health-probe checks. Liveness returned 200 and readiness returned 503 with the Redis gate open.

Chrome verified all 33 primary destinations plus 26 retained local destinations at six widths (354 layout checks). The run validated 331 HTTP responses against OpenAPI with no schema or browser errors. It saved a script and selected it in the agent console, then created a synthetic voicemail, marked it heard and verified both inbox filters. [Route evidence](../.local/phase02/modules/authenticated-routes.json) · [Desktop dashboard](../.local/phase02/modules/authenticated-admin-1440.png) · [Mobile inbox](../.local/phase02/modules/authenticated-admin-voicemail-390.png)

## Compact dashboard and login · 3 December 2026

The desktop dashboard places call history beside staffing and provides permission-aware links to monitoring and reports. Shared register screens use compact toolbars, striped data rows and labeled actions. The standalone login uses a locally bundled headset image and adapts to a narrow screen. The redesign is confined to the frontend.

Chrome checked 33 authenticated destinations at six widths (198 layout checks), validated 231 local API responses against OpenAPI and exercised sign-in, role navigation, draft editing and sign-out on the isolated test database. All 14 frontend tests and four shared fixture-contract tests passed. TypeScript and the production build passed. Offline replay, keyboard controls, dark mode and live loopback probes were exercised separately. The health probe returned 200 and the readiness probe returned 503 with the Redis gate open. [Route evidence](../.local/phase02/compact/authenticated-routes.json) · [Desktop dashboard](../.local/phase02/compact/authenticated-admin-1440.png) · [Dark dashboard](../.local/phase02/compact/dashboard-dark-1440.png) · [Mobile login](../.local/phase02/compact/login-390.png)

Native PHP lint passed on 185 files. Both the configured PHPUnit suite and the separate PostgreSQL integration suite exited successfully.

## Contact center navigation · 3 December 2026

Agents and Account now have independent menus. Campaign Details and Campaign Settings have separate routes. Live Monitoring, Reports and Recordings each have a top-level category. Admin contains Carriers (Trunks), Carrier Settings, Phones and Servers. The carrier selector accepts local trunk records, while phones and servers have their own scoped inventories. The revised menu and role-specific directory reuse the existing Laravel API, policies and database schema. [Menu map](FRONTEND_ARCHITECTURE.md#route-inventory) · [Chrome route evidence](../.local/phase02/navigation/authenticated-routes.json)

Chrome verified 33 signed-in destinations at six widths (198 layout checks), 231 real API responses and the category assignments. Campaign and trunk drafts were saved through their settings routes. Phones and servers were created in their own inventories and excluded from the carrier selector. All 14 frontend tests, TypeScript checking and the production build passed.

## Earlier contact center interface correction · 3 December 2026

The standalone sign-in, administration panel, simulated agent station and supervisor console are implemented locally. The root chooses the interface from the authenticated platform role. Operators and auditors retain access to their permitted modules through a separate directory. The offline fixture overview is at `/lab`.

Chrome exercised 29 protected screens across six viewport widths, plus standalone login at desktop and mobile sizes. It verified real Sanctum login/logout, role landings, restricted navigation, membership loading/error recovery, administrative workflows, local agent rehearsal and private monitoring reconnect. PostgreSQL integration coverage, the 139-operation API contract and both schema profiles passed verification. The existing 47 tables, 19 migrations and canonical ticket acceptance criteria are preserved. [Audit and reproducible evidence](PHASE02_AUDIT.md) · [Native feature parity and gaps](VICIDIAL_FEATURE_PARITY.md) · [Screenshot comparisons](../.local/phase02/index.html)

Current release gates include approved Redis, native VICIdial inventory and licensing, retention decisions, hosted CI and formal approval. Local verification establishes the behavior of the application and synthetic provider only.

## M01 readiness

| Ticket | Verified locally | Outstanding |
|---|---|---|
| M01-T01 · Repository and architecture | Architecture reviewed. PHP/Composer lock and native toolchain, modular boundaries, React production build, secret exclusions and local tests verified. | Hosted CI, linked PR and formal sign-off. |
| M01-T02 · Local infrastructure | Both PostgreSQL profiles verified independently. Additive migrations applied, repeated successfully. Real HTTP liveness 200 and degraded readiness 503. Local file cache and sync queue tested. | Approved persistent Redis, healthy readiness and worker outage/recovery. |
| M01-T03 · API conventions | OpenAPI 3.1, JSON envelopes, error responses, UUID correlation, real HTTP checks and React probe consumption passed. | T02 acceptance and review evidence. |

The [original M01 readiness review](M01_READINESS_REVIEW.md) and [backend verification runbook](M01_BACKEND_VERIFICATION.md) retain the clean-source rehearsal and the foundation-only baseline. The results below apply to the expanded application.

## Local implementation by module

| Module | Implemented | Verification boundary |
|---|---|---|
| M02 Identity and access | Sanctum first-party sessions, CSRF, expiry, revocation, platform roles and queryable redacted audit. | Local authentication and permission tests passed. Hosted review is outstanding. |
| M03 Organizations and teams | Organizations, branches, teams, membership roles and versioned settings. | Membership, platform permission and resource scope are enforced together. |
| M04 Provider adapter | Capability matrix, deterministic read adapter, observation normalization and fixture errors. | Native revision, license and supported read interfaces require authorized inventory. |
| M05 Agent management | Organization registry, unique provider mappings and observed status transitions. | State input is simulated. Native agent sessions remain unverified. |
| M06 Compliance | Consent evidence, revocation, DNC, eligibility reasons and restricted retention review. | Jurisdiction approval and authorized erasure rules remain open. Missing policy denies contact. |
| M07 Lead and list management | Lists, custom fields, scoped lead changes, CSV preview/apply, quarantine and reconciliation. | Provider comparison uses an independent fixture. |
| M08 Campaign management | Scoped campaigns, versioned draft, validation, independent approval and publication history. | Publication changes local desired state. Provider comparisons are simulated. |
| M09 Call history | Correlation, legs, duplicate/late events, stable timelines and scoped history. | All call observations are synthetic. |
| M10 Inbound and IVR | Destination and queue registries, validated menu graphs and inbound history. | Preview checks loops, fallback and ownership. Source activity is simulated. |
| M11 SIP and carrier inventory | Carrier metadata, opaque references, versioned configuration and discrepancy review. | No SIP login, registration or native configuration activation. |
| M12 Routing policy | Scoped, versioned policy drafts, validation and deterministic route previews. | Simulates policy decisions against local approved destinations. |
| M13 Dialing domain | Capability inventory, guarded simulation and historical outcomes. | No dialer scheduler, provider connection or call-control capability. |
| M14 Callbacks and dispositions | Timezone-aware callback records, disposition history and transactional opt-out suppression. | Uses synthetic subject/call references. Eligibility still requires M06 policy. |
| M15 Recordings and QA | Metadata, private expiring grants, versioned QA reviews and controlled sample playback. | Only a generated calibration sample is available. The external media store is unverified. |
| M16 Live monitoring | Freshness-aware scoped snapshot and private Reverb/Echo invalidations with reconnect. | WebSocket transport verified on loopback. Event sources are synthetic. Fleet scaling remains open. |
| M17 Reporting and analytics | Daily metrics, timezone windows, reconciliation, authorized expiring aggregate exports and replay. | Local queue dispatch verified. Redis worker persistence and restart remain open. |
| M18 Billing and rates | Immutable rate versions, usage reconciliation and explicit currency/rounding. | Uses synthetic usage. External invoicing and settlement are outside the local workflows. |
| M19 Integrations | Scoped revocable API clients, local signed event receipts and CRM mapping previews. | Delivery is simulated in process. External account, credential and delivery acceptance remain open. |
| M20 System administration and release | Private health/settings, correlated alerts, security review, restore drill and release runbook. | Native restore passed. Release authority, external alerting and operational targets remain open. |

## Remaining tickets and review states

The canonical files and local mirror match the original archive on module and ticket IDs, titles, goals, dependencies, acceptance criteria and all 315 checklist items. The following are primary ticket states. Hosted review and a linked PR remain open for every ticket.

| Primary state | Count | Tickets or scope |
|---|---:|---|
| Locally verified | 36 | Local acceptance evidence is recorded per ticket in the canonical register. |
| Simulated | 15 | M04-T02/T03, M05-T02/T03, M07-T03, M08-T03, M09-T02, M10-T02/T03, M11-T02, M12-T02, M13-T02, M15-T01/T02 and M19-T02. |
| In review | 8 | M01-T01, M12-T03, M13-T03, M16-T01/T02/T03 and M20-T03/T04. |
| In progress | 2 | M06-T04 needs approved retention/deletion policy. M13-T01 needs verified native mode inventory. |
| Blocked | 2 | M01-T02 requires real Redis. M04-T01 requires an authorized native revision/license inventory. |
| Formally completed | 0 | Formal completion requires the original definition of done. |

## Database and infrastructure

- PostgreSQL holds 47 application and infrastructure tables with 19 migration receipts, including the original foundation migration. The 18 subsequent migrations introduced identity, directory, compliance, registries, observation history, reports and administration. The call-history follow-up added direction and queue code. M04 and M16 use earlier storage. Inspect the [actual migrations](../backend/database/migrations) and [schema ownership](architecture/DATABASE_ARCHITECTURE.md).
- Both the existing development database and the separate restricted PostgreSQL test profile passed catalog checks. Only reviewed forward migrations ran. Database sessions use UTC and organization-specific reporting applies the requested timezone.
- The PostgreSQL 18.4 restore rehearsal used disposable loopback source/destination clusters. It recovered all 47 tables, 19 ledger entries and a linked synthetic organization/branch, with zero users copied. Column, constraint and ledger fingerprints matched. The observed 18.8 seconds includes setup. Production recovery objectives remain open. [Recovery runbook](OPERATIONS_AND_RELEASE.md)
- The development database login has superuser privileges. The role transition plan identifies a schema/migration owner and a restricted runtime identity. Cluster role changes require the database operator. [Restricted role plan](KNOWN_ISSUES.md)
- Native private Reverb serves the development workspace on loopback port 18085. Echo receives a session- and organization-scoped refresh signal. Protected HTTP snapshots supply the actual visible records. Redis remains unavailable. [Frontend runtime](FRONTEND_ARCHITECTURE.md)

## Verification ledger

| Check | Observed result |
|---|---|
| Runtime and locks | Herd PHP 8.5.13, Composer 2.11.2, Node 24.18.0 and npm 11.16.0. Composer strict validation and 19 platform checks passed. Laravel 13.45.0, Sanctum 4.5.0, Reverb 1.14.0 and Predis 3.8.0 are locked. |
| Native Laravel suites | PHPUnit 12.5.45 passed 73 unit/feature tests with 220 assertions and 37 isolated PostgreSQL/HTTP tests with 820 assertions. Total 110 tests and 1,040 assertions. Zero failures, errors or skips. |
| PHP syntax | Native PHP lint passed 187 application, test, entry point and infrastructure files. |
| JavaScript | 14 frontend tests and four cross-project fixture tests passed. Strict TypeScript and the Vite production build passed. |
| Contracts | All 139 operations across 91 paths matched registered routes. OpenAPI 3.1 validated for 14 response examples and the raw document. The served bytes, source and Artisan export matched SHA-256 `9c38b8ba5d50c2b3a21b2bac00154d38ca64d1c31abcc5aa5926b7b6ba7642f1`. |
| Actual administrative responses | The opt-in PostgreSQL/HTTP suite passed 37 tests with 1,196 assertions. It checked 375 actual responses across 257 operation/status combinations. Every one of the 136 authentication and domain operations returned at least one successful response matching its schema. The three public foundation operations have separate HTTP checks. |
| Authorization contract | Five public/bootstrap operations, 133 session operations, one stateless bearer operation and 78 CSRF-protected writes passed route/middleware reconciliation. |
| Live foundation HTTP | Nine checks passed, including liveness 200, readiness 503, raw Swagger-compatible JSON 200, unexpected input 422 and routing errors 404/405. |
| Private channel and identity | Real loopback login, CSRF denial, logout, revocation, expired session denial, private channel authorization, refresh delivery and reconnect verified with synthetic accounts. |
| Dependency advisories and secrets | Composer and both npm lock audits returned zero known advisories. A separate scan found zero private configuration value matches across 335 versionable paths and 60 logs. Environment files, dependencies, caches, temporary databases, archives and duplicate task directories passed exclusion checks. [Security review](SECURITY_VERIFICATION.md) |
| Browser | The current Chrome sweep checks 29 protected destinations at six widths (174 layout checks), plus independent desktop/mobile sign-in. Role landings, membership recovery, domain transactions, table controls, tabs and Reverb reconnect were exercised. See the [per-screen audit](PHASE02_AUDIT.md) and [response counts](../.local/phase02/after/authenticated-routes.json). |

Route/permission inventory covers the full registered operation set. The browser count measures the responses actually observed during those workflows. The [API implementation register](API_IMPLEMENTATION_STATUS.md) identifies every source fragment and route family.

## Frontend screens

| Area | Screens and behavior |
|---|---|
| Workspace and access | Guest synthetic overview, signed-in organization overview, login, my access, users/roles, audit trail and foundation health. |
| Administration | Organizations, branches, teams, memberships, organization settings, private system metrics/settings, billing and rates, integration clients/deliveries/mappings. |
| Operations | Agents, campaigns, leads/lists/imports, consent/DNC, historical calls, inbound/IVR, carrier inventory, route policies, dialing simulation, callbacks and dispositions. |
| Review | Recording metadata and QA, private monitoring, reports and expiring CSV exports. |

The design uses local fonts, Tailwind tokens, shared forms and tables, light/dark modes, visible data sources and permission-aware navigation. Screenshots are local browser artifacts. [Desktop overview](../.local/phase02/after/authenticated-admin-1440.png) · [Mobile campaign management](../.local/phase02/after/authenticated-admin-campaigns-390.png) · [Dark guest overview](../.local/workspace-ui/overview-dark.png). [Design system](UI_DESIGN_SYSTEM.md) · [Frontend architecture](FRONTEND_ARCHITECTURE.md)

## Run locally and remaining gates

Use separate PowerShell terminals in `backend` and `frontend`. Start Laravel with `php artisan serve --host=127.0.0.1 --port=8000`, Vite with `npm.cmd run dev` and the configured private stream with `php artisan reverb:start --host=127.0.0.1 --port=18085 --no-interaction`. Use `php artisan identity:create-lab-user` interactively for a synthetic account when needed. The [root guide](../README.md) covers the existing Herd toolchain, dependency installs, private configuration, migrations and tests.

[Workspace](http://127.0.0.1:5173/) · [Sign in](http://127.0.0.1:5173/sign-in) · [Foundation console](http://127.0.0.1:5173/foundation) · [Liveness](http://127.0.0.1:8000/api/v1/health) · [Readiness](http://127.0.0.1:8000/api/v1/ready) · [OpenAPI](http://127.0.0.1:8000/api/v1/openapi.json)

Remaining external work includes real Redis, approved native inventory/licenses, jurisdiction and privacy decisions, protected media storage, externally authorized integration delivery, production monitoring/recovery targets and hosted review. Telephony and external delivery remain synthetic. The workspace has no prior Git commit baseline. Hosted CI, linked PRs, deployment and formal release approval are deferred. [Known issues](KNOWN_ISSUES.md) · [Implementation plan](IMPLEMENTATION_PLAN.md) · [Development log](DEVELOPMENT_LOG.md)
