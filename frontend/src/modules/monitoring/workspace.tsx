import { lazy, Suspense } from 'react'
import { RadioTower } from 'lucide-react'
import { Skeleton } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

const Monitor = lazy(() => import('./Monitor'))
const CampaignSummary = lazy(() => import('./CampaignSummary').then((m) => ({ default: m.CampaignSummary })))
const Whiteboard = lazy(() => import('./Whiteboard').then((m) => ({ default: m.Whiteboard })))
export default [
  {
    path: '/monitoring',
    title: 'Real-Time Report',
    group: 'Operations',
    icon: RadioTower,
    permission: 'monitoring.read',
    requiresOrg: true,
    Component: () => (
      <Suspense fallback={<Skeleton label="Loading monitoring" />}>
        <Monitor />
      </Suspense>
    ),
  },
  {
    path: '/monitoring/campaign-summary', title: 'Real-Time Campaign Summary', group: 'Operations', icon: RadioTower, permission: 'monitoring.read', requiresOrg: true,
    Component: () => <Suspense fallback={<Skeleton label="Loading" />}><CampaignSummary /></Suspense>,
  },
  {
    path: '/monitoring/whiteboard', title: 'Real-Time Whiteboard Report', group: 'Operations', icon: RadioTower, permission: 'monitoring.read', requiresOrg: true,
    Component: () => <Suspense fallback={<Skeleton label="Loading" />}><Whiteboard /></Suspense>,
  },
] satisfies WorkspacePage[]
