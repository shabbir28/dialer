import { CalendarClock } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { CallTimes } from './CallTimesModule'

export default [
  { path: '/call-times', title: 'Call Times', group: 'Campaigns', icon: CalendarClock, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: CallTimes },
] satisfies WorkspacePage[]
