import { Cable, PhoneCall, Server, SlidersHorizontal } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { AdminList, SystemSettings } from './AdminScreens'

const base = { group: 'Admin', authenticated: true, requiresOrg: true } as const
export default [
  { ...base, path: '/admin-phones', title: 'Phones', icon: PhoneCall, permission: 'carriers.read', Component: () => <AdminList kind="phones" /> },
  { ...base, path: '/admin-carriers', title: 'Carriers', icon: Cable, permission: 'carriers.read', Component: () => <AdminList kind="carriers" /> },
  { ...base, path: '/admin-servers', title: 'Servers', icon: Server, permission: 'carriers.read', Component: () => <AdminList kind="servers" /> },
  { ...base, path: '/admin-system-settings', title: 'System Settings', icon: SlidersHorizontal, permission: 'system.read', Component: SystemSettings },
] satisfies WorkspacePage[]
