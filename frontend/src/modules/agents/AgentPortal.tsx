import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pause, Play, RefreshCw } from 'lucide-react'
import { ConsoleFrame } from '../../ContactCenterLayouts'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Softphone } from '../management/Softphone'
import { CallHistory } from '../call-history/workspace'
import { agentPortalPath, type AgentState } from './agent-permissions'
import { MyClock } from '../timeclock/workspace'
import { Mine as MyQaResults } from '../qa/workspace'
import { TwoFactorPanel } from '../security/TwoFactorPanel'
import { SessionsPanel } from '../security/SessionsPanel'
import { LoginHistoryRows } from '../security/LoginHistory'

function MyAccount({ orgId }: { orgId: number }) {
  const base = '/api/v1/organizations/' + orgId
  return (
    <section className="space-y-4" aria-label="My account">
      <MyClock base={base} />
      <MyQaResults base={base} />
      <TwoFactorPanel />
      <SessionsPanel />
      <section className="panel p-6"><h2>My sign-in history</h2><LoginHistoryRows path="/api/v1/auth/login-history" /></section>
    </section>
  )
}

export default function AgentPortal() {
  const { orgId } = useWorkspace()
  return <ConsoleFrame name="Agent">{orgId !== null && <AgentDesk key={orgId} orgId={orgId} />}</ConsoleFrame>
}

function AgentDesk({ orgId }: { orgId: number }) {
  const { session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const key = ['agent-portal', orgId, session?.id]
  const path = agentPortalPath(orgId)
  const portal = useQuery({
    queryKey: key, queryFn: ({ signal }) => apiRequest<AgentState>(path, { signal }),
    refetchInterval: 15000,
  })
  const presence = useMutation({
    mutationFn: (paused: boolean) => apiRequest<AgentState>(path + '/presence', { method: 'PUT', body: JSON.stringify({ paused }) }),
    onSuccess: (response) => cache.setQueryData(key, response),
    onError: () => void portal.refetch(),
  })
  const agent = portal.data?.data
  return (
    <div className="page-stack">
      <PageHeader title="Agent" description="Your extension and calls in this workspace.">
        <Button onClick={() => void portal.refetch()} disabled={portal.isFetching}><RefreshCw />Refresh access</Button>
        {agent && (agent.paused || agent.permissions.includes('pause')) && (
          <Button variant="primary" disabled={presence.isPending} onClick={() => presence.mutate(!agent.paused)}>
            {agent.paused ? <Play /> : <Pause />}{agent.paused ? 'Resume availability' : 'Pause availability'}
          </Button>
        )}
      </PageHeader>
      {portal.isPending && <Skeleton label="Loading agent workspace" />}
      {portal.isError && <ErrorState message="Could not load Agent access." retry={() => void portal.refetch()} />}
      {presence.isError && <ErrorState message={presence.error.message} />}
      {agent && !portal.isError && (
        <>
          <dl className="panel grid grid-cols-2 gap-x-4 gap-y-3 p-3 sm:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]" aria-label="Agent workspace">
            <div className="col-span-2 min-w-0 sm:col-span-1"><dt className="text-xs text-muted">Workspace</dt><dd className="mt-1 wrap-anywhere">{organizations.find(organization => organization.id === orgId)?.name}</dd></div>
            <div><dt className="text-xs text-muted">Availability</dt><dd className="mt-1"><Status tone={agent.paused ? 'warn' : 'good'}>{agent.paused ? 'Paused' : 'Available'}</Status></dd></div>
            <div className="min-w-0"><dt className="text-xs text-muted">User group</dt><dd className="mt-1 wrap-anywhere">{agent.group?.name ?? 'Unassigned'}</dd></div>
            <div><dt className="text-xs text-muted">Call mode</dt><dd className="mt-1">Simulation</dd></div>
          </dl>
          <Softphone agent={agent} presencePending={presence.isPending} />
          {agent.permissions.includes('call_history') && <CallHistory />}
          <MyAccount orgId={orgId} />
        </>
      )}
    </div>
  )
}
