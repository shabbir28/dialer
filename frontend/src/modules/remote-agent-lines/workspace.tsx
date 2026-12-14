import { Headset } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { RemoteAgentLines } from './RemoteAgentLinesModule'

export default [
  { path: '/remote-agent-lines', title: 'Remote Agents', group: 'Outbound', icon: Headset, authenticated: true, permission: 'agents.read', requiresOrg: true, Component: RemoteAgentLines },
] satisfies WorkspacePage[]
