import { Users } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { InboundGroups } from './InboundGroupsModule'

export default [
  { path: '/in-groups', title: 'In-Groups', group: 'Inbound', icon: Users, authenticated: true, permission: 'inbound.read', requiresOrg: true, Component: InboundGroups },
] satisfies WorkspacePage[]
