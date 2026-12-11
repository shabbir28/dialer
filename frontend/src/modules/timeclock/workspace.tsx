import { Clock3 } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { useWorkspace } from '../../workspace-context'
import { Timeclock } from './Timeclock'

function TimeclockPage() {
  const { orgId, session } = useWorkspace()
  if (orgId == null) return null
  return <Timeclock orgId={orgId} canReport={session?.permissions.includes('agents.read') === true} />
}

export default [
  { path: '/timeclock', title: 'Timeclock', group: 'Admin', icon: Clock3, authenticated: true, requiresOrg: true, Component: TimeclockPage },
] satisfies WorkspacePage[]
