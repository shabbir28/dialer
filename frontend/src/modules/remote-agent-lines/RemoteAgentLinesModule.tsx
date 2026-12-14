import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'
import '../inbound-groups/inbound-groups.css'

interface Agent {
  id: number; user_start: string; user_end: string; lines: number; server: string | null; conf_exten: string; extension_group: string; status: 'ACTIVE' | 'INACTIVE'
  campaign_id: number | null; campaign: string | null; on_hook_agent: 'Y' | 'N'; on_hook_ring_time: number; groups: string[]; revision: number
}
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function RemoteAgentLines() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/remote-agent-lines'
  const canEdit = !!session?.permissions.includes('agents.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const id = params.get('agent')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['remote-lines', orgId], queryFn: ({ signal }) => readDirectory<Agent>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  const active = list.data?.filter((a) => a.status === 'ACTIVE') ?? []
  return (
    <div className="sc">
      <PageHeader title="Remote Agents" description="Blocks of agent logins answered at an external extension. Nothing here places a call." />
      <nav className="sc-tabs" aria-label="Remote agent screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show Remote Agents</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add New Remote Agents</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <AgentForm key="new" base={base} orgId={orgId} onDone={(i) => go({ view: 'modify', agent: String(i) })} />
        : view === 'modify' && id ? <Modify key={id} base={base} orgId={orgId} id={id} canEdit={canEdit} onDone={() => go({})} />
        : (
          <>
            <p className="rl-summary">{list.data.length} blocks · {list.data.reduce((n, a) => n + a.lines, 0)} logins · {active.length} active ({active.reduce((n, a) => n + a.lines, 0)} logins)</p>
            <div className="sc-scroll">
              <table className="sc-table">
                <thead><tr><th>User</th><th>Lines</th><th>Server</th><th>Conf-exten</th><th>Group</th><th>Status</th><th>Campaign</th><th>Modify</th></tr></thead>
                <tbody>
                  {list.data.length === 0 && <tr><td colSpan={8} className="sc-empty">No remote agents yet</td></tr>}
                  {list.data.map((a) => (
                    <tr key={a.id}>
                      <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', agent: String(a.id) })}>{a.user_start}</button></td>
                      <td>{a.lines}</td><td>{a.server}</td><td>{a.conf_exten}</td><td>{a.extension_group}</td><td>{a.status}</td><td>{a.campaign}</td>
                      <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', agent: String(a.id) })}>MODIFY</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}
    </div>
  )
}

function Modify({ base, orgId, id, canEdit, onDone }: { base: string; orgId: number; id: string; canEdit: boolean; onDone: () => void }) {
  const agent = useQuery({ queryKey: ['remote-line', orgId, id], queryFn: async ({ signal }) => (await apiRequest<Agent>(base + '/' + id, { signal })).data })
  if (agent.isPending) return <Skeleton />
  if (agent.isError) return <ErrorState message={agent.error.message} retry={() => void agent.refetch()} />
  return <AgentForm key={agent.data.revision} base={base} orgId={orgId} agent={agent.data} canEdit={canEdit} onDone={onDone} />
}

function AgentForm({ base, orgId, agent, canEdit = true, onDone }: { base: string; orgId: number; agent?: Agent; canEdit?: boolean; onDone: (id: number) => void }) {
  const cache = useQueryClient()
  const root = base.replace(/\/remote-agent-lines$/, '')
  const [start, setStart] = useState(agent?.user_start ?? '')
  const [lines, setLines] = useState(String(agent?.lines ?? 1))
  const [server, setServer] = useState(agent?.server ?? '')
  const [exten, setExten] = useState(agent?.conf_exten ?? '')
  const [extGroup, setExtGroup] = useState(agent?.extension_group ?? 'NONE')
  const [status, setStatus] = useState<'ACTIVE' | 'INACTIVE'>(agent?.status ?? 'ACTIVE')
  const [campaign, setCampaign] = useState(agent?.campaign_id ? String(agent.campaign_id) : '')
  const [onHook, setOnHook] = useState<'Y' | 'N'>(agent?.on_hook_agent ?? 'N')
  const [ring, setRing] = useState(String(agent?.on_hook_ring_time ?? 15))
  const [groups, setGroups] = useState<string[]>(agent?.groups ?? [])
  const [deleting, setDeleting] = useState(false)
  const campaigns = useQuery({ queryKey: ['rl-campaigns', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; code: string; name: string }>(root + '/campaigns', signal) })
  const inGroups = useQuery({ queryKey: ['rl-ingroups', orgId], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(root + '/inbound-groups', signal) })
  const count = Math.max(0, Math.min(999, Number(lines) || 0))
  const end = /^\d+$/.test(start) && count > 0 ? String(Number(start) + count - 1).padStart(start.length, '0') : ''
  const body = { lines: Number(lines), server: server || null, conf_exten: exten, extension_group: extGroup || 'NONE', status, campaign_id: campaign ? Number(campaign) : null,
    on_hook_agent: onHook, on_hook_ring_time: Number(ring) || 0, groups }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Agent>(agent ? base + '/' + agent.id : base, { method: agent ? 'PUT' : 'POST',
      body: JSON.stringify(agent ? { expected_revision: agent.revision, ...body } : { user_start: start, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['remote-lines'] }); await cache.invalidateQueries({ queryKey: ['remote-line'] }); onDone(saved.id) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + agent!.id, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['remote-lines'] }); onDone(0) },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  return (
    <form className="sc-form" onSubmit={submit}>
      <h2>{agent ? 'Modify remote agents: ' + agent.user_start : 'Add new remote agents'}</h2>
      <label><span>User ID Start</span><input value={start} onChange={(e) => setStart(e.target.value)} maxLength={9} disabled={!!agent} required pattern="[0-9]{1,9}" inputMode="numeric" /></label>
      <label><span>Number of Lines</span><input value={lines} onChange={(e) => setLines(e.target.value)} maxLength={3} disabled={!canEdit} required pattern="[0-9]{1,3}" inputMode="numeric" /></label>
      {end && <p className="rl-range">Logins {start} to {end}</p>}
      <label><span>Server</span><input value={server} onChange={(e) => setServer(e.target.value)} maxLength={45} disabled={!canEdit} /></label>
      <label><span>External Extension</span><input value={exten} onChange={(e) => setExten(e.target.value)} maxLength={20} disabled={!canEdit} required /></label>
      {agent && <label><span>Extension Group</span><input value={extGroup} onChange={(e) => setExtGroup(e.target.value)} maxLength={20} disabled={!canEdit} /></label>}
      <label><span>Status</span><select value={status} onChange={(e) => setStatus(e.target.value as 'ACTIVE' | 'INACTIVE')} disabled={!canEdit}><option>ACTIVE</option><option>INACTIVE</option></select></label>
      <label><span>Campaign</span>
        <select value={campaign} onChange={(e) => setCampaign(e.target.value)} disabled={!canEdit}>
          <option value="">No campaign</option>
          {campaigns.data?.map((c) => <option key={c.id} value={c.id}>{c.code} - {c.name}</option>)}
        </select></label>
      {agent && <>
        <label><span>On-Hook Agent</span><select value={onHook} onChange={(e) => setOnHook(e.target.value as 'Y' | 'N')} disabled={!canEdit}><option>Y</option><option>N</option></select></label>
        <label><span>On-Hook Ring Time</span><input value={ring} onChange={(e) => setRing(e.target.value)} maxLength={3} disabled={!canEdit} pattern="[0-9]{1,3}" inputMode="numeric" /></label>
      </>}
      <fieldset className="fl-rules" disabled={!canEdit}>
        <legend>Inbound Groups</legend>
        {inGroups.data?.length === 0 && <p className="sc-empty">No in-groups yet</p>}
        {inGroups.data?.map((g) => (
          <label key={g.code} className="rl-check"><input type="checkbox" checked={groups.includes(g.code)} onChange={(e) => setGroups(e.target.checked ? [...groups, g.code] : groups.filter((x) => x !== g.code))} /> {g.code} - {g.name}</label>
        ))}
      </fieldset>
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && agent && <Button variant="danger" onClick={() => setDeleting(true)}>Delete remote agents</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed these remote agents. Reload and try again.' : errorText(save.error)}</p>}
      {deleting && agent && (
        <Modal title="Delete remote agents?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>The {agent.lines} logins {agent.user_start} to {agent.user_end} will be removed.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
