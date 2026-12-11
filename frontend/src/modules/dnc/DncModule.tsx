import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, EmptyState, PageHeader } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import '../call-times/call-times.css'

interface Result { mode: 'add' | 'delete'; added?: number; already_listed?: number; deleted?: number; not_listed?: number; invalid: number }
interface Row { phone: string; added_at: string }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function DncNumbers() {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const [numbers, setNumbers] = useState('')
  const [mode, setMode] = useState<'add' | 'delete'>('add')
  const [search, setSearch] = useState('')
  const [looked, setLooked] = useState('')
  const total = useQuery({ queryKey: ['dnc', orgId, 'total'], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<Row[]>(base + '?per_page=1', { signal })).meta?.total as number | undefined })
  const found = useQuery({
    queryKey: ['dnc', orgId, 'search', looked], enabled: !!orgId && looked !== '',
    queryFn: async ({ signal }) => (await apiRequest<Row[]>(base + '?per_page=5&search=' + encodeURIComponent(looked), { signal })).data,
  })
  const change = useMutation({
    mutationFn: async () => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode, numbers: numbers.split(/\r?\n/).map((n) => n.trim()).filter(Boolean) }) })).data,
    onSuccess: async () => { setNumbers(''); await cache.invalidateQueries({ queryKey: ['dnc'] }) },
  })
  const download = useMutation({
    mutationFn: async () => {
      const { data } = await apiRequest<{ numbers: string[] }>(base + '/download')
      const url = URL.createObjectURL(new Blob([data.numbers.join('\n') + '\n'], { type: 'text/plain' }))
      const link = document.createElement('a')
      link.href = url
      link.download = 'SYSTEM_INTERNAL-dnc.txt'
      link.click()
      URL.revokeObjectURL(url)
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const submit = (e: FormEvent) => { e.preventDefault(); change.mutate() }
  const r = change.data
  return (
    <div className="sc">
      <PageHeader title="Add or delete numbers from the DNC list" description="A number on the internal DNC list is never dialed, whatever list it is loaded into." />
      <form className="sc-form" onSubmit={submit}>
        <label><span>List</span>
          <select disabled><option>SYSTEM_INTERNAL - INTERNAL DNC LIST</option></select></label>
        <label><span>Phone Numbers (one phone number per line only)</span>
          <textarea rows={8} value={numbers} onChange={(e) => setNumbers(e.target.value)} disabled={!canEdit} required /></label>
        <fieldset className="ct-days">
          <legend>Add or Delete</legend>
          <label className="ct-pick"><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => setMode('add')} disabled={!canEdit} />add</label>
          <label className="ct-pick"><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => setMode('delete')} disabled={!canEdit} />delete</label>
        </fieldset>
        <div className="sc-actions">{canEdit && <Button type="submit" variant="primary" disabled={change.isPending || !numbers.trim()}>{change.isPending ? 'Working…' : 'SUBMIT'}</Button>}</div>
        {change.isError && <p className="sc-error" role="alert">{errorText(change.error)}</p>}
        {r && (
          <p role="status">
            {r.mode === 'add' ? 'Added ' + (r.added ?? 0) + ' numbers, ' + (r.already_listed ?? 0) + ' were already listed' : 'Deleted ' + (r.deleted ?? 0) + ' numbers, ' + (r.not_listed ?? 0) + ' were not listed'}
            {r.invalid > 0 ? ', ' + r.invalid + ' were not valid phone numbers' : ''}.
          </p>
        )}
      </form>

      <form className="sc-form" onSubmit={(e) => { e.preventDefault(); setLooked(search.trim()) }}>
        <h2>DNC LOG SEARCH</h2>
        <label><span>Phone Number</span><input value={search} onChange={(e) => setSearch(e.target.value)} maxLength={20} /></label>
        <div className="sc-actions"><Button type="submit" disabled={!search.trim()}>SUBMIT</Button></div>
        {looked && found.isSuccess && (found.data.length === 0
          ? <p role="status">{looked} is not on the DNC list.</p>
          : <p role="status">{found.data[0]!.phone} is on the DNC list, added {new Date(found.data[0]!.added_at).toLocaleString()}.</p>)}
      </form>

      <div className="sc-form">
        <h2>Download numbers in this list to a file</h2>
        <p>SYSTEM_INTERNAL - INTERNAL DNC LIST{total.data !== undefined ? ' (' + total.data + ' numbers)' : ''}</p>
        <div className="sc-actions"><Button onClick={() => download.mutate()} disabled={download.isPending}>DOWNLOAD</Button></div>
        {download.isError && <p className="sc-error" role="alert">{errorText(download.error)}</p>}
      </div>
    </div>
  )
}
