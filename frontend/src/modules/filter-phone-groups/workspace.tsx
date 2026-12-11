import { PhoneIncoming } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { FilterPhoneGroups } from './FilterPhoneGroupsModule'

export default [
  { path: '/filter-phone-groups', title: 'Filter Phone Groups', group: 'Inbound', icon: PhoneIncoming, authenticated: true, permission: 'inbound.read', requiresOrg: true, Component: FilterPhoneGroups },
] satisfies WorkspacePage[]
