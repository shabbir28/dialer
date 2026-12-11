import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pause, Play, RefreshCw } from 'lucide-react'
import { ConsoleFrame } from '../../ContactCenterLayouts'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Softphone } from '../management/Softphone'
import { CallHistory } from '../call-history/workspace'
import { Timeclock } from '../timeclock/Timeclock'
import { agentPortalPath, type AgentState } from './agent-permissions'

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
    mutationFn: ({ paused, code }: { paused: boolean; code?: string }) => apiRequest<AgentState>(path + '/presence', { method: 'PUT', body: JSON.stringify({ paused, ...(code ? { pause_code: code } : {}) }) }),
    onSuccess: (response) => { cache.setQueryData(key, response); setPicking(false) },
    onError: () => void portal.refetch(),
  })
  const agent = portal.data?.data
  // Campaign pause codes: the agent picks a reason before pausing (required when a campaign forces it).
  const pauseCodes = useQuery({
    queryKey: ['softphone-pause-codes', orgId, session?.id],
    queryFn: async ({ signal }) => (await apiRequest<{ codes: { code: string; name: string }[]; required: boolean }>('/api/v1/organizations/' + orgId + '/softphone/pause-codes', { signal })).data,
  })
  const [picking, setPicking] = useState(false)
  // Hide Call Log Info: Y keeps the agent's call history off the agent screen.
  const campaignRules = useQuery({
    queryKey: ['softphone-campaign-settings', orgId, session?.id],
    queryFn: async ({ signal }) => (await apiRequest<{ settings: Record<string, string> | null }>('/api/v1/organizations/' + orgId + '/softphone/campaign-settings', { signal })).data.settings,
  })
  const hideLog = campaignRules.data?.hide_call_log_info === 'Y'
  const [code, setCode] = useState('')
  const togglePause = () => {
    if (!agent) return
    if (!agent.paused && pauseCodes.data?.codes.length) { setCode(pauseCodes.data.codes[0]?.code ?? ''); setPicking(true); return }
    presence.mutate({ paused: !agent.paused })
  }
  return (
    <div className="page-stack">
      <PageHeader title="Agent" description="Your extension and calls in this workspace.">
        <Button onClick={() => void portal.refetch()} disabled={portal.isFetching}><RefreshCw />Refresh access</Button>
        {agent && (agent.paused || agent.permissions.includes('pause')) && (
          <Button variant="primary" disabled={presence.isPending} onClick={togglePause}>
            {agent.paused ? <Play /> : <Pause />}{agent.paused ? 'Resume availability' : 'Pause availability'}
          </Button>
        )}
        {picking && (
          <span className="phone-pause-pick" role="group" aria-label="Pause code">
            <select aria-label="Pause code" value={code} onChange={(e) => setCode(e.target.value)}>
              {!pauseCodes.data?.required && <option value="">No pause code</option>}
              {pauseCodes.data?.codes.map((c) => <option key={c.code} value={c.code}>{c.code} - {c.name}</option>)}
            </select>
            <Button variant="primary" disabled={presence.isPending || (pauseCodes.data?.required && !code)} onClick={() => presence.mutate({ paused: true, code: code || undefined })}>Pause</Button>
            <Button variant="quiet" onClick={() => setPicking(false)}>Cancel</Button>
          </span>
        )}
      </PageHeader>
      {/* A user group with Force Timeclock Login keeps the softphone closed until the agent clocks in, so the clock is always here. */}
      <Timeclock orgId={orgId} canReport={false} />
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
          {agent.permissions.includes('call_history') && !hideLog && <CallHistory />}
        </>
      )}
    </div>
  )
}
