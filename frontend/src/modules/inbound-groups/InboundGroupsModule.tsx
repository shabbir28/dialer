import { useState, type FormEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { CopyFrom } from './CopyFrom'
import { Search } from 'lucide-react'
import '../scripts/scripts.css'
import '../campaigns/campaigns.css'
import './inbound-groups.css'

interface Field { key: string; label: string; type: 'text' | 'select'; options?: string[]; default: string; max?: number; ref?: 'script' | 'ingroup' }
interface Section { name: string; fields: Field[] }
interface Agent { user_id: number; name: string; rank: number; grade: number }
interface InGroup {
  code: string; name: string; active: 'Y' | 'N'; user_group_id: number | null; user_group: string | null
  priority: string; call_time: string; color: string; agent_count: number; revision: number
  settings?: Record<string, string>; agents?: Agent[]
}
/** A field label as VICIdial shows it: some catalog labels are still the setting's key (agent_search_method). */
const labelOf = (f: Field) => f.label.includes('_') ? f.label.split('_').map((w) => w.charAt(0).toUpperCase() + w.slice(1)).join(' ') : f.label

/** One "Label: value" line, as on VICIdial's Modify In-Group screen. */
function Row({ label, htmlFor, children }: { label: string; htmlFor?: string; children: ReactNode }) {
  return (
    <div className="vd-row">
      <label className="vd-label" htmlFor={htmlFor}>{label}:</label>
      <span className="vd-value">{children}</span>
    </div>
  )
}

const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function InboundGroups() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/inbound-groups'
  const canEdit = !!session?.permissions.includes('inbound.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const code = params.get('group')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['in-groups', orgId], queryFn: ({ signal }) => readDirectory<InGroup>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="In-Groups" description="The queues inbound calls wait in: their settings and the agents who take their calls." />
      <nav className="sc-tabs" aria-label="In-group screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show In-Groups</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New In-Group</button>}
        {canEdit && <button type="button" className={view === 'copy' ? 'on' : ''} onClick={() => go({ view: 'copy' })}>Copy In-Group</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <GroupForm key="new" base={base} orgId={orgId} others={list.data} onDone={(c) => go({ view: 'modify', group: c })} />
        : view === 'copy' && canEdit ? <CopyFrom<InGroup> label="Copy an in-group" rows={list.data} base={base} render={(source) => <GroupForm key={source.code} base={base} orgId={orgId} copyOf={source} others={list.data} onDone={(c) => go({ view: 'modify', group: c })} />} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} others={list.data} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>In-Group</th><th>Name</th><th>Priority</th><th>Active</th><th>Admin group</th><th>Time</th><th>Agents</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={8} className="sc-empty">No in-groups yet</td></tr>}
                {list.data.map((g) => (
                  <tr key={g.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', group: g.code })}>{g.code}</button></td>
                    <td>{g.name}</td><td>{g.priority}</td><td>{g.active}</td><td>{g.user_group ?? '---ALL---'}</td><td>{g.call_time}</td><td>{g.agent_count}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', group: g.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ base, orgId, code, canEdit, others, onDone }: { base: string; orgId: number; code: string; canEdit: boolean; others: InGroup[]; onDone: () => void }) {
  const group = useQuery({ queryKey: ['in-group', orgId, code], queryFn: async ({ signal }) => (await apiRequest<InGroup>(base + '/' + code, { signal })).data })
  if (group.isPending) return <Skeleton />
  if (group.isError) return <ErrorState message={group.error.message} retry={() => void group.refetch()} />
  return <GroupForm key={group.data.revision} base={base} orgId={orgId} group={group.data} others={others} canEdit={canEdit} onDone={onDone} />
}

function GroupForm({ base, orgId, group, copyOf, others, canEdit = true, onDone }: { base: string; orgId: number; group?: InGroup; copyOf?: InGroup; others: InGroup[]; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const from = group ?? copyOf   // a copy starts from another in-group's settings but is saved as a new one
  const [code, setCode] = useState(group?.code ?? '')
  const [name, setName] = useState(from?.name ?? '')
  const [active, setActive] = useState<'Y' | 'N'>(from?.active ?? 'Y')
  const [team, setTeam] = useState(from?.user_group_id ? String(from.user_group_id) : '')
  const [values, setValues] = useState<Record<string, string>>(from?.settings ?? {})
  const [agents, setAgents] = useState<Record<number, { rank: number; grade: number }>>(
    Object.fromEntries((from?.agents ?? []).map((a) => [a.user_id, { rank: a.rank, grade: a.grade }])))
  const [deleting, setDeleting] = useState(false)
  const [filter, setFilter] = useState('')
  const root = base.replace(/\/inbound-groups$/, '')
  const catalog = useQuery({ queryKey: ['in-group-catalog', orgId], queryFn: async ({ signal }) => (await apiRequest<{ sections: Section[] }>(base + '/catalog', { signal })).data.sections })
  const teams = useQuery({ queryKey: ['ig-teams', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(root + '/teams', signal) })
  const scripts = useQuery({ queryKey: ['ig-scripts', orgId], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(root + '/scripts', signal) })
  const members = useQuery({ queryKey: ['ig-members', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string; active?: boolean }>(root + '/memberships', signal) })
  const get = (f: Field) => values[f.key] ?? from?.settings?.[f.key] ?? f.default
  const settings = Object.fromEntries((catalog.data ?? []).flatMap((s) => s.fields).map((f) => [f.key, get(f)]))
  const body = {
    name, active, user_group_id: team ? Number(team) : null, settings,
    agents: Object.entries(agents).map(([id, a]) => ({ user_id: Number(id), rank: a.rank, grade: a.grade })),
  }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<InGroup>(group ? base + '/' + group.code : base, { method: group ? 'PUT' : 'POST',
      body: JSON.stringify(group ? { expected_revision: group.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['in-groups'] }); await cache.invalidateQueries({ queryKey: ['in-group'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + group!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['in-groups'] }); onDone('') },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const input = (f: Field) => {
    const id = 'ig-' + f.key
    if (f.options) return <select id={id} value={get(f)} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit}>{f.options.map((o) => <option key={o}>{o}</option>)}</select>
    if (f.ref === 'script') return <select id={id} value={get(f)} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit}><option value="">NONE</option>{scripts.data?.map((s) => <option key={s.code} value={s.code}>{s.code} - {s.name}</option>)}</select>
    if (f.ref === 'ingroup') return <select id={id} value={get(f)} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit}><option value="">---NONE---</option>{others.filter((o) => o.code !== group?.code).map((o) => <option key={o.code} value={o.code}>{o.code} - {o.name}</option>)}</select>
    return <input id={id} value={get(f)} maxLength={f.max ?? 255} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit} />
  }
  const setAgent = (id: number, patch: Partial<{ rank: number; grade: number }> | null) =>
    setAgents((now) => { const next = { ...now }; if (patch === null) delete next[id]; else next[id] = { rank: 0, grade: 1, ...now[id], ...patch }; return next })
  const needle = filter.trim().toLowerCase()
  const matches = (f: Field) => !needle || labelOf(f).toLowerCase().includes(needle) || f.key.includes(needle)
  const picked = Object.keys(agents).length
  return (
    <form className="ig-form igm" onSubmit={submit}>
      <div className="vc-card">
        <div className="vc-card-head">
          <h2>{group ? <>Modify In-Group: <b>{group.code}</b></> : copyOf ? <>Copy of <b>{copyOf.code}</b></> : 'Add A New In-Group'}</h2>
          <label className="vc-search"><Search size={14} /><input aria-label="Find a setting" placeholder="Find a setting…" value={filter} onChange={(e) => setFilter(e.target.value)} /></label>
        </div>
        <div className="vd-list">
          {!needle && <>
            <Row label="Group ID" htmlFor="ig-code">{group ? <b className="vd-static">{group.code}</b>
              : <input id="ig-code" value={code} onChange={(e) => setCode(e.target.value)} maxLength={20} required pattern="[A-Za-z0-9_]{1,20}" title="Letters, digits and _ (up to 20)" />}</Row>
            <Row label="Group Name" htmlFor="ig-name"><input id="ig-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={30} disabled={!canEdit} required /></Row>
            <Row label="Active" htmlFor="ig-active"><select id="ig-active" value={active} onChange={(e) => setActive(e.target.value as 'Y' | 'N')} disabled={!canEdit}><option>Y</option><option>N</option></select></Row>
            <Row label="Admin User Group" htmlFor="ig-team">
              <select id="ig-team" value={team} onChange={(e) => setTeam(e.target.value)} disabled={!canEdit}>
                <option value="">---ALL---</option>
                {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
              </select></Row>
          </>}
          {catalog.isPending ? <Skeleton /> : catalog.data?.map((s) => {
            const list = s.fields.filter(matches)
            if (list.length === 0) return null
            return [
              <div key={'h-' + s.name} className="vd-heading">{s.name}</div>,
              ...list.map((f) => <Row key={f.key} label={labelOf(f)} htmlFor={'ig-' + f.key}>{input(f)}</Row>),
            ]
          })}
        </div>
      </div>
      {!needle && (
        <div className="vc-card">
          <div className="vc-card-head"><h2>Agents who take this in-group's calls <b>{picked}</b></h2></div>
          <div className="ig-agents">
            <table>
              <thead><tr><th>Selected</th><th>Agent</th><th>Rank</th><th>Grade</th></tr></thead>
              <tbody>
                {members.data?.length === 0 && <tr><td colSpan={4} className="vc-muted">No members in this workspace.</td></tr>}
                {members.data?.map((m) => {
                  const a = agents[m.id]
                  return (
                    <tr key={m.id} className={a ? 'on' : ''}>
                      <td><input type="checkbox" aria-label={'Take calls: ' + m.name} checked={!!a} disabled={!canEdit} onChange={(e) => setAgent(m.id, e.target.checked ? {} : null)} /></td>
                      <td>{m.name}</td>
                      <td><select aria-label={'Rank ' + m.name} value={a?.rank ?? 0} disabled={!canEdit || !a} onChange={(e) => setAgent(m.id, { rank: Number(e.target.value) })}>{Array.from({ length: 19 }, (_, n) => 9 - n).map((n) => <option key={n}>{n}</option>)}</select></td>
                      <td><select aria-label={'Grade ' + m.name} value={a?.grade ?? 1} disabled={!canEdit || !a} onChange={(e) => setAgent(m.id, { grade: Number(e.target.value) })}>
                        {a && a.grade > 10 && <option value={a.grade}>{a.grade}</option>}
                        {Array.from({ length: 10 }, (_, n) => 10 - n).map((n) => <option key={n}>{n}</option>)}</select></td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}
      {canEdit && (
        <div className="vc-savebar">
          {group && <Button type="button" variant="danger" onClick={() => setDeleting(true)}>Delete this in-group</Button>}
          <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Submit'}</Button>
        </div>
      )}
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this in-group. Reload and try again.' : errorText(save.error)}</p>}
      {deleting && group && (
        <Modal title="Delete in-group?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{group.code} - {group.name} and its agent list will be removed.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
