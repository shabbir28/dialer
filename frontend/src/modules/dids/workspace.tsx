import { Hash } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { Dids } from './DidsModule'

export default [
  { path: '/dids', title: 'DIDs', group: 'Inbound', icon: Hash, authenticated: true, permission: 'inbound.read', requiresOrg: true, Component: Dids },
] satisfies WorkspacePage[]
