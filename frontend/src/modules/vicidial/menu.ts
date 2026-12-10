/** The VICIdial admin menu: sections along the top, links under each, every link pointing at the matching page of this app. */
export interface MenuLink { label: string; path: string; note?: string }
export interface MenuSection { id: string; label: string; links: MenuLink[] }

export const vicidialMenu: MenuSection[] = [
  { id: 'users', label: 'Users', links: [
    { label: 'Show Users', path: '/users' },
    { label: 'Add A New User', path: '/users' },
    { label: 'Search For A User', path: '/users' },
    { label: 'Show User Groups', path: '/user-groups' },
    { label: 'Add A New User Group', path: '/user-groups' },
    { label: 'Roles and Permissions', path: '/roles' },
  ] },
  { id: 'campaigns', label: 'Campaigns', links: [
    { label: 'Show Campaigns', path: '/campaigns' },
    { label: 'Add A New Campaign', path: '/campaigns' },
    { label: 'Statuses (Dispositions)', path: '/disposition-codes' },
    { label: 'Pause Codes', path: '/pause-codes' },
    { label: 'Lead Filters', path: '/lead-filters' },
    { label: 'Custom Fields', path: '/custom-fields' },
    { label: 'Callbacks', path: '/callbacks' },
  ] },
  { id: 'lists', label: 'Lists', links: [
    { label: 'Show Lists', path: '/leads' },
    { label: 'Add A New List', path: '/leads' },
    { label: 'Search For A Lead', path: '/search-lead' },
    { label: 'Add Number To DNC', path: '/dnc' },
    { label: 'Blacklist', path: '/blacklist' },
    { label: 'Lead Vendors', path: '/lead-vendors' },
  ] },
  { id: 'scripts', label: 'Scripts', links: [
    { label: 'Show Scripts', path: '/agent-scripts' },
    { label: 'Add A New Script', path: '/agent-scripts' },
  ] },
  { id: 'filters', label: 'Filters', links: [
    { label: 'Show Filters', path: '/lead-filters' },
    { label: 'Add A New Filter', path: '/lead-filters' },
  ] },
  { id: 'inbound', label: 'Inbound', links: [
    { label: 'Inbound Numbers (DIDs)', path: '/numbers' },
    { label: 'Call Menus (IVR)', path: '/ivr' },
    { label: 'Inbound Groups (Queues)', path: '/queues' },
    { label: 'Voicemail', path: '/voicemail' },
    { label: 'Conferences', path: '/conferences' },
    { label: 'Time Conditions', path: '/time-conditions' },
  ] },
  { id: 'remote', label: 'Remote Agents', links: [
    { label: 'Show Remote Agents', path: '/remote-agents' },
    { label: 'Add New Remote Agents', path: '/remote-agents' },
  ] },
  { id: 'admin', label: 'Admin', links: [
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
  { id: 'reports', label: 'Reports', links: [
    { label: 'Reports', path: '/reports' },
    { label: 'Call History', path: '/call-history' },
    { label: 'Real-Time Monitoring', path: '/monitoring' },
    { label: 'Recordings', path: '/recordings' },
    { label: 'Calls', path: '/calls' },
  ] },
]
