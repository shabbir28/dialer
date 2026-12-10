/** The VICIdial admin menu: one entry per sidebar item, every link pointing at the matching page of this app. */
export interface MenuLink { label: string; path: string }
export interface MenuSection { id: string; label: string; title: string; links: MenuLink[] }

export const vicidialMenu: MenuSection[] = [
  { id: 'reports', label: 'Reports', title: 'Server Stats and Reports', links: [] },
  { id: 'users', label: 'Users', title: 'Users', links: [
    { label: 'Show Users', path: '/identity/users' },
    { label: 'Add A New User', path: '/identity/users' },
    { label: 'Search For A User', path: '/identity/users' },
    { label: 'Roles and Permissions', path: '/roles' },
  ] },
  { id: 'campaigns', label: 'Campaigns', title: 'Campaigns', links: [
    { label: 'Show Campaigns', path: '/campaigns' },
    { label: 'Add A New Campaign', path: '/campaigns' },
    { label: 'Statuses (Dispositions)', path: '/disposition-codes' },
    { label: 'Pause Codes', path: '/pause-codes' },
    { label: 'Lead Filters', path: '/lead-filters' },
    { label: 'Custom Fields', path: '/custom-fields' },
    { label: 'Callbacks', path: '/callbacks' },
    { label: 'Call Times', path: '/time-conditions' },
  ] },
  { id: 'lists', label: 'Lists', title: 'Lists', links: [
    { label: 'Show Lists', path: '/leads' },
    { label: 'Add A New List', path: '/leads' },
    { label: 'Load New Leads', path: '/leads' },
    { label: 'Search For A Lead', path: '/search-lead' },
    { label: 'Add Number To DNC', path: '/dnc' },
    { label: 'Blacklist', path: '/blacklist' },
    { label: 'Lead Vendors', path: '/lead-vendors' },
  ] },
  { id: 'scripts', label: 'Scripts', title: 'Scripts', links: [
    { label: 'Show Scripts', path: '/agent-scripts' },
    { label: 'Add A New Script', path: '/agent-scripts' },
  ] },
  { id: 'filters', label: 'Filters', title: 'Filters', links: [
    { label: 'Show Filters', path: '/lead-filters' },
    { label: 'Add A New Filter', path: '/lead-filters' },
  ] },
  { id: 'inbound', label: 'Inbound', title: 'Inbound', links: [
    { label: 'Inbound Numbers (DIDs)', path: '/numbers' },
    { label: 'Call Menus (IVR)', path: '/ivr' },
    { label: 'Inbound Groups (Queues)', path: '/queues' },
    { label: 'Voicemail', path: '/voicemail' },
    { label: 'Conferences', path: '/conferences' },
  ] },
  { id: 'groups', label: 'User Groups', title: 'User Groups', links: [
    { label: 'Show User Groups', path: '/user-groups' },
    { label: 'Add A New User Group', path: '/user-groups' },
  ] },
  { id: 'remote', label: 'Remote Agents', title: 'Remote Agents', links: [
    { label: 'Show Remote Agents', path: '/remote-agents' },
    { label: 'Add New Remote Agents', path: '/remote-agents' },
  ] },
  { id: 'admin', label: 'Admin', title: 'Admin', links: [
    { label: 'Carriers', path: '/carriers' },
    { label: 'Phones', path: '/phones' },
    { label: 'Servers', path: '/servers' },
    { label: 'Audio Store', path: '/audio-library' },
    { label: 'Soundboards', path: '/soundboards' },
    { label: 'Dial Patterns', path: '/dial-patterns' },
    { label: 'Softphone', path: '/softphone' },
    { label: 'System Settings', path: '/global-settings' },
    { label: 'Security', path: '/security' },
    { label: 'API Keys', path: '/api-keys' },
    { label: 'VICIdial Server Link', path: '/vicidial-link' },
  ] },
]

/** The Reports home page: the same groups and report names VICIdial lists. A report without a page here opens a short notice. */
export interface ReportGroup { heading: string; reports: { label: string; path?: string }[] }
export const reportColumns: ReportGroup[][] = [
  [
    { heading: 'Real-Time Reports', reports: [
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Real-Time Main Report', path: '/monitoring' },
      { label: 'Real-Time Campaign Summary', path: '/monitoring' }, { label: 'Real-Time Whiteboard Report' },
    ] },
    { heading: 'Inbound and Outbound Calling Reports', reports: [
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Inbound Report', path: '/reports' }, { label: 'Inbound Report by DID', path: '/reports' },
      { label: 'Inbound Service Level Report' }, { label: 'Inbound Summary Hourly Report' }, { label: 'Inbound Daily Report', path: '/reports' },
      { label: 'Inbound DID Report' }, { label: 'Inbound IVR Report' }, { label: 'Inbound Forecasting Report' },
      { label: 'Outbound Calling Report', path: '/reports' }, { label: 'Outbound Summary Interval Report', path: '/reports' },
      { label: 'Outbound IVR Report' }, { label: 'Outbound Lead Source Report' }, { label: 'Fronter - Closer Report' },
      { label: 'Lists Pass Report' }, { label: 'Lists Campaign Statuses Report' }, { label: 'Called Counts List IDs Report' },
      { label: 'Campaign Status List Report' }, { label: 'Call History', path: '/call-history' }, { label: 'Recordings', path: '/recordings' },
    ] },
  ],
  [
    { heading: 'Agent Reports', reports: [
      { label: 'VERM - Enhanced Reporting Module' }, { label: 'Agent Time Detail', path: '/reports' }, { label: 'Agent Status Detail', path: '/reports' },
      { label: 'Agent Performance Detail', path: '/reports' }, { label: 'Team Performance Detail' }, { label: 'Performance Comparison Report' },
      { label: 'Single Agent Daily' }, { label: 'User Group Login Report' }, { label: 'User Group Hourly Report' },
      { label: 'User Stats', path: '/reports' }, { label: 'User Time Sheet' },
    ] },
    { heading: 'Time Clock Reports', reports: [
      { label: 'User Timeclock Report' }, { label: 'User Group Timeclock Status Report' }, { label: 'User Timeclock Detail Report' },
    ] },
    { heading: 'Other Reports and Links', reports: [
      { label: 'Server Performance Report' }, { label: 'Maximum System Stats' }, { label: 'Administration Change Log' },
    ] },
  ],
]
