import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, EmptyState, PageHeader } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import '../call-times/call-times.css'

/** VICIdial's list choices that change several campaign DNC lists at once (add or delete only). */
const ALL_LISTS: [string, string][] = [['ALL_DNC_CAMPAIGNS', 'All campaign DNC lists with camp DNC active'], ['ALL_ACTIVE_CAMPAIGNS', 'All campaign DNC lists for active campaigns'],
  ['ALL_ACTIVE_DNC_CAMPAIGNS', 'All campaign DNC lists with camp DNC active for active campaigns'], ['ALL_CAMPAIGNS', 'All campaign DNC lists']]
interface Result { mode: 'add' | 'delete'; lists?: number; added?: number; already_listed?: number; deleted?: number; not_listed?: number; invalid: number }
interface Row { phone: string; added_at: string }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function DncNumbers() {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const [listId, setListId] = useState('')
  const campaigns = useQuery({ queryKey: ['dnc-campaigns', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<{ id: number; name: string; code: string }[]>('/api/v1/organizations/' + orgId + '/campaigns?per_page=100', { signal })).data })
  const several = ALL_LISTS.some(([key]) => key === listId)   // not one list: nothing to count, search or download
  const scope = listId && !several ? 'campaign_id=' + listId : ''
  const [numbers, setNumbers] = useState('')
  const [mode, setMode] = useState<'add' | 'delete'>('add')
  const [search, setSearch] = useState('')
  const [looked, setLooked] = useState('')
  const [page, setPage] = useState(1)
  const PER_PAGE = 25
  const total = useQuery({ queryKey: ['dnc', orgId, 'total', listId], enabled: !!orgId && !several, queryFn: async ({ signal }) => (await apiRequest<Row[]>(base + '?per_page=1&' + scope, { signal })).meta?.total as number | undefined })
  const found = useQuery({
    queryKey: ['dnc', orgId, 'search', looked, listId], enabled: !!orgId && looked !== '' && !several,
    queryFn: async ({ signal }) => (await apiRequest<Row[]>(base + '?per_page=5&' + scope + '&search=' + encodeURIComponent(looked), { signal })).data,
  })
  const table = useQuery({
    queryKey: ['dnc', orgId, 'table', listId, page], enabled: !!orgId && !several,
    queryFn: async ({ signal }) => { const r = await apiRequest<Row[]>(base + '?per_page=' + PER_PAGE + '&page=' + page + '&' + scope, { signal }); return { rows: r.data, total: (r.meta?.total as number | undefined) ?? r.data.length } },
  })
  const removeOne = useMutation({
    mutationFn: async (phone: string) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode: 'delete', ...(listId && !several ? { campaign_id: Number(listId) } : {}), numbers: [phone] }) })).data,
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['dnc'] }) },
  })
  const change = useMutation({
    mutationFn: async () => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode, ...(several ? { list: listId } : listId ? { campaign_id: Number(listId) } : {}), numbers: numbers.split(/\r?\n/).map((n) => n.trim()).filter(Boolean) }) })).data,
    onSuccess: async () => { setNumbers(''); await cache.invalidateQueries({ queryKey: ['dnc'] }) },
  })
  const download = useMutation({
    mutationFn: async () => {
      const { data } = await apiRequest<{ numbers: string[] }>(base + '/download?' + scope)
      const url = URL.createObjectURL(new Blob([data.numbers.join('\n') + '\n'], { type: 'text/plain' }))
      const link = document.createElement('a')
      link.href = url
      link.download = (listId ? (campaigns.data?.find((c) => String(c.id) === listId)?.code ?? 'campaign') : 'SYSTEM_INTERNAL') + '-dnc.txt'
      link.click()
      URL.revokeObjectURL(url)
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const submit = (e: FormEvent) => { e.preventDefault(); change.mutate() }
  const r = change.data
  return (
    <div className="sc">
      <PageHeader title="Add or delete numbers from the DNC list" description="A number on the internal DNC list is never dialed. A campaign DNC list stops dialing for that campaign when its Use Campaign DNC List is on." />
      <div className="dnc-layout">
        <form className="sc-form" onSubmit={submit}>
          <div className="panel-head"><h2>Change a DNC list</h2><span>One number per line</span></div>
          <div className="panel-body">
            <label><span>List</span>
              <select value={listId} onChange={(e) => { setListId(e.target.value); setPage(1) }}>
                <option value="">SYSTEM_INTERNAL - INTERNAL DNC LIST</option>
                {ALL_LISTS.map(([key, text]) => <option key={key} value={key}>{key} - {text}</option>)}
                {campaigns.data?.map((c) => <option key={c.id} value={c.id}>{c.code} - {c.name} CAMPAIGN DNC LIST</option>)}
              </select></label>
            <label><span>Phone numbers</span>
              <textarea className="dnc-numbers" rows={7} value={numbers} placeholder={'5551230001\n5551230002'} onChange={(e) => setNumbers(e.target.value)} disabled={!canEdit} required /></label>
          </div>
          <div className="panel-foot">
            <div className="seg" role="radiogroup" aria-label="Add or delete">
              <label><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => setMode('add')} disabled={!canEdit} /><span>Add</span></label>
              <label><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => setMode('delete')} disabled={!canEdit} /><span>Delete</span></label>
            </div>
            {canEdit && <Button type="submit" variant="primary" disabled={change.isPending || !numbers.trim()}>{change.isPending ? 'Working…' : mode === 'add' ? 'Add numbers' : 'Remove numbers'}</Button>}
          </div>
          {(change.isError || r) && <div className="panel-body">
            {change.isError && <p className="sc-error" role="alert">{errorText(change.error)}</p>}
            {r && (
          <p role="status">
            {r.lists !== undefined && several ? r.lists + ' campaign list' + (r.lists === 1 ? '' : 's') + ': ' : ''}{r.mode === 'add' ? 'Added ' + (r.added ?? 0) + ' numbers, ' + (r.already_listed ?? 0) + ' were already listed' : 'Deleted ' + (r.deleted ?? 0) + ' numbers, ' + (r.not_listed ?? 0) + ' were not listed'}
            {r.invalid > 0 ? ', ' + r.invalid + ' were not valid phone numbers' : ''}.
          </p>
        )}
          </div>}
        </form>

        <div className="dnc-side">
          <form className="sc-form" onSubmit={(e) => { e.preventDefault(); setLooked(search.trim()) }}>
            <div className="panel-head"><h2>Check a number</h2></div>
            <div className="panel-body">
              <div className="dnc-inline"><input value={search} placeholder="Phone number" aria-label="Phone number" onChange={(e) => setSearch(e.target.value)} maxLength={20} /><Button type="submit" disabled={!search.trim()}>Search</Button></div>
              {looked && found.isSuccess && (found.data.length === 0
          ? <p role="status">{looked} is not on the DNC list.</p>
          : <p role="status">{found.data[0]!.phone} is on the DNC list, added {new Date(found.data[0]!.added_at).toLocaleString()}.</p>)}
            </div>
          </form>
          <div className="sc-form">
            <div className="panel-head"><h2>Download list</h2></div>
            <div className="panel-body">
              <p className="dnc-note">{several ? 'Downloads work on one list at a time. Pick SYSTEM_INTERNAL or one campaign.' : listId ? campaigns.data?.find((c) => String(c.id) === listId)?.code + ' campaign DNC list' : 'SYSTEM_INTERNAL - INTERNAL DNC LIST'}{total.data !== undefined ? ' (' + total.data + ' numbers)' : ''}</p>
              <div><Button onClick={() => download.mutate()} disabled={download.isPending || several}>Download numbers</Button></div>
              {download.isError && <p className="sc-error" role="alert">{errorText(download.error)}</p>}
            </div>
          </div>
        </div>
      </div>
      {!several && <div className="sc-form dnc-table">
        <div className="panel-head"><h2>Numbers on this list</h2><span>{table.data ? table.data.total + ' numbers' : ''}</span></div>
        <div className="panel-body">
          {table.isPending ? <p className="dnc-note">Loading...</p> : table.isError ? <p className="sc-error" role="alert">The list could not be loaded.</p> : table.data.rows.length === 0 ? <p className="dnc-note">No numbers on this list.</p> : (
            <table className="data-table">
              <thead><tr><th>Phone number</th><th>Added</th>{canEdit && <th aria-label="Actions" />}</tr></thead>
              <tbody>{table.data.rows.map((row) => (
                <tr key={row.phone}><td>{row.phone}</td><td>{new Date(row.added_at).toLocaleString()}</td>
                  {canEdit && <td><Button variant="danger" disabled={removeOne.isPending} onClick={() => removeOne.mutate(row.phone)}>Remove</Button></td>}</tr>
              ))}</tbody>
            </table>
          )}
          {removeOne.isError && <p className="sc-error" role="alert">{errorText(removeOne.error)}</p>}
          {table.data && table.data.total > PER_PAGE && <div className="dnc-inline">
            <Button disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
            <span>Page {page} of {Math.ceil(table.data.total / PER_PAGE)}</span>
            <Button disabled={page * PER_PAGE >= table.data.total} onClick={() => setPage(page + 1)}>Next</Button>
          </div>}
        </div>
      </div>}
    </div>
  )
}
