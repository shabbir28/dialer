import { ScrollText } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { Scripts } from './ScriptsModule'

export default [
  { path: '/scripts', title: 'Scripts', group: 'Campaigns', icon: ScrollText, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: Scripts },
] satisfies WorkspacePage[]
