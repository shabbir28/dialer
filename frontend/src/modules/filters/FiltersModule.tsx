import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'
import './filters.css'

const OPERATORS = ['is any of', 'is none of', 'is exactly', 'is anything but', 'contains any of', 'contains none of', 'starts with'] as const
const SINGLE = ['is exactly', 'is anything but', 'starts with']
const FIELDS = ['phone_number', 'first_name', 'last_name', 'state', 'postal_code', 'city', 'owner', 'rank', 'vendor_lead_code', 'source_id']

interface Rule { field: string; operator: (typeof OPERATORS)[number]; values: string[] }
interface LeadFilter {
  code: string
  name: string
  comments: string | null
  user_group_id: number | null
  user_group: string | null
  rules: Rule[]
  revision: number
  updated_at: string
}
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function Filters() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/filters'
  const canEdit = !!session?.permissions.includes('leads.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const code = params.get('filter')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['filters', orgId], queryFn: ({ signal }) => readDirectory<LeadFilter>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="Filters" description="A filter keeps only the leads whose fields match its conditions. Set it as a campaign's Lead Filter." />
      <nav className="sc-tabs" aria-label="Filter screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show Filters</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New Filter</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <FilterForm key="new" base={base} orgId={orgId} onDone={(c) => go({ view: 'modify', filter: c })} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>Filter ID</th><th>Filter name</th><th>Conditions</th><th>Admin group</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={5} className="sc-empty">No filters yet</td></tr>}
                {list.data.map((f) => (
                  <tr key={f.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', filter: f.code })}>{f.code}</button></td>
                    <td>{f.name}</td><td>{f.rules.length}</td><td>{f.user_group ?? '---ALL---'}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', filter: f.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ base, orgId, code, canEdit, onDone }: { base: string; orgId: number; code: string; canEdit: boolean; onDone: () => void }) {
  const filter = useQuery({ queryKey: ['filter', orgId, code], queryFn: async ({ signal }) => (await apiRequest<LeadFilter>(base + '/' + code, { signal })).data })
  if (filter.isPending) return <Skeleton />
  if (filter.isError) return <ErrorState message={filter.error.message} retry={() => void filter.refetch()} />
  return <FilterForm key={filter.data.revision} base={base} orgId={orgId} filter={filter.data} canEdit={canEdit} onDone={onDone} />
}

function FilterForm({ base, orgId, filter, canEdit = true, onDone }: { base: string; orgId: number; filter?: LeadFilter; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const [code, setCode] = useState(filter?.code ?? '')
  const [name, setName] = useState(filter?.name ?? '')
  const [comments, setComments] = useState(filter?.comments ?? '')
  const [group, setGroup] = useState(filter?.user_group_id ? String(filter.user_group_id) : '')
  const [rules, setRules] = useState<{ field: string; operator: Rule['operator']; values: string }[]>(
    (filter?.rules ?? [{ field: 'state', operator: 'is any of' as const, values: [] as string[] }]).map((r) => ({ ...r, values: r.values.join(', ') })))
  const [listId, setListId] = useState('')
  const [deleting, setDeleting] = useState(false)
  const teams = useQuery({ queryKey: ['filter-groups', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base.replace(/\/filters$/, '/teams'), signal) })
  const lists = useQuery({ queryKey: ['filter-lists', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base.replace(/\/filters$/, '/lead-lists'), signal) })
  const apiRules = rules.map((r) => ({ field: r.field, operator: r.operator, values: r.values.split(',').map((v) => v.trim()).filter(Boolean) }))
  const body = { name, comments: comments || null, user_group_id: group ? Number(group) : null, rules: apiRules }
  const edit = (i: number, patch: Partial<(typeof rules)[number]>) => setRules(rules.map((r, at) => at === i ? { ...r, ...patch } : r))
  const save = useMutation({
    mutationFn: async () => (await apiRequest<LeadFilter>(filter ? base + '/' + filter.code : base, { method: filter ? 'PUT' : 'POST',
      body: JSON.stringify(filter ? { expected_revision: filter.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['filters'] }); await cache.invalidateQueries({ queryKey: ['filter'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + filter!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['filters'] }); onDone('') },
  })
  const count = useMutation({
    mutationFn: async () => (await apiRequest<{ matched: number; total: number }>(base + '/' + filter!.code + '/preview', { method: 'POST', body: JSON.stringify({ list_id: Number(listId) }) })).data,
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  return (
    <form className="sc-form" onSubmit={submit}>
      <h2>{filter ? 'Modify filter: ' + filter.code : 'Add a new filter'}</h2>
      <label><span>Filter ID</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={20} disabled={!!filter} required pattern="[A-Za-z0-9_]{1,20}" /></label>
      <label><span>Filter Name</span><input value={name} onChange={(e) => setName(e.target.value)} maxLength={30} disabled={!canEdit} required /></label>
      <label><span>Filter Comments</span><input value={comments} onChange={(e) => setComments(e.target.value)} maxLength={255} disabled={!canEdit} /></label>
      <label><span>Admin User Group</span>
        <select value={group} onChange={(e) => setGroup(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <fieldset className="fl-rules" disabled={!canEdit}>
        <legend>Conditions (a lead must pass every one)</legend>
        {rules.map((r, i) => (
          <div className="fl-rule" key={i}>
            <input aria-label="Lead field" list="fl-fields" value={r.field} onChange={(e) => edit(i, { field: e.target.value })} maxLength={64} pattern="[a-zA-Z0-9_\-]{1,64}" required />
            <select aria-label="Match" value={r.operator} onChange={(e) => edit(i, { operator: e.target.value as Rule['operator'] })}>
              {OPERATORS.map((o) => <option key={o}>{o}</option>)}
            </select>
            <input aria-label="Values" placeholder={SINGLE.includes(r.operator) ? 'one value' : 'values, separated by commas'} value={r.values} onChange={(e) => edit(i, { values: e.target.value })} required />
            <Button onClick={() => setRules(rules.filter((_, at) => at !== i))} disabled={rules.length === 1}>Remove</Button>
          </div>
        ))}
        <datalist id="fl-fields">{FIELDS.map((f) => <option key={f} value={f} />)}</datalist>
        <Button onClick={() => setRules([...rules, { field: '', operator: 'is any of', values: '' }])} disabled={rules.length >= 12}>Add condition</Button>
      </fieldset>
      {filter && (
        <div className="fl-test">
          <select aria-label="List to test" value={listId} onChange={(e) => setListId(e.target.value)}>
            <option value="">Test on a list…</option>
            {lists.data?.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </select>
          <Button onClick={() => count.mutate()} disabled={!listId || count.isPending}>Test filter</Button>
          {count.data && <span role="status">{count.data.matched} of {count.data.total} leads pass (saved version)</span>}
          {count.isError && <span className="sc-error" role="alert">{errorText(count.error)}</span>}
        </div>
      )}
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && filter && <Button variant="danger" onClick={() => setDeleting(true)}>Delete filter</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this filter. Reload and try again.' : errorText(save.error)}</p>}
      {deleting && filter && (
        <Modal title="Delete filter?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{filter.code} - {filter.name} will be removed. A filter a campaign still uses cannot be deleted.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
