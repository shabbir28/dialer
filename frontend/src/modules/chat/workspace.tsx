import { Bot } from 'lucide-react'
import Assistant from './Assistant'
import type { WorkspacePage } from '../../workspace-types'

export default [
  {
    path: '/assistant',
    title: 'AI Assistant',
    group: 'Operations',
    icon: Bot,
    permission: 'campaigns.read',
    requiresOrg: true,
    Component: Assistant,
  },
] satisfies WorkspacePage[]
