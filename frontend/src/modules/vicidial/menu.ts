/** The VICIdial admin menu: every sub-item of the real admin rail. A link either shows a native listing (`view`), opens the matching page of this app (`path`), or has no page yet. */
export type NativeView = 'users' | 'campaigns' | 'lists' | 'scripts' | 'filters' | 'groups' | 'remote'
export interface MenuLink { label: string; path?: string; view?: NativeView; group?: number; bar?: MenuLink[] }
export interface MenuSection { id: string; label: string; title: string; home: 'reports' | 'cards' | 'first'; links: MenuLink[]; top?: MenuLink[] }

/** The sub-navigation bar VICIdial shows under an admin item: every entry opens `path` (the app page behind it) or shows a notice. */
/** Only the first `real` entries have a page in this app; the rest (aliases, state call times, QC codes, ...) show a notice. */
const bar = (path: string | undefined, labels: string[], real = labels.length): MenuLink[] => labels.map((label, index) => ({ label, path: index < real ? path : undefined }))

export const vicidialMenu: MenuSection[] = [
  { id: 'reports', label: 'Reports', title: 'Server Stats and Reports', home: 'reports', links: [] },
  { id: 'users', label: 'Users', title: 'Users', home: 'first', links: [
    { label: 'Show Users', view: 'users' },
    { label: 'Add A New User', path: '/identity/users' },
    { label: 'Copy User', path: '/identity/users' },
    { label: 'Search For A User', path: '/identity/users' },
    { label: 'User Stats', path: 'report:agent-calls' },
    { label: 'User Status', path: '/monitoring' },
    { label: 'Time Sheet', path: 'report:timeclock' },
  ] },
  { id: 'campaigns', label: 'Campaigns', title: 'Campaigns', home: 'first',
    top: [{ label: 'Show Campaigns', view: 'campaigns' }, { label: 'Add A New Campaign', path: '/campaigns' }, { label: 'Copy Campaign', path: '/campaigns' }, { label: 'Real-Time Campaigns Summary', path: '/monitoring' }],
    links: [
      { label: 'Campaigns Main', view: 'campaigns' },
      { label: 'Statuses', path: '/disposition-codes' },
      { label: 'HotKeys', path: '/disposition-codes' },
      { label: 'Lead Recycle' },
      { label: 'Auto-Alt Dial' },
      { label: 'List Mix' },
      { label: 'Pause Codes', path: '/pause-codes' },
      { label: 'Presets' },
      { label: 'AC-CID' },
    ] },
  { id: 'lists', label: 'Lists', title: 'Lists', home: 'first', links: [
    { label: 'Show Lists', view: 'lists' },
    { label: 'Add A New List', path: '/leads' },
    { label: 'Search For A Lead', path: '/search-lead' },
    { label: 'Add A New Lead', path: '/leads' },
    { label: 'List Custom Fields', path: '/custom-fields' },
    { label: 'Copy Custom Fields', path: '/custom-fields' },
    { label: 'Add-Delete DNC Number', path: '/dnc' },
    { label: 'Load New Leads', path: '/leads' },
  ] },
  { id: 'scripts', label: 'Scripts', title: 'Scripts', home: 'first', links: [
    { label: 'Show Scripts', view: 'scripts' },
    { label: 'Add A New Script', path: '/agent-scripts' },
  ] },
  { id: 'filters', label: 'Filters', title: 'Filters', home: 'first', links: [
    { label: 'Show Filters', view: 'filters' },
    { label: 'Add A New Filter', path: '/lead-filters' },
  ] },
  { id: 'inbound', label: 'Inbound', title: 'Inbound', home: 'cards', links: [
    { label: 'Show In-Groups', path: '/queues', group: 0 }, { label: 'Add A New In-Group', path: '/queues', group: 0 }, { label: 'Copy In-Group', path: '/queues', group: 0 },
    { label: 'Show DIDs', path: '/numbers', group: 1 }, { label: 'Add A New DID', path: '/numbers', group: 1 }, { label: 'Copy DID', path: '/numbers', group: 1 },
    { label: 'Show Call Menus', path: '/ivr', group: 2 }, { label: 'Add A New Call Menu', path: '/ivr', group: 2 }, { label: 'Copy Call Menu', path: '/ivr', group: 2 },
    { label: 'Filter Phone Groups', group: 3 }, { label: 'Add Filter Phone Group', group: 3 }, { label: 'Add-Delete FPG Number', group: 3 },
  ] },
  { id: 'groups', label: 'User Groups', title: 'User Groups', home: 'first', links: [
    { label: 'Show User Groups', view: 'groups' },
    { label: 'Add A New User Group', path: '/user-groups' },
    { label: 'Group Hourly Report', path: 'report:group-hourly' },
    { label: 'Bulk Group Change', path: '/user-groups' },
  ] },
  { id: 'remote', label: 'Remote Agents', title: 'Remote Agents', home: 'first', links: [
    { label: 'Show Remote Agents', view: 'remote' },
    { label: 'Add New Remote Agents', path: '/remote-agents' },
    { label: 'Show Extension Groups' },
    { label: 'Add Extension Group' },
  ] },
  { id: 'admin', label: 'Admin', title: 'Administration', home: 'cards', links: [
    { label: 'Call Times', path: '/time-conditions', bar: [...bar('/time-conditions', ['Show Call Times', 'Add A New Call Time'], 2), { label: 'Show State Call Times', path: '/state-call-times' }, { label: 'Add A New State Call Time', path: '/state-call-times' }] },
    { label: 'Shifts', path: '/time-clock', bar: bar('/time-clock', ['Show Shifts', 'Add A New Shift']) },
    { label: 'Phones', path: '/phones', bar: bar('/phones', ['Show Phones', 'Add A New Phone', 'Phone Alias List', 'Add A New Phone Alias', 'Group Alias List', 'Add A New Group Alias'], 2) },
    { label: 'Templates', bar: bar(undefined, ['Show Templates', 'Add A New Template']) },
    { label: 'Carriers', path: '/carriers', bar: bar('/carriers', ['Show Carriers', 'Add A New Carrier', 'Copy A Carrier']) },
    { label: 'Servers', path: '/servers', bar: bar('/servers', ['Show Servers', 'Add A New Server']) },
    { label: 'Conferences', path: '/conferences', bar: bar('/conferences', ['Show Conferences', 'Add A New Conference', 'Show VICIDIAL Conferences', 'Add A New VICIDIAL Conference'], 2) },
    { label: 'System Settings', path: '/platform-settings' }, { label: 'Screen Labels' }, { label: 'Screen Colors' },
    { label: 'System Statuses', path: '/disposition-codes', bar: [...bar('/disposition-codes', ['System Statuses', 'Status Categories'], 2), { label: 'QC Status Codes', path: '/qa-reviews' }] },
    { label: 'Status Groups', path: '/status-groups' }, { label: 'CID Groups', path: '/cid-groups' },
    { label: 'Voicemail', path: '/voicemail', bar: bar('/voicemail', ['Show Voicemail Entries', 'Add A New Voicemail Entry']) },
    { label: 'Audio Store', path: '/audio-library' },
    { label: 'Music On Hold', path: '/music-on-hold', bar: bar('/music-on-hold', ['Show MOH Entries', 'Add A New MOH Entry']) },
    { label: 'VM Message Groups', path: '/vm-message-groups' }, { label: 'Settings Containers' }, { label: 'IP Lists' }, { label: 'Queue Groups', path: '/queue-groups' },
    { label: 'VICIdial Server Link', path: '/vicidial-link' },
  ] },
]

/** The Inbound home: four cards, each with its three actions (labels match the sub-items above). */
export const inboundCards: { title: string; actions: string[] }[] = [
  { title: 'Inbound Groups', actions: ['Show In-Groups', 'Add A New In-Group', 'Copy In-Group'] },
  { title: 'Inbound DIDs', actions: ['Show DIDs', 'Add A New DID', 'Copy DID'] },
  { title: 'Call Menus', actions: ['Show Call Menus', 'Add A New Call Menu', 'Copy Call Menu'] },
  { title: 'Filter Phone Groups', actions: ['Filter Phone Groups', 'Add Filter Phone Group', 'Add-Delete FPG Number'] },
]

/** The Reports home page: VICIdial's groups and report names. `path` is a page of this app or a `report:<id>` the workspace can run; a report without one opens a short notice. */
export interface ReportGroup { heading: string; reports: { label: string; path?: string }[] }
export const reportColumns: ReportGroup[][] = [
  [
    { heading: 'Real-Time Reports', reports: [
      { label: 'System Summary', path: 'report:system-summary' },
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Real-Time Main Report', path: '/monitoring' },
      { label: 'Real-Time Campaign Summary', path: '/monitoring' }, { label: 'Real-Time Whiteboard Report' },
    ] },
    { heading: 'Inbound and Outbound Calling Reports', reports: [
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Inbound Report', path: 'report:inbound-calls' }, { label: 'Inbound Report by DID' },
      { label: 'Inbound Service Level Report', path: 'report:inbound-sla' }, { label: 'Inbound Summary Hourly Report', path: 'report:calls-by-hour:inbound' },
      { label: 'Inbound Daily Report', path: 'report:calls-by-day:inbound' },
      { label: 'Inbound DID Report' }, { label: 'Inbound IVR Report' }, { label: 'Inbound Forecasting Report' },
      { label: 'Outbound Calling Report', path: 'report:calls-by-day:outbound' }, { label: 'Outbound Summary Interval Report', path: 'report:calls-by-hour:outbound' },
      { label: 'Outbound IVR Report' }, { label: 'Outbound Lead Source Report' }, { label: 'Fronter - Closer Report' },
      { label: 'Lists Pass Report' }, { label: 'Lists Campaign Statuses Report' }, { label: 'Called Counts List IDs Report' },
      { label: 'Campaign Status List Report' }, { label: 'Call History', path: '/call-history' }, { label: 'Recordings', path: '/recordings' },
    ] },
  ],
  [
    { heading: 'Agent Reports', reports: [
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Agent Time Detail', path: 'report:agent-time' }, { label: 'Agent Status Detail', path: 'report:agent-time' },
      { label: 'Agent Performance Detail', path: 'report:agent-calls' }, { label: 'Team Performance Detail' }, { label: 'Performance Comparison Report' },
      { label: 'Single Agent Daily', path: 'report:agent-calls' }, { label: 'User Group Login Report' }, { label: 'User Group Hourly Report', path: 'report:group-hourly' },
      { label: 'User Stats', path: 'report:agent-calls' }, { label: 'User Time Sheet', path: 'report:timeclock' },
      { label: 'Disposition Summary', path: 'report:agent-dispositions' },
    ] },
    { heading: 'Time Clock Reports', reports: [
      { label: 'User Timeclock Report', path: 'report:timeclock' }, { label: 'User Group Timeclock Status Report', path: 'report:timeclock-status' }, { label: 'User Timeclock Detail Report', path: 'report:timeclock-detail' },
    ] },
    { heading: 'Other Reports and Links', reports: [
      { label: 'Server Performance Report', path: 'report:server-health' }, { label: 'Maximum System Stats' }, { label: 'Administration Change Log', path: 'report:admin-activity' },
    ] },
  ],
]
