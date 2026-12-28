import { Waves } from 'lucide-react'
import type { WorkspacePage } from '../../workspace-types'
import { AmdModule } from './AmdModule'

export default [
  { path: '/amd', title: 'AMD', group: 'Campaigns', icon: Waves, authenticated: true, permission: 'monitoring.read', requiresOrg: true, Component: AmdModule },
] satisfies WorkspacePage[]
