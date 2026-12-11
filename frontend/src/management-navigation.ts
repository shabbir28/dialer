/** The administration sidebar follows the visible Pulse menu. Paths stay local. */
export const managementMenu = [
  { name: 'Dashboard', links: [['/', 'Dashboard']] },
  { name: 'AI Assistant', links: [['/assistant', 'AI Assistant']] },
  { name: 'Reports', links: [['/reports', 'Reports']] },
  { name: 'Call History', links: [['/call-history', 'Call History']] },
  { name: 'Campaigns', links: [['/campaigns', 'Campaigns']] },
  {
    name: 'Lists & DNC',
    links: [
      ['/leads', 'Lead Lists'],
      ['/dnc', 'Do Not Call'],
      ['/blacklist', 'Blacklist'],
    ],
  },
  {
    name: 'Bots',
    links: [
      ['/bots', 'Bots'],
      ['/bot-settings', 'Bot Settings'],
    ],
  },
  { name: 'Search Lead', links: [['/search-lead', 'Search Lead']] },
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
      ['/call-times', 'Call Times'],
      ['/softphone', 'Softphone'],
      ['/global-settings', 'Global Settings'],
    ],
  },
] satisfies { name: string; links: [string, string][] }[]

export const menuLabels = new Map(managementMenu.flatMap((group) => group.links))
