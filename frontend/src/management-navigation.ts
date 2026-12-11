/** The administration sidebar follows the visible Pulse menu. Paths stay local. */
export const managementMenu = [
  { name: 'Dashboard', links: [['/', 'Dashboard']] },
  { name: 'AI Assistant', links: [['/assistant', 'AI Assistant']] },
  {
    name: 'Reports',
    links: [
      ['/reports', 'Reports'],
      ['/monitoring', 'Real-Time'],
      ['/report-system-summary', 'System Summary'],
      ['/report-user-stats', 'User Stats'],
      ['/report-calls-by-day', 'Calls by Day'],
      ['/report-calls-by-hour', 'Calls by Hour'],
      ['/report-dispositions', 'Dispositions'],
      ['/recordings', 'Recordings'],
      ['/qa-reviews', 'QA Reviews'],
      ['/report-server-health', 'Server Health'],
    ],
  },
  { name: 'Call History', links: [['/call-history', 'Call History']] },
  {
    name: 'Campaigns',
    links: [
      ['/campaigns', 'Campaigns'],
      ['/dialing', 'Dialing'],
      ['/state-call-times', 'State Call Times'],
      ['/dialing-aids', 'Dialing aids'],
    ],
  },
  {
    name: 'Lists & DNC',
    links: [
      ['/leads', 'Lead Lists'],
      ['/dnc', 'Do Not Call'],
      ['/blacklist', 'Blacklist'],
      ['/callbacks', 'Callbacks'],
      ['/compliance', 'Compliance'],
    ],
  },
  {
    name: 'Bots',
    links: [
      ['/bots', 'Bots'],
      ['/bot-settings', 'Bot Settings'],
    ],
  },
  { name: 'VICIdial', links: [['/vicidial', 'VICIdial']] },
  { name: 'Search Lead', links: [['/search-lead', 'Search Lead']] },
  { name: 'Lead Vendors', links: [['/lead-vendors', 'Lead Vendors']] },
  {
    name: 'Outbound',
    links: [
      ['/caller-id-sources', 'Caller ID Sources'],
      ['/cid-groups', 'CID Groups'],
      ['/queue-groups', 'Queue Groups'],
      ['/transfer-destinations', 'Transfer Destinations'],
      ['/remote-agents', 'Remote Agents'],
      ['/carriers', 'SIP Trunks'],
      ['/phones', 'Extensions'],
      ['/servers', 'Servers'],
      ['/provider', 'Provider'],
    ],
  },
  {
    name: 'Inbound',
    links: [
      ['/numbers', 'Numbers'],
      ['/ivr', 'IVR'],
      ['/queues', 'Queues'],
      ['/conferences', 'Conferences'],
      ['/voicemail', 'Voicemail'],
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
      ['/agent-scripts', 'Scripts'],
      ['/disposition-codes', 'Dispositions'],
      ['/pause-codes', 'Pause Codes'],
      ['/status-groups', 'Status Groups'],
      ['/music-on-hold', 'Music On Hold'],
      ['/vm-message-groups', 'VM Message Groups'],
      ['/custom-fields', 'Custom Fields'],
      ['/lead-filters', 'Lead Filters'],
      ['/softphone', 'Softphone'],
      ['/platform-settings', 'System Settings'],
      ['/global-settings', 'Global Settings'],
    ],
  },
  {
    name: 'Administration',
    links: [
      ['/billing', 'Billing'],
      ['/integrations', 'Integrations'],
      ['/system', 'System'],
    ],
  },
] satisfies { name: string; links: [string, string][] }[]

export const menuLabels = new Map(managementMenu.flatMap((group) => group.links))
