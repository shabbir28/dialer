import { useState, type FormEvent } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Download, Search, Trash2 } from 'lucide-react'
import { Button, EmptyState, Modal, PageHeader } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import '../call-times/call-times.css'
import './dnc.css'

/** VICIdial's list choices that change several campaign DNC lists at once (add or remove only). */
const ALL_LISTS: [string, string][] = [['ALL_CAMPAIGNS', 'Every campaign list'], ['ALL_ACTIVE_CAMPAIGNS', 'Campaign lists of active campaigns'],
  ['ALL_DNC_CAMPAIGNS', 'Campaign lists with Use Campaign DNC on'], ['ALL_ACTIVE_DNC_CAMPAIGNS', 'Active campaigns with Use Campaign DNC on']]
const PAGE = 25
interface Result { mode: 'add' | 'delete'; lists?: number; added?: number; already_listed?: number; deleted?: number; not_listed?: number; invalid: number }
interface Row { phone: string; added_at: string }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'
/** 12095550123 → (209) 555-0123; anything else stays as stored. */
const showPhone = (phone: string) => {
  const ten = phone.length === 11 && phone.startsWith('1') ? phone.slice(1) : phone
  return ten.length === 10 ? '(' + ten.slice(0, 3) + ') ' + ten.slice(3, 6) + '-' + ten.slice(6) : phone
}
const lastTen = (value: string) => value.replace(/\D/g, '').slice(-10)

export function DncNumbers() {
  const { orgId, session, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const campaigns = useQuery({ queryKey: ['dnc-campaigns', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<{ id: number; name: string; code: string }[]>('/api/v1/organizations/' + orgId + '/campaigns?per_page=100', { signal })).data })
  const [listId, setListId] = useState('')
  const several = ALL_LISTS.some(([key]) => key === listId)   // several lists: add or remove only, nothing to show
  const scope = listId && !several ? '&campaign_id=' + listId : ''
  const listName = several ? ALL_LISTS.find(([key]) => key === listId)?.[1] ?? '' : listId ? (campaigns.data?.find((c) => String(c.id) === listId)?.name ?? 'Campaign') + ' DNC list' : 'Internal DNC list'
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const typed = search.replace(/\D/g, '')
  const filter = typed.length >= 3 ? '&search=' + typed : ''
  const numbers = useQuery({
    queryKey: ['dnc', orgId, 'numbers', listId, typed.length >= 3 ? typed : '', page], enabled: !!orgId && !several, placeholderData: keepPreviousData,
    queryFn: async ({ signal }) => { const r = await apiRequest<Row[]>(base + '?per_page=' + PAGE + '&page=' + page + scope + filter, { signal }); return { rows: r.data, total: Number(r.meta?.total ?? r.data.length) } },
  })
  const total = numbers.data?.total ?? 0
  const pages = Math.max(1, Math.ceil(total / PAGE))
  const [text, setText] = useState('')
  const [mode, setMode] = useState<'add' | 'delete'>('add')
  const [fresh, setFresh] = useState<string[]>([])   // the last ten digits of the numbers just added, marked New in the table
  const [removing, setRemoving] = useState<Row | null>(null)
  const pickList = (value: string) => { setListId(value); setPage(1); setSearch(''); setFresh([]); change.reset() }
  const change = useMutation({
    mutationFn: async (input: { mode: 'add' | 'delete'; numbers: string[] }) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({
      mode: input.mode, ...(several ? { list: listId } : listId ? { campaign_id: Number(listId) } : {}), numbers: input.numbers }) })).data,
    onSuccess: async (result, input) => {
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      if (input.mode === 'add') {
        setFresh(input.numbers.map(lastTen))
        // One number: the table jumps to it, so it is plain where it went.
        if (input.numbers.length === 1 && (result.added ?? 0) + (result.already_listed ?? 0) > 0) { setSearch(lastTen(input.numbers[0]!)); setPage(1) }
      }
    },
  })
  const entered = text.split(/[\r\n,;]+/).map((n) => n.trim()).filter(Boolean)
  const submit = (e: FormEvent) => { e.preventDefault(); if (entered.length) change.mutate({ mode, numbers: entered }, { onSuccess: () => setText('') }) }
  const removeOne = useMutation({
    mutationFn: async (row: Row) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode: 'delete', ...(listId ? { campaign_id: Number(listId) } : {}), numbers: [row.phone] }) })).data,
    onSuccess: async (_r, row) => { setRemoving(null); await cache.invalidateQueries({ queryKey: ['dnc'] }); notify(showPhone(row.phone) + ' removed from the ' + listName) },
  })
  const download = useMutation({
    mutationFn: async () => {
      const { data } = await apiRequest<{ numbers: string[] }>(base + '/download?' + scope.slice(1))
      const url = URL.createObjectURL(new Blob([data.numbers.join('\n') + '\n'], { type: 'text/plain' }))
      const link = document.createElement('a')
      link.href = url
      link.download = (listId ? (campaigns.data?.find((c) => String(c.id) === listId)?.code ?? 'campaign') : 'SYSTEM_INTERNAL') + '-dnc.txt'
      link.click()
      URL.revokeObjectURL(url)
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const r = change.data
  const from = total === 0 ? 0 : (page - 1) * PAGE + 1

  return (
    <div className="sc dnc">
      <PageHeader title="DNC numbers" description="Numbers on a DNC list are never dialed. The internal list covers every campaign; a campaign list covers its campaign when Use Campaign DNC List is on.">
        <Button onClick={() => download.mutate()} disabled={download.isPending || several}><Download size={14} aria-hidden="true" />{download.isPending ? 'Preparing…' : 'Download'}</Button>
      </PageHeader>

      <div className="dnc-bar">
        <label className="dnc-pick"><span>List</span>
          <select value={listId} onChange={(e) => pickList(e.target.value)}>
            <option value="">Internal DNC list (every campaign)</option>
            {!!campaigns.data?.length && <optgroup label="Campaign DNC lists">{campaigns.data.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</optgroup>}
            <optgroup label="Several campaign lists at once (add or remove only)">{ALL_LISTS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}</optgroup>
          </select></label>
        {!several && <span className="dnc-count">{numbers.isPending ? '…' : (typed.length >= 3 ? total.toLocaleString() + ' matching' : total.toLocaleString() + (total === 1 ? ' number' : ' numbers'))}</span>}
        {download.isError && <span className="sc-error" role="alert">{errorText(download.error)}</span>}
      </div>

      <div className="dnc-grid">
        <section className="sc-form dnc-list" aria-label={'Numbers on the ' + listName}>
          <div className="panel-head">
            <h2>Numbers on this list</h2>
            {!several && <label className="search-input dnc-search"><Search aria-hidden="true" />
              <input value={search} inputMode="tel" maxLength={20} placeholder="Find a number or its last 4 digits" aria-label="Find a number"
                onChange={(e) => { setSearch(e.target.value); setPage(1) }} /></label>}
          </div>
          {several ? <p className="dnc-empty">These choices change several campaign lists at once. Pick the internal list or one campaign to see its numbers.</p>
            : numbers.isError ? <p className="dnc-empty sc-error" role="alert">{errorText(numbers.error)} <Button onClick={() => void numbers.refetch()}>Try again</Button></p>
            : numbers.isPending ? <p className="dnc-empty">Loading numbers…</p>
            : numbers.data.rows.length === 0 ? <p className="dnc-empty">{typed.length >= 3 ? 'No number on this list contains ' + typed + '.' : typed ? 'Type at least 3 digits to find a number.' : 'No numbers on this list yet. Add some on the right.'}</p>
            : <>
              <table className="dnc-table">
                <thead><tr><th>Phone number</th><th>Added</th>{canEdit && <th aria-label="Remove" />}</tr></thead>
                <tbody>
                  {numbers.data.rows.map((row) => (
                    <tr key={row.phone} className={fresh.includes(lastTen(row.phone)) ? 'is-new' : undefined}>
                      <td><b>{showPhone(row.phone)}</b>{fresh.includes(lastTen(row.phone)) && <span className="dnc-new">New</span>}</td>
                      <td className="dnc-when">{new Date(row.added_at).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })}</td>
                      {canEdit && <td className="dnc-act"><button type="button" className="dnc-remove" title="Remove from this list" aria-label={'Remove ' + showPhone(row.phone)} onClick={() => setRemoving(row)}><Trash2 aria-hidden="true" /></button></td>}
                    </tr>
                  ))}
                </tbody>
              </table>
              {total > PAGE && <div className="dnc-pager">
                <span>{from.toLocaleString()}–{Math.min(total, page * PAGE).toLocaleString()} of {total.toLocaleString()}</span>
                <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => setPage(page - 1)}><ChevronLeft aria-hidden="true" /></button>
                <button type="button" aria-label="Next page" disabled={page >= pages} onClick={() => setPage(page + 1)}><ChevronRight aria-hidden="true" /></button>
              </div>}
            </>}
        </section>

        <form className="sc-form dnc-add" onSubmit={submit}>
          <div className="panel-head">
            <h2>{mode === 'add' ? 'Add numbers' : 'Remove numbers'}</h2>
            {canEdit && <div className="seg" role="radiogroup" aria-label="Add or remove">
              <label><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => { setMode('add'); change.reset() }} /><span>Add</span></label>
              <label><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => { setMode('delete'); change.reset() }} /><span>Remove</span></label>
            </div>}
          </div>
          <div className="panel-body">
            {!canEdit ? <p className="dnc-note">You can look at the DNC lists. Ask a manager to add or remove numbers.</p> : <>
              <p className="dnc-note">{mode === 'add' ? 'Goes on: ' : 'Comes off: '}<b>{listName}</b></p>
              <textarea className="dnc-numbers" rows={6} value={text} aria-label="Phone numbers, one per line"
                placeholder={'One number per line\n(209) 259-2594\n2095550123'} onChange={(e) => setText(e.target.value)} />
              <Button type="submit" variant={mode === 'add' ? 'primary' : 'danger'} disabled={change.isPending || entered.length === 0}>
                {change.isPending ? 'Saving…' : (mode === 'add' ? 'Add ' : 'Remove ') + (entered.length > 1 ? entered.length + ' numbers' : 'number')}</Button>
            </>}
            {change.isError && <p className="sc-error" role="alert">{errorText(change.error)}</p>}
            {r && <p className="dnc-result" role="status">
              {r.mode === 'add'
                ? <><b>{r.added ?? 0} added</b> to the {listName}{r.already_listed ? ', ' + r.already_listed + ' already on it' : ''}</>
                : <><b>{r.deleted ?? 0} removed</b> from the {listName}{r.not_listed ? ', ' + r.not_listed + ' were not on it' : ''}</>}
              {several && r.lists !== undefined ? ' (' + r.lists + ' campaign list' + (r.lists === 1 ? '' : 's') + ')' : ''}
              {r.invalid > 0 ? '. ' + r.invalid + ' not a phone number' + (r.invalid === 1 ? '' : 's') : ''}.
            </p>}
          </div>
        </form>
      </div>

      {removing && (
        <Modal title="Remove this number?" onClose={() => { if (!removeOne.isPending) setRemoving(null) }}>
          <div className="ll-confirm">
            <p>Remove <b>{showPhone(removing.phone)}</b> from the {listName}? It can be dialed again.</p>
            {removeOne.isError && <p className="ll-confirm-error" role="alert">{errorText(removeOne.error)}</p>}
            <div className="actions">
              <Button disabled={removeOne.isPending} onClick={() => setRemoving(null)}>Cancel</Button>
              <Button variant="danger" disabled={removeOne.isPending} onClick={() => removeOne.mutate(removing)}>{removeOne.isPending ? 'Removing…' : 'Remove'}</Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}
