import { ListTree } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { CallMenus } from './CallMenusModule'

export default [
  { path: '/call-menus', title: 'Call Menus', group: 'Inbound', icon: ListTree, authenticated: true, permission: 'inbound.read', requiresOrg: true, Component: CallMenus },
] satisfies WorkspacePage[]
