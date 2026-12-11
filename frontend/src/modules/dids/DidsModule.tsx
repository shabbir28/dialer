import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'
import '../inbound-groups/inbound-groups.css'

interface Field { key: string; label: string; type: 'text' | 'select'; options?: string[]; default: string; max?: number; ref?: 'ingroup' }
interface Section { name: string; fields: Field[] }
interface Did { id: number; name: string; number: string; status: string; description: string; carrier: string; active: 'Y' | 'N'; user_group: string | null; route: string; record_call: string }
interface Detail { id: number; name: string; number: string; status: string; version: number; user_group_id: number | null; settings: Record<string, string> }
const fieldErrors = (error: unknown) => error instanceof ApiError ? Object.entries(error.fields) : []

export function Dids() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/inbound/dids'
  const canEdit = !!session?.permissions.includes('inbound.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const id = params.get('did')
  const list = useQuery({ queryKey: ['dids', orgId], queryFn: ({ signal }) => readDirectory<Did>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="DIDs" description="Inbound numbers and what happens to a call that arrives on each. Numbers are added on the Numbers page." />
      <nav className="sc-tabs" aria-label="DID screens">
        <button type="button" className={!id ? 'on' : ''} onClick={() => setParams({})}>Show DIDs</button>
        <Link to="/numbers" className="sc-tablink">Numbers (add, import, live routing)</Link>
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : id ? <Modify key={id} base={base} orgId={orgId} id={id} canEdit={canEdit} onDone={() => setParams({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>DID</th><th>Description</th><th>Carrier</th><th>Active</th><th>Admin group</th><th>Route</th><th>Rec</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={8} className="sc-empty">No numbers yet</td></tr>}
                {list.data.map((d) => (
                  <tr key={d.id}>
                    <td><button type="button" className="sc-link" onClick={() => setParams({ did: String(d.id) })}>{d.number}</button></td>
                    <td>{d.description}</td><td>{d.carrier}</td><td>{d.active}</td><td>{d.user_group ?? '---ALL---'}</td><td>{d.route}</td><td>{d.record_call}</td>
                    <td><button type="button" className="sc-link" onClick={() => setParams({ did: String(d.id) })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ base, orgId, id, canEdit, onDone }: { base: string; orgId: number; id: string; canEdit: boolean; onDone: () => void }) {
  const did = useQuery({ queryKey: ['did', orgId, id], queryFn: async ({ signal }) => (await apiRequest<Detail>(base + '/' + id, { signal })).data })
  if (did.isPending) return <Skeleton />
  if (did.isError) return <ErrorState message={did.error.message} retry={() => void did.refetch()} />
  return <DidForm key={did.data.version} base={base} orgId={orgId} did={did.data} canEdit={canEdit} onDone={onDone} />
}

function DidForm({ base, orgId, did, canEdit, onDone }: { base: string; orgId: number; did: Detail; canEdit: boolean; onDone: () => void }) {
  const cache = useQueryClient()
  const root = base.replace(/\/inbound\/dids$/, '')
  const [values, setValues] = useState<Record<string, string>>(did.settings)
  const [team, setTeam] = useState(did.user_group_id ? String(did.user_group_id) : '')
  const catalog = useQuery({ queryKey: ['did-catalog', orgId], queryFn: async ({ signal }) => (await apiRequest<{ sections: Section[] }>(base + '/catalog', { signal })).data.sections })
  const teams = useQuery({ queryKey: ['did-teams', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(root + '/teams', signal) })
  const groups = useQuery({ queryKey: ['did-ingroups', orgId], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(root + '/inbound-groups', signal) })
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Detail>(base + '/' + did.id, { method: 'PUT', body: JSON.stringify({ expected_version: did.version, user_group_id: team ? Number(team) : null, settings: values }) })).data,
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['dids'] }); await cache.invalidateQueries({ queryKey: ['did'] }); onDone() },
  })
  const set = (key: string, value: string) => setValues({ ...values, [key]: value })
  // Copy DID: take the settings of another DID (the number itself stays); they are saved with SUBMIT.
  const others = useQuery({ queryKey: ['did-others', orgId], queryFn: ({ signal }) => readDirectory<Did>(base, signal) })
  const [copyFrom, setCopyFrom] = useState('')
  const [copyError, setCopyError] = useState('')
  async function copySettings() {
    setCopyError('')
    try {
      const { data } = await apiRequest<Detail>(base + '/' + copyFrom)
      setValues(data.settings); setTeam(data.user_group_id ? String(data.user_group_id) : '')
    } catch { setCopyError('The DID could not be copied.') }
  }
  const input = (f: Field) => {
    const id = 'did-' + f.key
    const v = values[f.key] ?? f.default
    if (f.options) return <select id={id} value={v} onChange={(e) => set(f.key, e.target.value)} disabled={!canEdit}>{f.options.map((o) => <option key={o}>{o}</option>)}</select>
    if (f.ref === 'ingroup') return <select id={id} value={v} onChange={(e) => set(f.key, e.target.value)} disabled={!canEdit}><option value="">---NONE---</option><option value="AGENTDIRECT">AGENTDIRECT</option>{groups.data?.map((g) => <option key={g.code} value={g.code}>{g.code} - {g.name}</option>)}</select>
    return <input id={id} value={v} maxLength={f.max ?? 255} onChange={(e) => set(f.key, e.target.value)} disabled={!canEdit} />
  }
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const errors = fieldErrors(save.error)
  return (
    <form className="sc-form ig-form" onSubmit={submit}>
      <h2>Modify DID: {did.number}</h2>
      {canEdit && (
        <div className="sc-actions">
          <label><span>Copy settings from another DID</span>
            <select value={copyFrom} onChange={(e) => setCopyFrom(e.target.value)}>
              <option value="">Choose a DID</option>
              {others.data?.filter((o) => o.id !== did.id).map((o) => <option key={o.id} value={o.id}>{o.number}{o.description ? ' - ' + o.description : ''}</option>)}
            </select></label>
          <Button onClick={() => void copySettings()} disabled={!copyFrom}>Copy DID settings</Button>
          {copyError && <span className="sc-error" role="alert">{copyError}</span>}
        </div>
      )}
      <label><span>Admin User Group</span>
        <select value={team} onChange={(e) => setTeam(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      {catalog.isPending ? <Skeleton /> : catalog.data?.map((s, i) => (
        <details key={s.name} className="ig-section" open={i < 2}>
          <summary>{s.name}</summary>
          <div className="ig-grid">{s.fields.map((f) => <label key={f.key} htmlFor={'did-' + f.key}><span>{f.label}</span>{input(f)}</label>)}</div>
        </details>
      ))}
      <div className="sc-actions">{canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}<Button onClick={onDone}>Back</Button></div>
      {save.isError && (
        <div className="sc-error" role="alert">
          {save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this DID. Reload and try again.' : errors.length === 0 ? 'The change could not be saved.'
            : errors.map(([k, m]) => <p key={k}>{k.replace('settings.', '')}: {m}</p>)}
        </div>
      )}
    </form>
  )
}
