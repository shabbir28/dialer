# Frontend architecture

## Reference detail workflows

Lead list, queue and DID editors derive tab names, field choices and scoped lookup labels from the resource settings contract. Server validation checks membership, references and revision numbers on save. The preview evaluates synthetic input locally. The Roles editor saves module grants and assignments through the owner-scoped API. In User Groups, Dialer permissions opens the roles assigned to the selected team. [Resource settings contract](../backend/resources/openapi/modules/resource-settings.json) · [Access role contract](../backend/resources/openapi/modules/access-roles.json)

The 33 primary administration destinations follow the reference sidebar order. SIP profile and capacity tools open from their inventory pages. Saved-record editors use `?new=1` or `?edit=ID&version=N`, restore the selected record after refresh and report stale revisions. The IVR editor retains the full graph when it cannot be represented as one menu with digit and fallback routes. The softphone uses the current member's scoped extension endpoint. CID response samples run in the browser against a saved mapping. [Per-screen comparison](MORPHEUS_MODULES.md)

Reports opens a searchable directory. The selected report survives browser navigation in the report query parameter. Agent time views use the scoped report API. Replay views run only after a named synthetic scenario is selected. Campaign options share one field catalog with Laravel validation and belong to a specific revision. Uploading and playing training audio goes through organization-scoped media APIs. [Reference coverage](MORPHEUS_MODULES.md)

## Runtime and source selection

Vite serves a standalone React/TypeScript client on Windows loopback. Tailwind and semantic CSS variables style the shell. The build bundles Inter, Lucide, React Router, TanStack Query, React Hook Form and Zod locally. Direct refreshes of registered routes use the SPA fallback. The development and preview proxies forward `/api/v1/` to Laravel on `127.0.0.1:8000`. An isolated browser test can substitute its own ephemeral loopback upstream. No provider host or credential is supplied to React.

| Surface | Source and scope |
| --- | --- |
| Offline lab overview at `/lab` | Deterministic in-memory agents, campaigns and call events. Traffic charts and summary counts are computed from those events. A source label identifies preview data. |
| System health at `/foundation` | Default in-memory OpenAPI fixture replay. Selecting **Local Laravel API** requests liveness and readiness. Each probe has an independent request ID, status and response view. Leaving live mode cancels pending reads. |
| Sign-in at `/sign-in` | Standalone AuthLayout with Sanctum sessions, CSRF, email and password validation, password visibility and pending/error feedback. |
| Agent station at `/agent` | Separate AgentLayout. One synthetic assignment, a script, status, call-state preview, notes and disposition. Exercise state is cleared on organization change or leaving the station. |
| Supervisor console at `/supervisor` and `/supervisor/reports` | Separate SupervisorLayout with authorized Reverb monitoring and operational reports. |
| Administration at `/admin` | Authorized organization overview endpoint. Counts, seven UTC call days, staffing states and activity come from stored local data. Missing permissions or unavailable data produce explicit unavailable states. |
| Private module routes | First-party Laravel JSON APIs. Each query is scoped to the applicable user and organization. Role checks determine visible actions. Laravel policies and membership checks enforce access. |
| Live monitoring at `/monitoring` | An authenticated HTTP snapshot of recent committed M05/M09 observations plus M04 provider freshness. Echo receives private Reverb invalidations and requests a new snapshot. A 30-second refresh also covers interruption. |

## Navigation, session and cache lifecycle

The root selects the interface by authenticated platform role. Administrators land at `/admin`, operators at `/agent` and auditors at `/supervisor`. Existing module URLs remain addressable. Operators and auditors reach their permitted modules through `/tools`. Laravel enforces the action and organization scope.

[App.tsx](../frontend/src/App.tsx) builds the shell and data router. Each `src/modules/<module>/workspace.tsx` registers an array of typed page descriptors. Set the path, title, navigation group, Lucide icon and component. Set `permission`, `authenticated` and `requiresOrg` as applicable. Navigation, search and deep-link guards use the same descriptors. The public shell defers the module registry and protected feature code until a session or direct route needs them. Identity and validation load independently. Monitoring loads Echo/Pusher on entry.

[WorkspaceProvider.tsx](../frontend/src/WorkspaceProvider.tsx) loads the session and membership pages, validates the selected organization, and clears query data on session and scope changes. Organization pages remount when the actor or organization changes, clearing local selection, drafts and open detail views. Platform pages remount on actor changes. A session marker and selected organization ID live in session storage. The HttpOnly session cookie stays in the browser cookie jar. Theme and sidebar preference live in local storage.

[workspace-api.ts](../frontend/src/workspace-api.ts) accepts only versioned same-origin routes on a loopback host. Mutations send the decoded first-party CSRF cookie in the request header. Requests use cancellation signals, a timeout, same-origin credentials and no-store semantics. Successful responses require matching header and envelope request IDs. An expired session clears React state. The browser maps HTTP errors to safe user-facing messages and recognized validation fields. The authoritative resource and response definitions are in [OpenAPI](../backend/resources/openapi/v1.json).

## Monitoring

Laravel Reverb and Echo use a private channel scoped to one organization and one session. The server signs subscription requests only after authenticating the session and verifying both permission and current organization membership. The broadcaster emits a versioned refresh signal after committed agent/call writes. Displayed records come from a fresh protected read. Reconnect triggers a full snapshot. The broadcaster checks current organization membership, actor status, the encrypted session’s authenticated actor, revocation generation, idle lifetime and absolute deadline for every recipient. The monitor shows subscription state, snapshot time, provider sample freshness and chronological events. The local mock sample can legitimately be stale while the socket is connected.

The WebSocket address is fixed to loopback. An operator supplies independent `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` and optionally `REVERB_PORT` in the ignored backend environment. Laravel passes only the client key, port and session-bound channel to an authorized browser. Start the native server from `backend` using `php artisan reverb:start --host=127.0.0.1 --no-interaction`. An unconfigured socket leaves authorized snapshot reads available. Development uses one server and does not enable Redis scaling.

## Verification

| Command in frontend | Coverage |
| --- | --- |
| `npm.cmd test` | Fixture scenarios, local probe parsing, cancellation, aggregate consistency, table projections, request path constraints and CSRF parsing. |
| `npm.cmd run build` | Strict TypeScript and optimized Vite build. |
| `npm.cmd run test:browser -- --live` | Six viewport sizes, responsive controls, offline behavior and local probes. Requires a local Laravel server at port 8000. |
| `npm.cmd run test:identity-browser` | Actual Sanctum login/logout, identity administration, revoke/deactivate, permission-aware navigation and audit search. |
| `npm.cmd run test:monitoring-browser` | A genuine native Reverb socket, protected subscription, version-only invalidation, committed snapshot update, socket loss and recovery. |
| `npm.cmd run test:domains-browser` | Synthetic domain transactions exercised through the browser against a real Laravel HTTP session. |
| `npm.cmd run test:routes-browser` | Crawl authenticated sidebar destinations at six widths. Check reachable headings and header controls, contained document width, browser errors, actual JSON schemas and request-ID correlation. |

The authenticated suites create a temporary browser profile and randomly named synthetic identities, bind temporary native servers to loopback, and verify the PostgreSQL test database identity before writing. They clean up only the fixture records belonging to the run. Test evidence records route templates and status counts. Follow [frontend setup](../frontend/README.md) and [design system](UI_DESIGN_SYSTEM.md) for startup and local screenshot locations.

## Route inventory

The authenticated sidebar follows the module names and ordering observed in the authorized Morpheus Pulse administration interface. The local design, sign-in, API clients and PostgreSQL data remain independent. The menu describes the modules visible to the reference account. Other account roles can expose a different set.

| Menu | Destinations in order |
|---|---|
| Dashboard | Operations overview |
| Reports | Reports |
| Campaigns | Campaigns |
| Lists & DNC | Lead Lists, Do Not Call, Blacklist |
| Search Lead | Organization-wide synthetic lead search |
| Lead Vendors | Lead Vendors |
| Outbound | Caller ID Sources, Transfer Destinations, Remote Agents, SIP Trunks, Extensions |
| Inbound | Numbers, IVR, Queues, Conferences, Voicemail |
| Access | Users, Roles, API Keys, User Groups |
| Settings | Dial Patterns, Audio Library, Soundboards, Time Conditions, Scripts, Dispositions, Pause Codes, Custom Fields, Lead Filters, Softphone, Global Settings |

Five entries link directly to their screens and five expand into groups. The desktop sidebar and mobile navigation use the same menu and permission checks. Workspace search includes all locally authorized destinations. The profile menu opens the full directory at `/tools`, including the existing administration, health, audit, billing and simulation tools.

Select a campaign or trunk to open its versioned settings. Existing links to `/admin/campaigns/settings` and `/admin/carriers/settings` still work. SIP Trunks and Extensions use the existing carrier and endpoint inventories. Numbers, Queues and IVR open distinct views of the inbound register. The supervisor and agent consoles retain their dedicated routes.

Local scope and verification are documented in the [module comparison](MORPHEUS_MODULES.md). Rebuild the frontend and run `node frontend/tests/identity-browser.mjs --routes --domains` from the repository root to verify the authenticated screens.
