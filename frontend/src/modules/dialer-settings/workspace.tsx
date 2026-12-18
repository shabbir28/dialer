import { Settings2 } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { DialerSettings } from './DialerSettingsModule'

export default [
  { path: '/dialer-settings', title: 'Dialer Settings', group: 'Campaigns', icon: Settings2, authenticated: true, permission: 'monitoring.manage', requiresOrg: true, Component: DialerSettings },
] satisfies WorkspacePage[]
