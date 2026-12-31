/** The administration sidebar follows the visible Pulse menu. Paths stay local. */
export const managementMenu = [
  { name: 'Dashboard', links: [['/', 'Dashboard']] },
  { name: 'AI Assistant', links: [['/assistant', 'AI Assistant']] },
  {
    name: 'Reports',
    links: [['/reports', 'Reports']],
  },
  { name: 'Call Monitoring', links: [['/monitoring', 'Call Monitoring']] },
  { name: 'Call History', links: [['/call-history', 'Call History']] },
  {
    name: 'Campaigns',
    links: [
      ['/campaigns', 'Campaigns'],
      ['/dialing', 'Dialing'],
      ['/dial-settings', 'Dial Settings'],
      ['/state-call-times', 'State Call Times'],
      ['/dialing-aids', 'Dialing aids'],
    ],
  },
  { name: 'Lists', links: [['/search-lead', 'Lists']] },
  {
    name: 'Bots',
    links: [
      ['/bots', 'Bots'],
      ['/bot-settings', 'Bot Settings'],
    ],
  },
  { name: 'VICIdial', links: [['/vicidial', 'VICIdial']] },
  { name: 'Lead Vendors', links: [['/lead-vendors', 'Lead Vendors']] },
  { name: 'Filters', links: [['/dialer-settings', 'Filters']] },
  { name: 'AMD', links: [['/amd', 'AMD']] },
  {
    name: 'Outbound',
    links: [
      ['/caller-id-sources', 'Caller ID Sources'],
      ['/transfer-destinations', 'Transfer Destinations'],
      ['/remote-agent-lines', 'Remote Agents'],
      ['/carriers', 'SIP Trunk Inventory'],
      ['/phones', 'Extension Inventory'],
      ['/servers', 'Server Inventory'],
      ['/provider', 'Provider'],
    ],
  },
  {
    name: 'Inbound',
    links: [
      ['/numbers', 'Numbers'],
      ['/dids', 'DIDs'],
      ['/ivr', 'IVR'],
      ['/call-menus', 'Call Menus'],
      ['/filter-phone-groups', 'Filter Phone Groups'],
      ['/queues', 'Queues'],
      ['/in-groups', 'In-Groups'],
      ['/routing', 'Routing'],
    ],
  },
  {
    name: 'Access',
    links: [
      ['/identity/users', 'Users'],
      ['/agents', 'Agents'],
      ['/roles', 'Roles'],
      ['/api-keys', 'API Keys'],
      ['/user-groups', 'User Groups'],
      ['/organizations', 'Organizations'],
      ['/organization-structure', 'Org Structure'],
      ['/time-clock', 'Time Clock'],
    ],
  },
  // Who may reach the site at all: its own place in the sidebar, apart from users and roles.
  { name: 'Security', links: [['/security', 'Security']] },
  {
    name: 'Admin',
    links: [
      ['/call-times', 'Call Times'],
      ['/admin-phones', 'Phones'],
      ['/admin-carriers', 'Carriers'],
      ['/admin-servers', 'Servers'],
      ['/admin-system-settings', 'System Settings'],
      ['/admin-shifts', 'Shifts'],
      ['/admin-conf-templates', 'Conf Templates'],
      ['/admin-conferences', 'Conferences'],
      ['/admin-screen-labels', 'Screen Labels'],
      ['/admin-screen-colors', 'Screen Colors'],
      ['/admin-system-statuses', 'System Statuses'],
      ['/admin-status-groups', 'Status Groups'],
      ['/admin-cid-groups', 'CID Groups'],
      ['/admin-voicemail', 'Voicemail'],
      ['/admin-music-on-hold', 'Music On Hold'],
      ['/admin-vm-message-groups', 'VM Message Groups'],
      ['/admin-settings-containers', 'Settings Containers'],
      ['/admin-ip-lists', 'IP Lists'],
      ['/admin-queue-groups', 'Queue Groups'],
      ['/admin-phone-aliases', 'Phone Aliases'],
      ['/admin-group-aliases', 'Group Aliases'],
    ],
  },
  {
    name: 'Settings',
    links: [
      ['/audio-library', 'Audio Library'],
      ['/soundboards', 'Soundboards'],
      ['/time-conditions', 'Time Conditions'],
      ['/scripts', 'Scripts'],
      ['/disposition-codes', 'Dispositions'],
      ['/pause-codes', 'Pause Codes'],
      ['/custom-fields', 'Custom Fields'],
      ['/filters', 'Filters'],
      ['/softphone', 'Softphone'],
      ['/platform-settings', 'Platform Settings'],
      ['/global-settings', 'Global Settings'],
    ],
  },
  { name: 'Messages', links: [['/messages', 'Messages']] },
] satisfies { name: string; links: [string, string][] }[]

export const menuLabels = new Map(managementMenu.flatMap((group) => group.links))

/**
 * Screens that are not needed in the daily sidebar (duplicates of another screen, or VICIdial-only extras). They stay reachable by
 * address and from the search (Ctrl K); the sidebar simply does not list them.
 */
export const sidebarHidden = new Set([
  '/vicidial',
  '/remote-agent-lines', '/servers',
  '/queues', '/filter-phone-groups',
  '/api-keys', '/organization-structure',
  '/admin-phones', '/admin-carriers', '/admin-servers', '/admin-shifts', '/admin-conf-templates', '/admin-conferences', '/admin-screen-labels',
  '/admin-screen-colors', '/admin-system-statuses', '/admin-status-groups', '/admin-cid-groups', '/admin-voicemail', '/admin-music-on-hold',
  '/admin-vm-message-groups', '/admin-settings-containers', '/admin-queue-groups', '/admin-phone-aliases', '/admin-group-aliases',
  '/soundboards', '/global-settings',
  // Campaign screens with nothing set up in production (owner decision, 30 December 2026); their rules still apply if ever used.
  '/dial-settings', '/state-call-times', '/dialing-aids',
  // Dialing opens from the Campaigns page's own menu (More), so Campaigns is one link in the sidebar.
  '/dialing',
  // The Filters page (formerly Dialer Settings) has the filters as its first tab.
  '/filters',
])
export const sidebarLinks = (group: { links: [string, string][] }) => group.links.filter(([path]) => !sidebarHidden.has(path))

