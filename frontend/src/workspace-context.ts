import { createContext, useContext } from 'react'
import type { Organization, SessionUser } from './workspace-types'

export interface WorkspaceContextValue {
  session: SessionUser | null
  sessionLoading: boolean
  sessionError: boolean
  networkDenied: boolean
  refreshSession(): Promise<void>
  signedIn(user: SessionUser): void
  signOut(): Promise<void>
  orgId: number | null
  directoryState: 'loading' | 'ready' | 'error'
  organizations: Organization[]
  selectOrganization(id: number | null): void
  refreshOrganizations(): Promise<void>
  notify(message: string): void
}

export const WorkspaceContext = createContext<WorkspaceContextValue | null>(null)
export function useWorkspace() {
  const workspace = useContext(WorkspaceContext)
  if (!workspace) throw new Error('Missing workspace context')
  return workspace
}
