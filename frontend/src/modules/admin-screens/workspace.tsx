import { Cable, Clock, FileText, Flag, Fingerprint, Globe, Layers, ListChecks, Mail, Music, Palette, PhoneCall, Server, SlidersHorizontal, Tags, Users2, Boxes, Tag } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { AdminList, SystemSettings, type AdminKind } from './AdminScreens'

const base = { group: 'Admin', authenticated: true, requiresOrg: true } as const
export default [
  { ...base, path: '/admin-phones', title: 'Phones', icon: PhoneCall, permission: 'carriers.read', Component: () => <AdminList kind="phones" /> },
  { ...base, path: '/admin-carriers', title: 'Carriers', icon: Cable, permission: 'carriers.read', Component: () => <AdminList kind="carriers" /> },
  { ...base, path: '/admin-servers', title: 'Servers', icon: Server, permission: 'carriers.read', Component: () => <AdminList kind="servers" /> },
  { ...base, path: '/admin-shifts', title: 'Shifts', icon: Clock, permission: 'carriers.read', Component: () => <AdminList kind="shifts" /> },
  { ...base, path: '/admin-conf-templates', title: 'Conf Templates', icon: FileText, permission: 'carriers.read', Component: () => <AdminList kind="conf-templates" /> },
  { ...base, path: '/admin-conferences', title: 'Conferences', icon: Users2, permission: 'carriers.read', Component: () => <AdminList kind="conferences" /> },
  { ...base, path: '/admin-screen-labels', title: 'Screen Labels', icon: Tags, permission: 'carriers.read', Component: () => <AdminList kind="screen-labels" /> },
  { ...base, path: '/admin-screen-colors', title: 'Screen Colors', icon: Palette, permission: 'carriers.read', Component: () => <AdminList kind="screen-colors" /> },
  { ...base, path: '/admin-system-statuses', title: 'System Statuses', icon: Flag, permission: 'carriers.read', Component: () => <AdminList kind="system-statuses" /> },
  { ...base, path: '/admin-status-groups', title: 'Status Groups', icon: ListChecks, permission: 'carriers.read', Component: () => <AdminList kind="status-groups" /> },
  { ...base, path: '/admin-cid-groups', title: 'CID Groups', icon: Fingerprint, permission: 'carriers.read', Component: () => <AdminList kind="cid-groups" /> },
  { ...base, path: '/admin-voicemail', title: 'Voicemail', icon: Mail, permission: 'carriers.read', Component: () => <AdminList kind="voicemail" /> },
  { ...base, path: '/admin-music-on-hold', title: 'Music On Hold', icon: Music, permission: 'carriers.read', Component: () => <AdminList kind="music-on-hold" /> },
  { ...base, path: '/admin-vm-message-groups', title: 'VM Message Groups', icon: Layers, permission: 'carriers.read', Component: () => <AdminList kind="vm-message-groups" /> },
  { ...base, path: '/admin-settings-containers', title: 'Settings Containers', icon: Boxes, permission: 'carriers.read', Component: () => <AdminList kind="settings-containers" /> },
  { ...base, path: '/admin-ip-lists', title: 'IP Lists', icon: Globe, permission: 'carriers.read', Component: () => <AdminList kind="ip-lists" /> },
  { ...base, path: '/admin-queue-groups', title: 'Queue Groups', icon: Tag, permission: 'carriers.read', Component: () => <AdminList kind="queue-groups" /> },
  { ...base, path: '/admin-phone-aliases', title: 'Phone Aliases', icon: Tag, permission: 'carriers.read', Component: () => <AdminList kind="phone-aliases" /> },
  { ...base, path: '/admin-group-aliases', title: 'Group Aliases', icon: Tag, permission: 'carriers.read', Component: () => <AdminList kind="group-aliases" /> },
  { ...base, path: '/admin-system-settings', title: 'System Settings', icon: SlidersHorizontal, permission: 'system.read', Component: SystemSettings },
] satisfies WorkspacePage[]
