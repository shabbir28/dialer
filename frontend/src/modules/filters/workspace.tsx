import { Filter } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { Filters } from './FiltersModule'

export default [
  { path: '/filters', title: 'Filters', group: 'Campaigns', icon: Filter, authenticated: true, permission: 'leads.read', requiresOrg: true, Component: Filters },
] satisfies WorkspacePage[]
