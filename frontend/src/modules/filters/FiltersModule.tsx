import { useState, type FormEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Activity, List as ListIcon, Pencil, Plus, Search } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../campaigns/campaigns.css'
import './filters.css'

/** A condition of a filter made before Filter SQL (field, comparison, values). */
interface Rule { field: string; operator: string; values: string[] }
interface LeadFilter {
  code: string
  name: string
  comments: string | null
  user_group_id: number | null
  user_group: string | null
  sql: string | null
  rules: Rule[]
  revision: number
  updated_at: string
}
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

/** An SQL string literal: the quote doubled, as VICIdial's Filter SQL writes it. */
const literal = (value: string) => "'" + value.replace(/'/g, "''") + "'"

/** A filter made before Filter SQL, written as the Filter SQL that does the same. */
export function rulesToSql(rules: Rule[]): string {
  return rules.map((rule) => {
    const field = rule.field.replace(/[^A-Za-z0-9_]/g, '')
    const values = rule.values.map(literal)
    const like = (v: string, pattern: (s: string) => string) => field + ' LIKE ' + literal(pattern(v.replace(/[\\%_]/g, (m) => '\\' + m)))
    switch (rule.operator) {
      case 'is any of': return field + ' IN (' + values.join(', ') + ')'
      case 'is none of': return field + ' NOT IN (' + values.join(', ') + ')'
      case 'is exactly': return field + ' = ' + values[0]
      case 'is anything but': return field + ' != ' + values[0]
      case 'starts with': return like(rule.values[0] ?? '', (v) => v + '%')
      case 'contains any of': return '(' + rule.values.map((v) => like(v, (s) => '%' + s + '%')).join(' OR ') + ')'
      case 'contains none of': return '(' + rule.values.map((v) => like(v, (s) => '%' + s + '%').replace(' LIKE ', ' NOT LIKE ')).join(' AND ') + ')'
      default: return ''
    }
  }).filter(Boolean).join(' AND ')
}

/** The Filters page on its own (Settings): the same screens as the Filters tab of the Filters page. */
export function Filters() {
  return (
    <div className="sc">
      <PageHeader title="Filters" description="VICIdial lead filters: a Filter SQL a campaign uses as its Lead Filter." />
      <FiltersPanel />
    </div>
  )
}

/**
 * VICIdial's Filters screens: Show Filters, Add A New Filter and Modify, each filter being its Filter SQL. With a hopper, the
 * live hopper is the third choice of the same row.
 */
export function FiltersPanel({ hopper }: { hopper?: ReactNode }) {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const base = '/api/v1/organizations/' + orgId + '/filters'
  const canEdit = !!session?.permissions.includes('leads.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = hopper && (params.get('view') === 'hopper' || params.get('tab') === 'hopper') ? 'hopper' : params.get('view') ?? 'list'
  const code = params.get('filter')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['filters', orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<LeadFilter>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  const needle = search.trim().toLowerCase()
  const shown = (list.data ?? []).filter((f) => !needle || [f.code, f.name, f.sql ?? rulesToSql(f.rules)].some((v) => v.toLowerCase().includes(needle)))
  return (
    <div className="fl-page">
      <nav className="fl-seg" aria-label="Filter screens">
        <button type="button" className={view === 'list' || view === 'modify' ? 'on' : ''} aria-current={view === 'list' ? 'page' : undefined} onClick={() => go({})}>
          <ListIcon size={15} aria-hidden="true" />Show Filters{list.data && <em>{list.data.length}</em>}
        </button>
        {canEdit && (
          <button type="button" className={view === 'add' ? 'on' : ''} aria-current={view === 'add' ? 'page' : undefined} onClick={() => go({ view: 'add' })}>
            <Plus size={15} aria-hidden="true" />Add A New Filter
          </button>
        )}
        {hopper && (
          <button type="button" className={view === 'hopper' ? 'on' : ''} aria-current={view === 'hopper' ? 'page' : undefined} onClick={() => go({ view: 'hopper' })}>
            <Activity size={15} aria-hidden="true" />Hopper<span className="fl-live"><i aria-hidden="true" />live</span>
          </button>
        )}
      </nav>
      {view === 'hopper' ? hopper
        : list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <FilterForm key="new" base={base} orgId={orgId} onDone={(c) => go(c ? { view: 'modify', filter: c } : {})} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : (
          <div className="vc-card fl-listing">
            <div className="fl-listing-head">
              <h2>Filter listings</h2>
              <label className="fl-search"><Search size={14} aria-hidden="true" />
                <input aria-label="Find a filter" placeholder="Find by ID, name or SQL…" value={search} onChange={(e) => setSearch(e.target.value)} />
              </label>
            </div>
            <div className="vc-scroll">
              <table className="vc-table fl-table">
                <thead><tr><th>Filter ID</th><th>Filter Name</th><th>Filter SQL</th><th aria-label="Modify" /></tr></thead>
                <tbody>
                  {shown.length === 0 && (
                    <tr><td colSpan={4} className="vc-muted">{needle ? 'No filter matches "' + search.trim() + '".' : 'No filters yet.' + (canEdit ? ' Add one with Add A New Filter.' : '')}</td></tr>
                  )}
                  {shown.map((f) => {
                    const sql = f.sql ?? rulesToSql(f.rules)
                    return (
                      <tr key={f.code} onClick={() => go({ view: 'modify', filter: f.code })}>
                        <td><button type="button" className="fl-code" onClick={(e) => { e.stopPropagation(); go({ view: 'modify', filter: f.code }) }}>{f.code}</button></td>
                        <td className="fl-name">{f.name}</td>
                        <td><code className="fl-sql" title={sql}>{sql}</code></td>
                        <td className="fl-act">
                          <button type="button" className="fl-edit" onClick={(e) => { e.stopPropagation(); go({ view: 'modify', filter: f.code }) }}>
                            <Pencil size={13} aria-hidden="true" />{canEdit ? 'Modify' : 'View'}
                          </button>
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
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

/** One "Label: value" line, as on VICIdial's screens. */
function Row({ label, children, help }: { label: string; children: ReactNode; help?: string }) {
  return (
    <div className="vd-row">
      <span className="vd-label">{label}:</span>
      <span className="vd-value">{children}{help && <small className="fl-help">{help}</small>}</span>
    </div>
  )
}

function FilterForm({ base, orgId, filter, canEdit = true, onDone }: { base: string; orgId: number; filter?: LeadFilter; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const converted = !!filter && !filter.sql && filter.rules.length > 0
  const [code, setCode] = useState(filter?.code ?? '')
  const [name, setName] = useState(filter?.name ?? '')
  const [comments, setComments] = useState(filter?.comments ?? '')
  const [sql, setSql] = useState(filter?.sql ?? (converted ? rulesToSql(filter.rules) : ''))
  const [listId, setListId] = useState('')
  const [deleting, setDeleting] = useState(false)
  const lists = useQuery({ queryKey: ['filter-lists', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base.replace(/\/filters$/, '/lead-lists'), signal) })
  // Every admin sees every filter (VICIdial's ---ALL---); a filter keeps the admin group it may already have.
  const body = { name, comments: comments || null, user_group_id: filter?.user_group_id ?? null, sql }
  const dirty = !filter || converted || name !== filter.name || (comments || null) !== filter.comments || sql !== (filter.sql ?? '')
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
    <form className="vc-card fl-form" onSubmit={submit}>
      <div className="vc-card-head"><h2>{filter ? <>Modify a filter: <b>{filter.code}</b></> : 'Add a new filter'}</h2></div>
      <div className="vd-list">
        <Row label="Filter ID">
          <input aria-label="Filter ID" value={code} onChange={(e) => setCode(e.target.value)} maxLength={20} disabled={!!filter} required pattern="[A-Za-z0-9_\-]{1,20}"
            title="Letters, digits, - and _ (no spaces), up to 20" />
        </Row>
        <Row label="Filter Name"><input aria-label="Filter Name" value={name} onChange={(e) => setName(e.target.value)} maxLength={30} disabled={!canEdit} required /></Row>
        <Row label="Filter Comments"><input aria-label="Filter Comments" value={comments} onChange={(e) => setComments(e.target.value)} maxLength={255} disabled={!canEdit} /></Row>
        <div className="vd-row fl-sql-row">
          <span className="vd-label">Filter SQL:</span>
          <span className="vd-value fl-sql-value">
            <textarea aria-label="Filter SQL" value={sql} onChange={(e) => setSql(e.target.value)} disabled={!canEdit} required rows={5} spellCheck={false}
              placeholder={"LEFT(phone_number,3) IN ('210','214','305')"} />
            {converted && <small className="fl-note">This filter was made with conditions. They are shown here as Filter SQL; Submit saves them that way.</small>}
          </span>
        </div>
        {filter && (
          <Row label="Test filter">
            <select aria-label="List to test" value={listId} onChange={(e) => setListId(e.target.value)}>
              <option value="">Choose a list…</option>
              {lists.data?.map((l) => <option key={l.id} value={l.id}>{l.id} - {l.name}</option>)}
            </select>
            <Button onClick={() => count.mutate()} disabled={!listId || count.isPending}>{count.isPending ? 'Counting…' : 'Test'}</Button>
            {count.data && <span role="status" className="fl-count">{count.data.matched.toLocaleString()} of {count.data.total.toLocaleString()} leads pass{dirty ? ' (saved version)' : ''}</span>}
            {count.isError && <span className="vc-error" role="alert">{errorText(count.error)}</span>}
          </Row>
        )}
      </div>
      {save.isError && <p className="vc-error fl-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this filter. Reload and try again.' : errorText(save.error)}</p>}
      {canEdit && (
        <div className="fl-actions">
          {filter && <Button variant="danger" onClick={() => setDeleting(true)}>Delete this filter</Button>}
          <Button type="submit" variant="primary" disabled={save.isPending || !dirty}>{save.isPending ? 'Saving…' : 'Submit'}</Button>
        </div>
      )}
      {deleting && filter && (
        <Modal title="Delete filter?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{filter.code} - {filter.name} will be removed. A filter a campaign still uses cannot be deleted.</p>
          {remove.isError && <p className="vc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
