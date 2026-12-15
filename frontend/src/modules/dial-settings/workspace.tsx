import { PhoneForwarded } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { DialSettings } from './DialSettings'

export default [
  { path: '/dial-settings', title: 'Dial Settings', group: 'Campaigns', icon: PhoneForwarded, permission: 'carriers.read', authenticated: true, requiresOrg: true, Component: DialSettings },
] satisfies WorkspacePage[]
