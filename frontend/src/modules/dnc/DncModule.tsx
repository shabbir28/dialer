import { useState, type FormEvent } from 'react'
import { keepPreviousData, useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Download, Phone, Search, ShieldBan, ShieldCheck, ShieldMinus, ShieldPlus, Trash2 } from 'lucide-react'
import { Button, EmptyState, Modal } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import '../call-times/call-times.css'
import './dnc.css'

/** VICIdial's choices that change several campaign DNC lists at once (add or remove only). */
const SEVERAL: [string, string][] = [['ALL_CAMPAIGNS', 'Every campaign list'], ['ALL_ACTIVE_CAMPAIGNS', 'Lists of active campaigns'],
  ['ALL_DNC_CAMPAIGNS', 'Campaigns with Use Campaign DNC on'], ['ALL_ACTIVE_DNC_CAMPAIGNS', 'Active campaigns with Use Campaign DNC on']]
const PAGE = 25
interface Result { mode: 'add' | 'delete'; lists?: number; added?: number; already_listed?: number; deleted?: number; not_listed?: number; invalid: number }
interface Row { phone: string; added_at: string }
interface Campaign { id: number; name: string; code: string; parent_id?: number | null; archived_at?: string | null }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'
/** 12095550123 → (209) 555-0123; anything else stays as stored. */
const showPhone = (phone: string) => {
  const ten = phone.length === 11 && phone.startsWith('1') ? phone.slice(1) : phone
  return ten.length === 10 ? '(' + ten.slice(0, 3) + ') ' + ten.slice(3, 6) + '-' + ten.slice(6) : phone
}
const lastTen = (value: string) => value.replace(/\D/g, '').slice(-10)
const isPhone = (value: string) => /^[0-9]{7,15}$/.test(value.replace(/\D/g, ''))
const ago = (iso: string) => {
  const seconds = (Date.parse(iso) - Date.now()) / 1000
  const units: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]
  const format = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' })
  for (const [unit, size] of units) if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit)
  return 'just now'
}

export function DncNumbers() {
  const { orgId, session, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const campaignsQuery = useQuery({ queryKey: ['dnc-campaigns', orgId], enabled: !!orgId,
    queryFn: async ({ signal }) => (await apiRequest<Campaign[]>('/api/v1/organizations/' + orgId + '/campaigns?per_page=100', { signal })).data })
  const campaigns = (campaignsQuery.data ?? []).filter((c) => !c.archived_at)
  // One list at a time: '' is the internal list, otherwise a campaign id.
  const [listId, setListId] = useState('')
  const lists = [{ id: '', name: 'Internal', hint: 'Every campaign' }, ...campaigns.map((c) => { const parent = campaigns.find((p) => p.id === c.parent_id); return { id: String(c.id), name: parent ? parent.name + ' › ' + c.name : c.name, hint: 'Campaign list' } })]
  const counts = useQueries({ queries: lists.map((l) => ({
    queryKey: ['dnc', orgId, 'count', l.id], enabled: !!orgId,
    queryFn: async ({ signal }: { signal: AbortSignal }) => Number((await apiRequest<Row[]>(base + '?per_page=1' + (l.id ? '&campaign_id=' + l.id : ''), { signal })).meta?.total ?? 0),
  })) })
  const countOf = (id: string) => counts[lists.findIndex((l) => l.id === id)]?.data
  const current = lists.find((l) => l.id === listId) ?? lists[0]!
  const listName = listId ? current.name + ' DNC list' : 'Internal DNC list'
  const scope = listId ? '&campaign_id=' + listId : ''
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const typed = search.replace(/\D/g, '')
  const numbers = useQuery({
    queryKey: ['dnc', orgId, 'numbers', listId, typed.length >= 3 ? typed : '', page], enabled: !!orgId, placeholderData: keepPreviousData,
    queryFn: async ({ signal }) => { const r = await apiRequest<Row[]>(base + '?per_page=' + PAGE + '&page=' + page + scope + (typed.length >= 3 ? '&search=' + typed : ''), { signal }); return { rows: r.data, total: Number(r.meta?.total ?? r.data.length) } },
  })
  const total = numbers.data?.total ?? 0
  const pages = Math.max(1, Math.ceil(total / PAGE))
  const [text, setText] = useState('')
  const [mode, setMode] = useState<'add' | 'delete'>('add')
  const [target, setTarget] = useState('')   // '' = the open list; otherwise one of SEVERAL
  const [fresh, setFresh] = useState<string[]>([])
  const [removing, setRemoving] = useState<Row | null>(null)
  const targetName = target ? SEVERAL.find(([key]) => key === target)?.[1] ?? '' : listName
  const change = useMutation({
    mutationFn: async (input: { mode: 'add' | 'delete'; numbers: string[] }) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({
      mode: input.mode, ...(target ? { list: target } : listId ? { campaign_id: Number(listId) } : {}), numbers: input.numbers }) })).data,
    onSuccess: async (result, input) => {
      setText('')
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      if (input.mode === 'add' && !target) {
        setFresh(input.numbers.map(lastTen))
        if (input.numbers.length === 1 && (result.added ?? 0) + (result.already_listed ?? 0) > 0) { setSearch(lastTen(input.numbers[0]!)); setPage(1) }
      }
    },
  })
  const pickList = (id: string) => { setListId(id); setPage(1); setSearch(''); setFresh([]); change.reset() }
  const entered = text.split(/[\r\n,;]+/).map((n) => n.trim()).filter(Boolean)
  const valid = entered.filter(isPhone).length
  const submit = (e: FormEvent) => { e.preventDefault(); if (entered.length) change.mutate({ mode, numbers: entered }) }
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
      link.download = (listId ? (campaigns.find((c) => String(c.id) === listId)?.code ?? 'campaign') : 'SYSTEM_INTERNAL') + '-dnc.txt'
      link.click()
      URL.revokeObjectURL(url)
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const r = change.data
  const from = total === 0 ? 0 : (page - 1) * PAGE + 1
  const blocked = counts.reduce((sum, q) => sum + (q.data ?? 0), 0)

  return (
    <div className="sc dnc">
      <header className="dnc-hero">
        <span className="dnc-hero-icon" aria-hidden="true"><ShieldBan /></span>
        <div className="dnc-hero-text">
          <h1>Do-not-call lists</h1>
          <p>A number on the internal list is never dialed. A campaign list blocks its campaign when Use Campaign DNC List is on.</p>
        </div>
        <div className="dnc-hero-stat" aria-live="polite"><b>{counts.some((q) => q.isPending) ? '…' : blocked.toLocaleString()}</b><span>blocked in all lists</span></div>
        <Button onClick={() => download.mutate()} disabled={download.isPending} title={'Download the ' + listName}><Download size={14} aria-hidden="true" />{download.isPending ? 'Preparing…' : 'Download'}</Button>
      </header>
      {download.isError && <p className="sc-error" role="alert">{errorText(download.error)}</p>}

      <nav className="dnc-tabs" aria-label="DNC lists">
        {lists.map((l) => (
          <button key={l.id || 'internal'} type="button" className={l.id === listId ? 'on' : ''} aria-pressed={l.id === listId} title={l.hint} onClick={() => pickList(l.id)}>
            {l.id === '' && <ShieldBan aria-hidden="true" />}{l.name}<em>{countOf(l.id) === undefined ? '…' : countOf(l.id)!.toLocaleString()}</em>
          </button>
        ))}
      </nav>

      <div className="dnc-grid">
        <section className="dnc-card dnc-list" aria-label={'Numbers on the ' + listName}>
          <div className="dnc-card-head">
            <div><h2>{listName}</h2><small>{listId ? 'Blocks this campaign only' : 'Blocks every campaign'}</small></div>
            <label className="search-input dnc-search"><Search aria-hidden="true" />
              <input value={search} inputMode="tel" maxLength={20} placeholder="Find a number or its last 4 digits" aria-label="Find a number"
                onChange={(e) => { setSearch(e.target.value); setPage(1) }} /></label>
          </div>
          {numbers.isError ? <div className="dnc-empty"><p className="sc-error" role="alert">{errorText(numbers.error)}</p><Button onClick={() => void numbers.refetch()}>Try again</Button></div>
            : numbers.isPending ? <div className="dnc-empty"><p>Loading numbers…</p></div>
            : numbers.data.rows.length === 0 ? <div className="dnc-empty">
              <span className="dnc-empty-icon" aria-hidden="true"><ShieldCheck /></span>
              <b>{typed.length >= 3 ? 'No match' : typed ? 'Keep typing' : 'Nothing blocked here'}</b>
              <p>{typed.length >= 3 ? 'No number on this list contains ' + typed + '.' : typed ? 'Type at least 3 digits.' : 'Numbers you add to this list show up here.'}</p>
            </div>
            : <>
              <ul className="dnc-rows">
                {numbers.data.rows.map((row) => {
                  const isNew = fresh.includes(lastTen(row.phone))
                  return (
                    <li key={row.phone} className={isNew ? 'is-new' : undefined}>
                      <span className="dnc-avatar" aria-hidden="true"><Phone /></span>
                      <b className="dnc-phone">{showPhone(row.phone)}</b>
                      {isNew && <span className="dnc-new">New</span>}
                      <time dateTime={row.added_at} title={new Date(row.added_at).toLocaleString()}>Added {ago(row.added_at)}</time>
                      {canEdit && <button type="button" className="dnc-remove" title="Remove from this list" aria-label={'Remove ' + showPhone(row.phone)} onClick={() => setRemoving(row)}><Trash2 aria-hidden="true" /></button>}
                    </li>
                  )
                })}
              </ul>
              <div className="dnc-foot">
                <span>{typed.length >= 3 ? total.toLocaleString() + ' matching' : from.toLocaleString() + '–' + Math.min(total, page * PAGE).toLocaleString() + ' of ' + total.toLocaleString()}</span>
                {total > PAGE && <span className="dnc-pager">
                  <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => setPage(page - 1)}><ChevronLeft aria-hidden="true" /></button>
                  <button type="button" aria-label="Next page" disabled={page >= pages} onClick={() => setPage(page + 1)}><ChevronRight aria-hidden="true" /></button>
                </span>}
              </div>
            </>}
        </section>

        <form className={'dnc-card dnc-add' + (mode === 'delete' ? ' is-remove' : '')} onSubmit={submit}>
          <div className="dnc-card-head">
            <div className="dnc-add-title"><span className="dnc-add-icon" aria-hidden="true">{mode === 'add' ? <ShieldPlus /> : <ShieldMinus />}</span>
              <h2>{mode === 'add' ? 'Block numbers' : 'Unblock numbers'}</h2></div>
            {canEdit && <div className="seg" role="radiogroup" aria-label="Add or remove">
              <label><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => { setMode('add'); change.reset() }} /><span>Add</span></label>
              <label><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => { setMode('delete'); change.reset() }} /><span>Remove</span></label>
            </div>}
          </div>
          <div className="dnc-add-body">
            {!canEdit ? <p className="dnc-note">You can look at the DNC lists. Ask a manager to add or remove numbers.</p> : <>
              <label className="dnc-target"><span>{mode === 'add' ? 'Add to' : 'Remove from'}</span>
                <select value={target} onChange={(e) => { setTarget(e.target.value); change.reset() }}>
                  <option value="">{listName}</option>
                  <optgroup label="Several campaign lists at once">{SEVERAL.map(([key, label]) => <option key={key} value={key}>{label}</option>)}</optgroup>
                </select></label>
              <textarea className="dnc-numbers" rows={5} value={text} aria-label="Phone numbers, one per line"
                placeholder={'Paste or type numbers, one per line\n(209) 259-2594\n2095550123'} onChange={(e) => setText(e.target.value)} />
              <div className="dnc-ready" aria-live="polite">
                {entered.length === 0 ? <span>Commas and new lines both work.</span> : <>
                  <span className="ok">{valid} ready</span>
                  {entered.length > valid && <span className="bad">{entered.length - valid} not a phone number</span>}
                </>}
              </div>
              <Button type="submit" variant={mode === 'add' ? 'primary' : 'danger'} disabled={change.isPending || valid === 0}>
                {change.isPending ? 'Saving…' : (mode === 'add' ? 'Add ' : 'Remove ') + (valid > 1 ? valid + ' numbers' : 'number')}</Button>
            </>}
            {change.isError && <p className="sc-error" role="alert">{errorText(change.error)}</p>}
            {r && <p className={'dnc-result' + (r.mode === 'delete' ? ' is-remove' : '')} role="status">
              {r.mode === 'add'
                ? <><b>{r.added ?? 0} added</b> to {targetName}{r.already_listed ? ' · ' + r.already_listed + ' already there' : ''}</>
                : <><b>{r.deleted ?? 0} removed</b> from {targetName}{r.not_listed ? ' · ' + r.not_listed + ' were not on it' : ''}</>}
              {target && r.lists !== undefined ? ' (' + r.lists + ' list' + (r.lists === 1 ? '' : 's') + ')' : ''}
              {r.invalid > 0 ? ' · ' + r.invalid + ' skipped' : ''}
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
