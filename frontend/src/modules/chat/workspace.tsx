import { lazy, Suspense } from 'react'
import { Bot } from 'lucide-react'
import { Skeleton } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

const Assistant = lazy(() => import('./Assistant'))
export default [
  {
    path: '/assistant',
    title: 'AI Assistant',
    group: 'Operations',
    icon: Bot,
    permission: 'campaigns.read',
    requiresOrg: true,
    Component: () => (
      <Suspense fallback={<Skeleton label="Loading assistant" />}>
        <Assistant />
      </Suspense>
    ),
  },
] satisfies WorkspacePage[]
