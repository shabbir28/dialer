import { RadioTower } from 'lucide-react'
import Monitor from './Monitor'
import { CampaignSummary } from './CampaignSummary'
import { Whiteboard } from './Whiteboard'
import type { WorkspacePage } from '../../workspace-types'

export default [
  {
    path: '/monitoring',
    title: 'Real-Time Report',
    group: 'Operations',
    icon: RadioTower,
    permission: 'monitoring.read',
    requiresOrg: true,
    Component: Monitor,
  },
  {
    path: '/monitoring/campaign-summary', title: 'Real-Time Campaign Summary', group: 'Operations', icon: RadioTower, permission: 'monitoring.read', requiresOrg: true,
    Component: CampaignSummary,
  },
  {
    path: '/monitoring/whiteboard', title: 'Real-Time Whiteboard Report', group: 'Operations', icon: RadioTower, permission: 'monitoring.read', requiresOrg: true,
    Component: Whiteboard,
  },
] satisfies WorkspacePage[]
