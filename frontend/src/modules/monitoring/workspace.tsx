import { lazy, Suspense } from 'react'
import { RadioTower } from 'lucide-react'
import { Skeleton } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

const Monitor = lazy(() => import('./Monitor'))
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
] satisfies WorkspacePage[]
