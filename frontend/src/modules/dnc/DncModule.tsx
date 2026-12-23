import { useEffect, useRef, useState, type FormEvent } from 'react'
import { keepPreviousData, useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarPlus, ChevronLeft, ChevronRight, Copy, Download, MoreHorizontal, Phone, Plus, Search, ShieldBan, ShieldCheck, Trash2, X } from 'lucide-react'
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
const ALL = 'all'
interface Result { mode: 'add' | 'delete'; lists?: number; added?: number; already_listed?: number; deleted?: number; not_listed?: number; invalid: number }
interface Row { phone: string; added_at: string; campaign_id: number | null }
interface Campaign { id: number; name: string; code: string; parent_id?: number | null; archived_at?: string | null }
interface DncList { id: string; name: string }   // id '' is the internal list, otherwise a campaign id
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
const plural = (n: number, word: string) => n.toLocaleString() + ' ' + word + (n === 1 ? '' : 's')
/** The numbers of a filter: every list, the internal list, or a campaign together with its user groups. */
const listParam = (id: string) => id === ALL ? '&all=1' : id ? '&campaign_id=' + id + '&with_groups=1' : ''
const rowList = (row: Row) => row.campaign_id === null ? '' : String(row.campaign_id)

export function DncNumbers() {
  const { orgId, session, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const campaignsQuery = useQuery({ queryKey: ['dnc-campaigns', orgId], enabled: !!orgId,
    queryFn: async ({ signal }) => (await apiRequest<Campaign[]>('/api/v1/organizations/' + orgId + '/campaigns?per_page=100', { signal })).data })
  const campaigns = (campaignsQuery.data ?? []).filter((c) => !c.archived_at)
  const lists: DncList[] = [{ id: '', name: 'Internal' }, ...campaigns.map((c) => {
    const parent = campaigns.find((p) => p.id === c.parent_id)
    return { id: String(c.id), name: (parent ? parent.name + ' › ' : '') + c.name }
  })]
  // The filter shows the campaigns only; a campaign's user groups count and show under it.
  const tops = lists.filter((l) => !l.id || !campaigns.find((c) => String(c.id) === l.id)?.parent_id)
  const groupsOf = (id: string) => campaigns.filter((c) => String(c.parent_id) === id).map((c) => String(c.id))
  const nameOf = (id: string) => lists.find((l) => l.id === id)?.name ?? 'Campaign'
  const fullName = (id: string) => id === ALL ? 'every DNC list' : id ? 'the ' + nameOf(id) + ' DNC list' : 'the internal DNC list'
  const count = (key: string, param: string) => ({ queryKey: ['dnc', orgId, 'count', key], enabled: !!orgId,
    queryFn: async ({ signal }: { signal: AbortSignal }) => Number((await apiRequest<Row[]>(base + '?per_page=1' + param, { signal })).meta?.total ?? 0) })
  const midnight = new Date(); midnight.setHours(0, 0, 0, 0)
  const [allTotal, today, ...perList] = useQueries({ queries: [count('all', '&all=1'), count('today', '&all=1&added_since=' + encodeURIComponent(midnight.toISOString())),
    ...tops.map((l) => count(l.id || 'internal', listParam(l.id)))] })
  const [filter, setFilter] = useState(ALL)
  const [todayOnly, setTodayOnly] = useState(false)
  const since = todayOnly ? '&added_since=' + encodeURIComponent(midnight.toISOString()) : ''
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const typed = search.replace(/\D/g, '')
  const numbers = useQuery({
    queryKey: ['dnc', orgId, 'numbers', filter, todayOnly, typed.length >= 3 ? typed : '', page], enabled: !!orgId, placeholderData: keepPreviousData,
    queryFn: async ({ signal }) => { const r = await apiRequest<Row[]>(base + '?per_page=' + PAGE + '&page=' + page + listParam(filter) + since + (typed.length >= 3 ? '&search=' + typed : ''), { signal }); return { rows: r.data, total: Number(r.meta?.total ?? r.data.length) } },
  })
  const rows = numbers.data?.rows ?? []
  const total = numbers.data?.total ?? 0
  const pages = Math.max(1, Math.ceil(total / PAGE))
  const key = (row: Row) => rowList(row) + ':' + row.phone
  const [picked, setPicked] = useState<Row[]>([])
  const [fresh, setFresh] = useState<string[]>([])
  const [confirm, setConfirm] = useState<Row[] | null>(null)
  const [adding, setAdding] = useState(false)
  const choose = (id: string, today = false) => { setFilter(id); setTodayOnly(today); setPage(1); setPicked([]) }
  const remove = useMutation({
    mutationFn: async (gone: Row[]) => {
      let removed = 0
      for (const id of [...new Set(gone.map(rowList))]) {   // one request per list
        const result = (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode: 'delete', ...(id ? { campaign_id: Number(id) } : {}), numbers: gone.filter((r) => rowList(r) === id).map((r) => r.phone) }) })).data
        removed += result.deleted ?? 0
      }
      return removed
    },
    onSuccess: async (removed, gone) => {
      setConfirm(null); setPicked([])
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      notify(gone.length === 1 ? showPhone(gone[0]!.phone) + ' removed from ' + fullName(rowList(gone[0]!)) : plural(removed, 'number') + ' removed')
    },
  })
  const download = useMutation({
    mutationFn: async () => {
      const wanted = filter === ALL ? lists : lists.filter((l) => l.id === filter || (filter !== '' && groupsOf(filter).includes(l.id)))
      const lines = ['phone,list']
      for (const l of wanted) {
        const { data } = await apiRequest<{ numbers: string[] }>(base + '/download?' + listParam(l.id).slice(1))
        for (const phone of data.numbers) lines.push(phone + ',"' + (l.id ? l.name.replace(/"/g, '""') : 'Internal') + '"')
      }
      const url = URL.createObjectURL(new Blob([lines.join('\n') + '\n'], { type: 'text/csv' }))
      const link = document.createElement('a')
      link.href = url
      link.download = 'dnc-' + (filter === ALL ? 'all-lists' : filter ? (campaigns.find((c) => String(c.id) === filter)?.code ?? 'campaign') : 'internal') + '.csv'
      link.click()
      URL.revokeObjectURL(url)
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const isPicked = (row: Row) => picked.some((p) => key(p) === key(row))
  const allPicked = rows.length > 0 && rows.every(isPicked)
  const from = total === 0 ? 0 : (page - 1) * PAGE + 1
  const value = (n: number | undefined) => n === undefined ? '—' : n.toLocaleString()

  return (
    <div className="sc dnc">
      <header className="dnc-top">
        <div>
          <h1>DNC Numbers</h1>
          <p>Numbers on a DNC list are never dialed. The internal list covers every campaign; a campaign list covers its own campaign.</p>
        </div>
        <div className="dnc-top-actions">
          <Button onClick={() => download.mutate()} disabled={download.isPending}><Download size={14} aria-hidden="true" />{download.isPending ? 'Preparing…' : 'Export'}</Button>
          {canEdit && <Button variant="primary" onClick={() => setAdding(true)}><Plus size={14} aria-hidden="true" />Add numbers</Button>}
        </div>
      </header>
      {download.isError && <p className="sc-error" role="alert">{errorText(download.error)}</p>}

      <div className="dnc-stats" role="group" aria-label="Show">
        <button type="button" className={'dnc-stat' + (filter === ALL && !todayOnly ? ' on' : '')} aria-pressed={filter === ALL && !todayOnly} onClick={() => choose(ALL)}>
          <span className="dnc-stat-icon red"><ShieldBan aria-hidden="true" /></span><small>Total blocked</small><b>{value(allTotal?.data)}</b></button>
        <button type="button" className={'dnc-stat' + (todayOnly ? ' on' : '')} aria-pressed={todayOnly} onClick={() => choose(ALL, !todayOnly)}>
          <span className="dnc-stat-icon green"><CalendarPlus aria-hidden="true" /></span><small>Added today</small><b>{today?.data === undefined ? '—' : today.data > 0 ? '+' + today.data.toLocaleString() : '0'}</b></button>
        <button type="button" className={'dnc-stat' + (filter === '' && !todayOnly ? ' on' : '')} aria-pressed={filter === '' && !todayOnly} onClick={() => choose('')}>
          <span className="dnc-stat-icon blue"><ShieldCheck aria-hidden="true" /></span><small>Internal list</small><b>{value(perList[0]?.data)}</b></button>
      </div>

      <section className="dnc-panel" aria-label="DNC numbers">
        <div className="dnc-panel-bar">
          <div className="dnc-filter" role="tablist" aria-label="Show the numbers of">
            <button type="button" role="tab" aria-selected={filter === ALL} className={filter === ALL ? 'on' : ''} onClick={() => choose(ALL, todayOnly)}>All<em>{value(allTotal?.data)}</em></button>
            {tops.map((l, index) => (
              <button key={l.id || 'internal'} type="button" role="tab" aria-selected={filter === l.id} className={filter === l.id ? 'on' : ''} onClick={() => choose(l.id, todayOnly)}>
                {l.name}<em>{value(perList[index]?.data)}</em></button>
            ))}
          </div>
          {todayOnly && <button type="button" className="dnc-chip" onClick={() => choose(filter)} aria-label="Show every day, not only today">Added today<X aria-hidden="true" /></button>}
          <label className="search-input dnc-search"><Search aria-hidden="true" />
            <input value={search} inputMode="tel" maxLength={20} placeholder="Search number or last 4 digits" aria-label="Search numbers"
              onChange={(e) => { setSearch(e.target.value); setPage(1); setPicked([]) }} /></label>
        </div>

        {picked.length > 0 && canEdit && (
          <div className="dnc-selection" role="region" aria-label="Selected numbers">
            <b>{plural(picked.length, 'number')} selected</b>
            <button type="button" className="dnc-link" onClick={() => setPicked([])}><X size={13} aria-hidden="true" />Clear</button>
            <Button variant="danger" onClick={() => setConfirm(picked)}><Trash2 size={13} aria-hidden="true" />Remove</Button>
          </div>
        )}

        <table className="dnc-table">
          <thead><tr>
            {canEdit && <th className="dnc-check"><input type="checkbox" aria-label="Select every number on this page" checked={allPicked} disabled={rows.length === 0}
              onChange={() => setPicked(allPicked ? [] : rows)} /></th>}
            <th>Number</th><th>List</th><th>Added</th><th className="dnc-act"><span className="sr-only">Actions</span></th>
          </tr></thead>
          <tbody>
            {numbers.isError ? <tr><td colSpan={5} className="dnc-empty"><span className="sc-error" role="alert">{errorText(numbers.error)}</span> <button type="button" className="dnc-link" onClick={() => void numbers.refetch()}>Try again</button></td></tr>
              : numbers.isPending ? <tr><td colSpan={5} className="dnc-empty">Loading numbers…</td></tr>
              : rows.length === 0 ? <tr><td colSpan={5} className="dnc-empty">
                  <span className="dnc-empty-icon" aria-hidden="true"><ShieldBan /></span>
                  <b>{typed.length >= 3 ? 'No matching number' : typed ? 'Keep typing' : todayOnly ? 'Nothing added today' : 'No blocked numbers'}</b>
                  <span>{typed.length >= 3 ? 'Nothing here contains ' + typed + '.' : typed ? 'Type at least 3 digits.' : todayOnly ? 'Numbers added since midnight show up here.' : canEdit ? 'Add numbers to keep them from being dialed.' : 'Nothing is on this list.'}</span>
                </td></tr>
              : rows.map((row) => {
                const isNew = fresh.includes(lastTen(row.phone))
                const on = isPicked(row)
                return (
                  <tr key={key(row)} className={(isNew ? 'is-new ' : '') + (on ? 'is-picked' : '')}>
                    {canEdit && <td className="dnc-check"><input type="checkbox" aria-label={'Select ' + showPhone(row.phone)} checked={on}
                      onChange={() => setPicked(on ? picked.filter((p) => key(p) !== key(row)) : [...picked, row])} /></td>}
                    <td><span className="dnc-number"><span className="dnc-dot" aria-hidden="true"><Phone /></span><b>{showPhone(row.phone)}</b>{isNew && <span className="dnc-new">New</span>}</span></td>
                    <td><span className={'dnc-badge' + (row.campaign_id === null ? ' internal' : '')}>{row.campaign_id === null ? 'Internal' : nameOf(rowList(row))}</span></td>
                    <td className="dnc-muted" title={new Date(row.added_at).toLocaleString()}>{ago(row.added_at)}</td>
                    <td className="dnc-act"><RowMenu name={showPhone(row.phone)} items={[
                      { label: 'Copy number', icon: Copy, run: () => { void navigator.clipboard?.writeText(lastTen(row.phone)); notify(showPhone(row.phone) + ' copied') } },
                      ...(canEdit ? [{ label: 'Remove from ' + (row.campaign_id === null ? 'Internal' : nameOf(rowList(row))), icon: Trash2, danger: true, run: () => setConfirm([row]) }] : []),
                    ]} /></td>
                  </tr>
                )
              })}
          </tbody>
        </table>

        {total > 0 && <div className="dnc-foot">
          <span>{typed.length >= 3 ? total.toLocaleString() + (total === 1 ? ' match' : ' matches') : 'Showing ' + from.toLocaleString() + '–' + Math.min(total, page * PAGE).toLocaleString() + ' of ' + total.toLocaleString()}</span>
          {total > PAGE && <span className="dnc-pager">
            <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => { setPage(page - 1); setPicked([]) }}><ChevronLeft aria-hidden="true" /></button>
            <span>Page {page} of {pages}</span>
            <button type="button" aria-label="Next page" disabled={page >= pages} onClick={() => { setPage(page + 1); setPicked([]) }}><ChevronRight aria-hidden="true" /></button>
          </span>}
        </div>}
      </section>

      {adding && <NumbersEditor base={base} lists={lists} initialList={filter === ALL ? '' : filter} onClose={() => setAdding(false)}
        onAdded={(phones, listId) => {
          setFresh(phones.map(lastTen)); setPicked([])
          if (filter !== ALL && filter !== listId && !groupsOf(filter).includes(listId)) { setFilter(ALL); setTodayOnly(false) }
          if (phones.length === 1) setSearch(lastTen(phones[0]!))
          setPage(1)
        }} />}

      {confirm && (
        <Modal title={confirm.length === 1 ? 'Remove this number?' : 'Remove ' + confirm.length + ' numbers?'} onClose={() => { if (!remove.isPending) setConfirm(null) }}>
          <div className="ll-confirm">
            <p>Remove {confirm.length === 1 ? <><b>{showPhone(confirm[0]!.phone)}</b> from {fullName(rowList(confirm[0]!))}</> : <b>{plural(confirm.length, 'number')}</b>}? {confirm.length === 1 ? 'It' : 'They'} can be dialed again.</p>
            {remove.isError && <p className="ll-confirm-error" role="alert">{errorText(remove.error)}</p>}
            <div className="actions">
              <Button disabled={remove.isPending} onClick={() => setConfirm(null)}>Cancel</Button>
              <Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(confirm)}>{remove.isPending ? 'Removing…' : 'Remove'}</Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}

/** A row's actions behind one "…" button; the menu closes on a pick, a click outside, Escape or scrolling. */
function RowMenu({ name, items }: { name: string; items: { label: string; icon: typeof Copy; danger?: boolean; run: () => void }[] }) {
  const button = useRef<HTMLButtonElement>(null)
  const [at, setAt] = useState<{ top: number; right: number } | null>(null)
  useEffect(() => {
    if (!at) return
    const close = () => setAt(null)
    const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') { close(); button.current?.focus() } }
    const away = (event: MouseEvent) => { if (!(event.target as Element).closest('.dnc-menu, .dnc-more')) close() }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', escape)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', escape); window.removeEventListener('scroll', close, true); window.removeEventListener('resize', close) }
  }, [at])
  return <>
    <button ref={button} type="button" className="dnc-more" aria-haspopup="menu" aria-expanded={!!at} aria-label={'Actions for ' + name}
      onClick={() => { const r = button.current?.getBoundingClientRect(); setAt(at || !r ? null : { top: r.bottom + 4, right: window.innerWidth - r.right }) }}>
      <MoreHorizontal aria-hidden="true" />
    </button>
    {at && <div className="dnc-menu" role="menu" style={{ top: at.top, right: at.right }}>
      {items.map((item) => <button key={item.label} type="button" role="menuitem" className={item.danger ? 'danger' : undefined} onClick={() => { setAt(null); item.run() }}>
        <item.icon aria-hidden="true" />{item.label}</button>)}
    </div>}
  </>
}

/** Add or remove several numbers: on one list, or on several campaign lists at once. */
function NumbersEditor({ base, lists, initialList, onClose, onAdded }: {
  base: string; lists: DncList[]; initialList: string; onClose: () => void; onAdded: (phones: string[], listId: string) => void
}) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const [mode, setMode] = useState<'add' | 'delete'>('add')
  const [target, setTarget] = useState(initialList)
  const [text, setText] = useState('')
  const entered = text.split(/[\r\n,;]+/).map((n) => n.trim()).filter(Boolean)
  const valid = entered.filter(isPhone)
  const several = SEVERAL.some(([k]) => k === target)
  const targetName = several ? SEVERAL.find(([k]) => k === target)![1] : target ? lists.find((l) => l.id === target)?.name + ' DNC list' : 'Internal DNC list'
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({
      mode, ...(several ? { list: target } : target ? { campaign_id: Number(target) } : {}), numbers: entered }) })).data,
    onSuccess: async (result) => {
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      const skipped = result.invalid > 0 ? ', ' + result.invalid + ' skipped' : ''
      notify(mode === 'add'
        ? plural(result.added ?? 0, 'number') + ' added to ' + targetName + (result.already_listed ? ', ' + result.already_listed + ' already there' : '') + skipped
        : plural(result.deleted ?? 0, 'number') + ' removed from ' + targetName + (result.not_listed ? ', ' + result.not_listed + ' were not on it' : '') + skipped)
      if (mode === 'add' && !several) onAdded(valid, target)
      onClose()
    },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); if (valid.length) save.mutate() }
  return (
    <Modal title={mode === 'add' ? 'Add numbers to DNC' : 'Remove numbers from DNC'} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="dnc-editor" onSubmit={submit}>
        <div className="dnc-seg" role="radiogroup" aria-label="Add or remove">
          <label><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => setMode('add')} /><span>Add</span></label>
          <label><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => setMode('delete')} /><span>Remove</span></label>
        </div>
        <label className="dnc-field"><span>{mode === 'add' ? 'Add to' : 'Remove from'}</span>
          <select value={target} onChange={(e) => setTarget(e.target.value)}>
            {lists.map((l) => <option key={l.id || 'internal'} value={l.id}>{l.id ? l.name + ' DNC list' : 'Internal DNC list (every campaign)'}</option>)}
            <optgroup label="Several campaign lists at once">{SEVERAL.map(([k, label]) => <option key={k} value={k}>{label}</option>)}</optgroup>
          </select></label>
        <label className="dnc-field"><span>Phone numbers</span>
          <textarea rows={7} value={text} autoFocus placeholder={'One per line, or separated by commas\n(209) 259-2594\n2095550123'} onChange={(e) => setText(e.target.value)} /></label>
        <p className="dnc-ready" aria-live="polite">{entered.length === 0 ? 'Paste a column from a spreadsheet or type the numbers.'
          : <>{plural(valid.length, 'number')} ready{entered.length > valid.length && <em> · {entered.length - valid.length} not a phone number</em>}</>}</p>
        {save.isError && <p className="ll-confirm-error" role="alert">{errorText(save.error)}</p>}
        <div className="actions">
          <Button disabled={save.isPending} onClick={onClose}>Cancel</Button>
          <Button type="submit" variant={mode === 'add' ? 'primary' : 'danger'} disabled={save.isPending || valid.length === 0}>
            {save.isPending ? 'Saving…' : (mode === 'add' ? 'Add ' : 'Remove ') + (valid.length > 0 ? plural(valid.length, 'number') : 'numbers')}</Button>
        </div>
      </form>
    </Modal>
  )
}
