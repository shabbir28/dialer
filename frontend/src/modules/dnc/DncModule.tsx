import { useState, type FormEvent } from 'react'
import { keepPreviousData, useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Download, ListPlus, Plus, Search, ShieldBan, Trash2 } from 'lucide-react'
import { Button, EmptyState, Modal, PageHeader } from '../../ui'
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
const plural = (n: number, word: string) => n.toLocaleString() + ' ' + word + (n === 1 ? '' : 's')

export function DncNumbers() {
  const { orgId, session, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/dnc-numbers'
  const canEdit = !!session?.permissions.includes('compliance.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const campaignsQuery = useQuery({ queryKey: ['dnc-campaigns', orgId], enabled: !!orgId,
    queryFn: async ({ signal }) => (await apiRequest<Campaign[]>('/api/v1/organizations/' + orgId + '/campaigns?per_page=100', { signal })).data })
  const campaigns = (campaignsQuery.data ?? []).filter((c) => !c.archived_at)
  // One list at a time: '' is the internal list, otherwise a campaign id.
  const lists = [{ id: '', name: 'Internal DNC list' }, ...campaigns.map((c) => {
    const parent = campaigns.find((p) => p.id === c.parent_id)
    return { id: String(c.id), name: (parent ? parent.name + ' › ' : '') + c.name }
  })]
  const counts = useQueries({ queries: lists.map((l) => ({
    queryKey: ['dnc', orgId, 'count', l.id], enabled: !!orgId,
    queryFn: async ({ signal }: { signal: AbortSignal }) => Number((await apiRequest<Row[]>(base + '?per_page=1' + (l.id ? '&campaign_id=' + l.id : ''), { signal })).meta?.total ?? 0),
  })) })
  const [listId, setListId] = useState('')
  const listName = lists.find((l) => l.id === listId)?.name ?? 'Internal DNC list'
  const scope = listId ? '&campaign_id=' + listId : ''
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const typed = search.replace(/\D/g, '')
  const numbers = useQuery({
    queryKey: ['dnc', orgId, 'numbers', listId, typed.length >= 3 ? typed : '', page], enabled: !!orgId, placeholderData: keepPreviousData,
    queryFn: async ({ signal }) => { const r = await apiRequest<Row[]>(base + '?per_page=' + PAGE + '&page=' + page + scope + (typed.length >= 3 ? '&search=' + typed : ''), { signal }); return { rows: r.data, total: Number(r.meta?.total ?? r.data.length) } },
  })
  const rows = numbers.data?.rows ?? []
  const total = numbers.data?.total ?? 0
  const pages = Math.max(1, Math.ceil(total / PAGE))
  const [picked, setPicked] = useState<string[]>([])
  const [fresh, setFresh] = useState<string[]>([])
  const [confirm, setConfirm] = useState<string[] | null>(null)   // the numbers waiting for "Remove?"
  const [editor, setEditor] = useState<'add' | 'delete' | null>(null)
  const pickList = (id: string) => { setListId(id); setPage(1); setSearch(''); setFresh([]); setPicked([]) }
  const remove = useMutation({
    mutationFn: async (phones: string[]) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode: 'delete', ...(listId ? { campaign_id: Number(listId) } : {}), numbers: phones }) })).data,
    onSuccess: async (result, phones) => {
      setConfirm(null); setPicked([])
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      notify((phones.length === 1 ? showPhone(phones[0]!) : plural(result.deleted ?? 0, 'number')) + ' removed from the ' + listName)
    },
  })
  // One number typed in the bar above the table goes straight onto the open list.
  const [quick, setQuick] = useState('')
  const addOne = useMutation({
    mutationFn: async (phone: string) => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({ mode: 'add', ...(listId ? { campaign_id: Number(listId) } : {}), numbers: [phone] }) })).data,
    onSuccess: async (result, phone) => {
      setQuick('')
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      setFresh([lastTen(phone)]); setSearch(''); setPage(1)
      notify(result.added ? showPhone(lastTen(phone)) + ' added to the ' + listName : showPhone(lastTen(phone)) + ' is already on the ' + listName)
    },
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
  const allPicked = rows.length > 0 && rows.every((row) => picked.includes(row.phone))
  const from = total === 0 ? 0 : (page - 1) * PAGE + 1

  return (
    <div className="sc dnc">
      <PageHeader title="DNC Numbers" description="Numbers on a DNC list are never dialed. The internal list covers every campaign; a campaign list covers its own campaign." />
      {download.isError && <p className="sc-error" role="alert">{errorText(download.error)}</p>}

      <div className="dnc-split">
        <nav className="dnc-lists" aria-label="DNC lists">
          <h2>DNC lists</h2>
          {lists.map((l, index) => (
            <button key={l.id || 'internal'} type="button" className={l.id === listId ? 'on' : ''} aria-current={l.id === listId ? 'true' : undefined} onClick={() => pickList(l.id)}>
              {l.id === '' && <ShieldBan aria-hidden="true" />}<span>{l.id === '' ? 'Internal' : l.name}</span>
              <em>{counts[index]?.data === undefined ? '·' : counts[index]!.data!.toLocaleString()}</em>
            </button>
          ))}
        </nav>

        <section className="dnc-card" aria-label={'Numbers on the ' + listName}>
          <header className="dnc-head">
            <div><h2>{listName}</h2><small>{listId ? 'Blocks this campaign only' : 'Blocks every campaign'} · {plural(total, 'number')}</small></div>
            <div className="dnc-head-actions">
              <button type="button" className="dnc-icon-btn" title={'Download the ' + listName} aria-label="Download" disabled={download.isPending} onClick={() => download.mutate()}><Download aria-hidden="true" /></button>
              {canEdit && <Button onClick={() => setEditor('add')}><ListPlus size={14} aria-hidden="true" />Bulk add / remove</Button>}
            </div>
          </header>

          <div className="dnc-toolbar">
            {picked.length > 0 && canEdit
              ? <span className="dnc-bulk"><b>{plural(picked.length, 'number')} selected</b>
                  <button type="button" className="dnc-link" onClick={() => setPicked([])}>Clear</button>
                  <Button variant="danger" onClick={() => setConfirm(picked)}><Trash2 size={13} aria-hidden="true" />Remove selected</Button></span>
              : canEdit && <form className="dnc-quick" onSubmit={(e) => { e.preventDefault(); if (isPhone(quick)) addOne.mutate(quick.trim()) }}>
                  <Plus aria-hidden="true" />
                  <input value={quick} inputMode="tel" maxLength={25} placeholder="Add a number to this list" aria-label={'Add a number to the ' + listName}
                    onChange={(e) => { setQuick(e.target.value); addOne.reset() }} />
                  <Button type="submit" variant="primary" disabled={addOne.isPending || !isPhone(quick)}>{addOne.isPending ? 'Adding…' : 'Add'}</Button>
                </form>}
            <label className="search-input dnc-search"><Search aria-hidden="true" />
              <input value={search} inputMode="tel" maxLength={20} placeholder="Find number or last 4 digits" aria-label="Find a number"
                onChange={(e) => { setSearch(e.target.value); setPage(1); setPicked([]) }} /></label>
          </div>
          {addOne.isError && <p className="dnc-inline-error" role="alert">{errorText(addOne.error)}</p>}
        <table className="dnc-table">
          <thead><tr>
            {canEdit && <th className="dnc-check"><input type="checkbox" aria-label="Select every number on this page" checked={allPicked} disabled={rows.length === 0}
              onChange={() => setPicked(allPicked ? [] : rows.map((row) => row.phone))} /></th>}
            <th>Phone number</th><th>Added</th><th className="dnc-date">Date added</th>{canEdit && <th className="dnc-act"><span className="sr-only">Remove</span></th>}
          </tr></thead>
          <tbody>
            {numbers.isError ? <tr><td colSpan={5} className="dnc-empty"><span className="sc-error" role="alert">{errorText(numbers.error)}</span> <button type="button" className="dnc-link" onClick={() => void numbers.refetch()}>Try again</button></td></tr>
              : numbers.isPending ? <tr><td colSpan={5} className="dnc-empty">Loading numbers…</td></tr>
              : rows.length === 0 ? <tr><td colSpan={5} className="dnc-empty">{typed.length >= 3 ? 'No number on this list contains ' + typed + '.' : typed ? 'Type at least 3 digits to search.' : 'No numbers on this list.'}</td></tr>
              : rows.map((row) => {
                const isNew = fresh.includes(lastTen(row.phone))
                const on = picked.includes(row.phone)
                return (
                  <tr key={row.phone} className={(isNew ? 'is-new ' : '') + (on ? 'is-picked' : '')}>
                    {canEdit && <td className="dnc-check"><input type="checkbox" aria-label={'Select ' + showPhone(row.phone)} checked={on}
                      onChange={() => setPicked(on ? picked.filter((p) => p !== row.phone) : [...picked, row.phone])} /></td>}
                    <td><span className="dnc-phone">{showPhone(row.phone)}</span>{isNew && <span className="dnc-new">New</span>}</td>
                    <td className="dnc-muted">{ago(row.added_at)}</td>
                    <td className="dnc-muted dnc-date">{new Date(row.added_at).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })}</td>
                    {canEdit && <td className="dnc-act"><button type="button" className="dnc-remove" title="Remove from this list" aria-label={'Remove ' + showPhone(row.phone)} onClick={() => setConfirm([row.phone])}><Trash2 aria-hidden="true" /></button></td>}
                  </tr>
                )
              })}
          </tbody>
        </table>

        <div className="dnc-foot">
          <span>{total === 0 ? '' : typed.length >= 3 ? total.toLocaleString() + (total === 1 ? ' match' : ' matches') : from.toLocaleString() + '–' + Math.min(total, page * PAGE).toLocaleString() + ' of ' + total.toLocaleString()}</span>
          {total > PAGE && <span className="dnc-pager">
            <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => { setPage(page - 1); setPicked([]) }}><ChevronLeft aria-hidden="true" /></button>
            <span>{page} / {pages}</span>
            <button type="button" aria-label="Next page" disabled={page >= pages} onClick={() => { setPage(page + 1); setPicked([]) }}><ChevronRight aria-hidden="true" /></button>
          </span>}
        </div>
        </section>
      </div>

      {editor && <NumbersEditor base={base} listId={listId} listName={listName} initialMode={editor} onClose={() => setEditor(null)}
        onAdded={(phones, result) => {
          setFresh(phones.map(lastTen))
          if (phones.length === 1 && (result.added ?? 0) + (result.already_listed ?? 0) > 0) { setSearch(lastTen(phones[0]!)); setPage(1) }
        }} />}

      {confirm && (
        <Modal title={confirm.length === 1 ? 'Remove this number?' : 'Remove ' + confirm.length + ' numbers?'} onClose={() => { if (!remove.isPending) setConfirm(null) }}>
          <div className="ll-confirm">
            <p>Remove {confirm.length === 1 ? <b>{showPhone(confirm[0]!)}</b> : <b>{plural(confirm.length, 'number')}</b>} from the {listName}? {confirm.length === 1 ? 'It' : 'They'} can be dialed again.</p>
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

/** Add or remove several numbers at once: on the open list, or on several campaign lists. */
function NumbersEditor({ base, listId, listName, initialMode, onClose, onAdded }: {
  base: string; listId: string; listName: string; initialMode: 'add' | 'delete'; onClose: () => void; onAdded: (phones: string[], result: Result) => void
}) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const [mode, setMode] = useState(initialMode)
  const [target, setTarget] = useState('')
  const [text, setText] = useState('')
  const entered = text.split(/[\r\n,;]+/).map((n) => n.trim()).filter(Boolean)
  const valid = entered.filter(isPhone)
  const targetName = target ? SEVERAL.find(([key]) => key === target)?.[1] ?? '' : 'the ' + listName
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Result>(base, { method: 'POST', body: JSON.stringify({
      mode, ...(target ? { list: target } : listId ? { campaign_id: Number(listId) } : {}), numbers: entered }) })).data,
    onSuccess: async (result) => {
      await cache.invalidateQueries({ queryKey: ['dnc'] })
      const skipped = result.invalid > 0 ? ', ' + result.invalid + ' skipped' : ''
      notify(mode === 'add'
        ? plural(result.added ?? 0, 'number') + ' added to ' + targetName + (result.already_listed ? ', ' + result.already_listed + ' already there' : '') + skipped
        : plural(result.deleted ?? 0, 'number') + ' removed from ' + targetName + (result.not_listed ? ', ' + result.not_listed + ' were not on it' : '') + skipped)
      if (mode === 'add' && !target) onAdded(valid, result)
      onClose()
    },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); if (valid.length) save.mutate() }
  return (
    <Modal title={mode === 'add' ? 'Add numbers to DNC' : 'Remove numbers from DNC'} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="dnc-editor" onSubmit={submit}>
        <div className="seg" role="radiogroup" aria-label="Add or remove">
          <label><input type="radio" name="dnc-mode" checked={mode === 'add'} onChange={() => setMode('add')} /><span>Add</span></label>
          <label><input type="radio" name="dnc-mode" checked={mode === 'delete'} onChange={() => setMode('delete')} /><span>Remove</span></label>
        </div>
        <label className="dnc-field"><span>{mode === 'add' ? 'Add to' : 'Remove from'}</span>
          <select value={target} onChange={(e) => setTarget(e.target.value)}>
            <option value="">{listName}</option>
            <optgroup label="Several campaign lists at once">{SEVERAL.map(([key, label]) => <option key={key} value={key}>{label}</option>)}</optgroup>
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
