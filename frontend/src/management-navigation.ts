/** The administration sidebar follows the visible Pulse menu. Paths stay local. */
export const managementMenu = [
  { name: 'Dashboard', links: [['/', 'Dashboard']] },
  { name: 'AI Assistant', links: [['/assistant', 'AI Assistant']] },
  { name: 'Reports', links: [['/reports', 'Reports']] },
  { name: 'Call History', links: [['/call-history', 'Call History']] },
  { name: 'Campaigns', links: [['/campaigns', 'Campaigns']] },
  {
    name: 'Lists',
    links: [
      ['/leads', 'Show Lists'],
      ['/lists/add', 'Add A New List'],
      ['/search-lead', 'Search For A Lead'],
      ['/lists/add-lead', 'Add A New Lead'],
      ['/dnc', 'Add DNC Number'],
      ['/lists/load-leads', 'Load New Leads'],
    ],
  },
  {
    name: 'Bots',
    links: [
      ['/bots', 'Bots'],
      ['/bot-settings', 'Bot Settings'],
    ],
  },
  { name: 'Lead Vendors', links: [['/lead-vendors', 'Lead Vendors']] },
  {
    name: 'Outbound',
    links: [
      ['/caller-id-sources', 'Caller ID Sources'],
      ['/transfer-destinations', 'Transfer Destinations'],
      ['/remote-agent-lines', 'Remote Agents'],
      ['/remote-agents', 'Remote Endpoints'],
      ['/carriers', 'SIP Trunks'],
      ['/phones', 'Extensions'],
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
      ['/conferences', 'Conferences'],
      ['/voicemail', 'Voicemail'],
    ],
  },
  {
    name: 'Access',
    links: [
      ['/identity/users', 'Users'],
      ['/roles', 'Roles'],
      ['/api-keys', 'API Keys'],
      ['/user-groups', 'User Groups'],
      ['/security', 'Security'],
    ],
  },
  {
    name: 'Admin',
    links: [
      ['/call-times', 'Call Times'],
      ['/admin-phones', 'Phones'],
      ['/admin-carriers', 'Carriers'],
      ['/admin-servers', 'Servers'],
      ['/admin-system-settings', 'System Settings'],
    ],
  },
  {
    name: 'Settings',
    links: [
      ['/dial-patterns', 'Dial Patterns'],
      ['/audio-library', 'Audio Library'],
      ['/soundboards', 'Soundboards'],
      ['/time-conditions', 'Time Conditions'],
      ['/scripts', 'Scripts'],
      ['/disposition-codes', 'Dispositions'],
      ['/pause-codes', 'Pause Codes'],
      ['/custom-fields', 'Custom Fields'],
      ['/filters', 'Filters'],
      ['/softphone', 'Softphone'],
      ['/global-settings', 'Global Settings'],
    ],
  },
] satisfies { name: string; links: [string, string][] }[]

export const menuLabels = new Map(managementMenu.flatMap((group) => group.links))
