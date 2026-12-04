# Contact center design system

Custom Dialer is a local operations console. The overview identifies the data source, shows traffic and staffing together, and keeps system health one navigation step away. Administrators share the same shell for directory, inventory, simulation and review tasks.

## Foundations

Register editors open as full pages. The heading carries Cancel and Save, with section tabs directly above the compact field grid. Mobile layouts use one column. Numeric and text controls have visible boundaries and keyboard focus. Switches communicate both state and position. [Mobile editor](../.local/workspace-ui/pause-code-behaviour-390.png)

| Element | Implementation |
| --- | --- |
| Typography | Self-hosted variable Inter with Segoe UI/system fallbacks. Use tabular figures for counts and time. Use Cascadia Code/Consolas for machine identifiers and raw probe output. |
| Dashboard surfaces | Dark surfaces follow the supplied Bamisoro reference. The explicit light preference uses light surfaces and violet actions. |
| Identity and actions | Violet identifies the monitoring action, selected destination and call trace. Inventory and observation totals have separate visual groups. |
| States | Health and incident colors accompany text and observation freshness. |
| Space and shape | The dashboard uses a 212 px desktop rail, a 52 px toolbar, individual KPI tiles and 8 px panel corners. |

The [dashboard design specification](../DESIGN.md) defines its tokens, chart, navigation and table patterns.

The console palette, Tailwind utilities and base components are in [design-system.css](../frontend/src/design-system.css). [Operations styling](../frontend/src/operations.css) defines base density and scrolling. The [workspace presentation](../frontend/src/workspace-design.css) supplies navigation, controls, charts, forms, authentication and shared module surfaces. All fonts, icons and styles ship with the frontend build.

## Interaction patterns

- The document owns vertical scrolling. Expanded desktop navigation grows with the page. An open dialog locks the background and scrolls its own content. Wide tables and long-period plots scroll horizontally within their panel.
- Five KPI tiles show observed call volume, talk time, campaigns and the availability of native channel telemetry. A separate panel contains configured inventory. Recent calls paginate the ten latest directional observations. Day and month counts use the organization timezone.
- At desktop sizes, call volume sits beside service health. Agent distribution and audit activity occupy the next row. Campaigns, inventory and compliance follow the call ledger. The trend and keyboard-accessible table expose the same seven UTC daily counts, including zero.
- Configuration summaries use the server total and metrics derived from the loaded records. When the server paginates results, the label identifies any page-level calculation.

- The sign-in form has its own layout with a bundled headset photograph. Desktop places the photograph beside the form. At phone widths it becomes a shallow banner above the fields. The theme toggle and password visibility control are available in both layouts.

- Use the sidebar for known destinations or **Ctrl+K** to search accessible pages. The compact rail keeps icon titles. On mobile, **Open navigation** opens a dialog with the same destinations. The workspace picker only offers memberships returned for the signed-in user.
- Put the current task in one page heading. Group supporting information under descriptive section headings. Use the primary button for a permitted change. Destructive identity actions identify the account and require confirmation.
- Use the shared [form and status components](../frontend/src/ui.tsx). Inputs have visible labels. Identity forms use React Hook Form and Zod, map validation errors to fields and guard dirty navigation. Native dialogs support Escape and restore focus. Buttons expose keyboard focus. Use short error text and an explicit retry where the operation can be retried.
- The [data table](../frontend/src/DataTable.tsx) supports search across column values, ascending and descending accessible headers, an optional domain filter, visible columns, page selection, record IDs and page movement. A module can supply an authorized batch action. An empty result distinguishes an empty register from a search with no matches. On narrow screens the table has its own horizontal scroll region.
- Fixture dates and chart bins derive from the selected synthetic ledger. The authenticated call chart uses UTC days returned by the API. A zero count represents an observed zero. Missing permission or an unavailable series has its own state. The monitor shows the age of a provider sample separately from WebSocket subscription status.

## Responsive and browser evidence

The shell expands on wide displays, reduces padding around 1200 px, moves category navigation into a dialog at 1000 px. Mobile metric tiles use two columns, then each chart and table takes its own row. Reduced-motion preferences disable nonessential animation.

The native Chromium run covers 1920, 1440, 1280, 1024, 768 and 390 px. It checks accessible navigation, chart and date controls, column configuration, paging, theme toggling, fixture replay and actual local foundation probes. The offline overview at `/lab` runs with zero API requests while signed out. Generated local screenshots and the machine-readable result live under [workspace UI evidence](../.local/workspace-ui/). Reproduce them with `npm.cmd run test:browser -- --live` after building the frontend. The authenticated checks and their boundaries are documented in [frontend architecture](FRONTEND_ARCHITECTURE.md).


The authenticated sweep uses the same six widths for every available destination. It checks that the document fits the viewport, visible header controls and page headings remain reachable, and only individual data regions can scroll horizontally. Long identity strings wrap within their detail cells. The captured signed-in [desktop dashboard](../.local/phase02/operations/authenticated-admin-1440.png), [mobile dashboard](../.local/phase02/operations/authenticated-admin-390.png) and [mobile campaign management screen](../.local/phase02/operations/authenticated-admin-campaigns-390.png) use the isolated test organization.
