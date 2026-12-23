import { DateFilter } from '../../DateFilter'
import { dayBounds, inBounds, todayChoice } from '../../date-range'
import { useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useLocation } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { downloadInventory } from '../inventory-csv'
import '../list-register.css'

interface Entry {
  id: number
  subject_ref: string
  reason: string | null
  source: string
  added_by: number | null
  recorded_at: string
}
interface BlacklistRow {
  id: number
  fields: Pick<Entry, 'subject_ref' | 'reason'>
  source?: string
  added_by?: number
  recorded_at: string
}
interface Removal {
  id: number
  actor_id: number
  removed: number
  reason: string
  recorded_at: string
}
type Operation = 'single' | 'add' | 'remove'
type ReviewedEntry = { id: number; subject: string; recorded_at: string }
const reference = /^sub_[a-z0-9][a-z0-9_-]{0,74}$/
const phoneNumber = (text: string) => /^\+?[\d\s().-]{7,20}$/.test(text) && text.replace(/\D/g, '').length >= 7
const sourceNames: Record<string, string> = { operator: 'Added by hand', import: 'File or paste', disposition: 'Call disposition' }
const formatTime = (date: string) => new Date(date).toLocaleString()

export function SuppressionRegister({ blacklist = false }: { blacklist?: boolean }) {
  const { orgId, session, organizations, notify } = useWorkspace()
  const access = organizations.find(org => org.id === orgId)
  const canManage = ['owner', 'manager'].includes(access?.role ?? '') && session?.permissions.includes('compliance.manage')
  const organization = '/api/v1/organizations/' + orgId
  const base = organization + '/compliance/' + (blacklist ? 'blacklist' : 'suppressions')
  const url = blacklist ? organization + '/configuration/blacklist' : base
  const title = blacklist ? 'Blacklist' : 'Do Not Call'
  const prefix = useLocation().pathname.startsWith('/tools/') ? '/tools' : '/admin'
  const cache = useQueryClient()
  const [tab, setTab] = useState('The list')
  const [operation, setOperation] = useState<Operation | null>(null)
  const [selected, setSelected] = useState('')
  const [days, setDays] = useState(todayChoice)
  const [source, setSource] = useState('')
  const [actor, setActor] = useState('')
  const [reason, setReason] = useState('')
  const items = useQuery({
    queryKey: ['register', url, 'all'],
    queryFn: async ({ signal }): Promise<Entry[]> => blacklist
      ? (await readDirectory<BlacklistRow>(url, signal)).map(row => ({
          id: row.id, ...row.fields, source: row.source ?? 'operator', added_by: row.added_by ?? null, recorded_at: row.recorded_at,
        }))
      : readDirectory<Entry>(url, signal),
  })
  const members = useQuery({
    queryKey: ['directory', organization, 'suppression-members'],
    enabled: !!session?.permissions.includes('organizations.read'),
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(organization + '/memberships', signal),
  })
  const log = useQuery({
    queryKey: ['register', base + '/removals', 'all'], enabled: tab === 'Removal log',
    queryFn: ({ signal }) => readDirectory<Removal>(base + '/removals', signal),
  })
  const rows = items.data ?? []
  const author = (id: number | null) => id ? members.data?.find(member => member.id === id)?.name ?? 'Member #' + id : '—'
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  const recent = new Date(today)
  recent.setDate(recent.getDate() - 6)
  const bounds = dayBounds(days)
  const visible = rows.filter(row => inBounds(row.recorded_at, bounds) && (!source || row.source === source) &&
    (!actor || String(row.added_by) === actor) && (!reason || row.reason?.toLowerCase().includes(reason.toLowerCase())))
  const sources = [...new Set(rows.map(row => row.source))]
  const actors = [...new Set(rows.flatMap(row => row.added_by ? [row.added_by] : []))]
  function open(next: Operation, batch: Entry[] = []) {
    setSelected(batch.map(row => row.subject_ref).join('\n'))
    setOperation(next)
  }
  async function changed(message: string) {
    await Promise.all([cache.invalidateQueries({ queryKey: ['register', url] }), cache.invalidateQueries({ queryKey: ['register', base + '/removals'] }),
      cache.invalidateQueries({ queryKey: ['overview'] })])
    setOperation(null)
    notify(message)
  }
  if (!blacklist && operation && operation !== 'remove') {
    return <SuppressionIntake fullPage mode={operation} title={title} sourceRows={rows} base={base} initial={selected}
      close={() => setOperation(null)} saved={changed}/>
  }
  return <section className="list-workspace">
    <PageHeader title={title} description={blacklist ? 'Organization-wide blocks. Local lead intake and eligibility check this register.' :
      rows.length + ' blocked subjects across all campaigns in this organization.'}>
      <Button disabled={items.isFetching} onClick={() => { void items.refetch(); if (tab === 'Removal log') void log.refetch() }}>Refresh</Button>
      {canManage && <Button disabled={!items.isSuccess} onClick={() => open('remove')}>Remove numbers</Button>}
      {canManage && <Button disabled={!items.isSuccess} onClick={() => open('add')}>{blacklist ? 'Add numbers' : 'Import numbers'}</Button>}
      {!blacklist && <Button disabled={!items.isSuccess} onClick={() => downloadInventory('do-not-call.csv',
        [['Subject reference', 'Applies to', 'Reason', 'Added by', 'When'], ...visible.map(row => [row.subject_ref, 'Every campaign', row.reason, author(row.added_by), row.recorded_at])])}>Export</Button>}
      {canManage && <Button variant="primary" disabled={!items.isSuccess} onClick={() => open('single')}>Add a number</Button>}
    </PageHeader>
    {!blacklist && items.isSuccess && <>
      <RegisterSummary metrics={[
        { label: 'Numbers blocked', value: rows.length }, { label: 'Every campaign', value: rows.length },
        { label: 'Added today', value: rows.filter(row => Date.parse(row.recorded_at) >= today.valueOf()).length },
        { label: 'Added this week', value: rows.filter(row => Date.parse(row.recorded_at) >= recent.valueOf()).length },
      ]}/>
      <Tabs label="View" value={tab} onChange={setTab} tabs={['The list', 'Where it came from', 'Removal log'].map(id => ({ id, label: id }))}/>
    </>}
    {items.isPending ? <Skeleton/> : items.isError ? <ErrorState message={items.error.message} retry={() => void items.refetch()}/> :
    tab === 'The list' ? <>
      <div className="list-filters">
        <div className="field"><span>Time range</span><DateFilter value={days} onChange={setDays}/></div>
        <Field label="Added from"><select aria-label="Added from" value={source} onChange={e => setSource(e.target.value)}>
          <option value="">Any source</option>{sources.map(value => <option key={value} value={value}>{sourceNames[value] ?? value}</option>)}
        </select></Field>
        <Field label="Added by"><select aria-label="Added by" value={actor} onChange={e => setActor(e.target.value)}>
          <option value="">Anyone</option>{actors.map(value => <option key={value} value={value}>{author(value)}</option>)}
        </select></Field>
        <Field label="Reason contains"><input type="search" value={reason} onChange={e => setReason(e.target.value)}/></Field>
      </div>
      <DataTable title={blacklist ? 'Blacklisted numbers' : 'DNC numbers'} rows={visible} rowId={row => row.id} pageSize={25}
        searchPlaceholder="Search subject reference" searchValue={row => row.subject_ref}
        empty={rows.length ? 'No entries match the date range and filters above' : blacklist ? 'No blacklisted numbers' : 'No DNC entries'} actionLabel={row => row.subject_ref}
        columns={[
          { id: 'subject', label: 'Subject reference', value: row => row.subject_ref },
          ...(!blacklist ? [{ id: 'scope', label: 'Applies to', value: () => 'Every campaign' }] : []),
          { id: 'reason', label: 'Reason', value: row => row.reason ?? '—' },
          { id: 'source', label: 'Added from', value: row => sourceNames[row.source] ?? row.source },
          { id: 'actor', label: 'Added by', value: row => author(row.added_by) },
          { id: 'time', label: 'When', value: row => Date.parse(row.recorded_at), render: row => formatTime(row.recorded_at) },
        ]} initialSort={{ id: 'time', direction: 'desc' }}
        actions={canManage ? row => <Button variant="danger" onClick={() => open('remove', [row])}>Remove</Button> : undefined}
        batchAction={canManage ? { label: 'Remove selected', run: batch => open('remove', batch) } : undefined}/>
    </> : tab === 'Where it came from' ? <div className="list-detail-panels">
      <section className="panel list-detail-panel"><h2>Where the entries came from</h2>
        {sources.length ? <dl>{sources.map(value => <div key={value}><dt>{sourceNames[value] ?? value}</dt><dd>{rows.filter(row => row.source === value).length}</dd></div>)}</dl> :
          <EmptyState title="No sources yet"/>}
      </section>
      <section className="panel list-detail-panel"><h2>Suppression scope</h2><p>Every campaign in this organization.</p>
        <Link className="text-link" to={prefix+'/compliance'}>Check eligibility</Link>
      </section>
    </div> : <>
      <p className="list-note">Each removal records who made the change, when and why.</p>
      {log.isPending ? <Skeleton/> : log.isError ? <ErrorState message={log.error.message} retry={() => void log.refetch()}/> :
        <DataTable title="Removal log" date={row=>row.recorded_at} rows={log.data} rowId={row => row.id} empty="No DNC removals" columns={[
          { id: 'who', label: 'Removed by', value: row => author(row.actor_id) }, { id: 'count', label: 'Entries removed', value: row => row.removed },
          { id: 'reason', label: 'Reason', value: row => row.reason }, { id: 'when', label: 'When', value: row => Date.parse(row.recorded_at), render: row => formatTime(row.recorded_at) },
        ]}/>}
    </>}
    {operation && <SuppressionIntake mode={operation} title={title} sourceRows={rows} base={base} initial={selected}
      close={() => setOperation(null)} saved={changed}/>}
  </section>
}

function SuppressionIntake({ mode, title, sourceRows, base, initial, close, saved, fullPage = false }: {
  mode: Operation; title: string; sourceRows: Entry[]; base: string; initial: string; close: () => void; saved: (message: string) => Promise<void>; fullPage?: boolean
}) {
  const [input, setInput] = useState(initial)
  const [reason, setReason] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [reviewed, setReviewed] = useState(false)
  const [reviewedEntries, setReviewedEntries] = useState<ReviewedEntry[]>([])
  const remove = mode === 'remove'
  const single = mode === 'single'
  // The blacklist keeps phone numbers as digits (a ten digit number with the leading 1), like the DNC list.
  const keep = (text: string) => { if (title !== 'Blacklist' || !phoneNumber(text)) return text; const d = text.replace(/\D/g, ''); return d.length === 10 ? '1' + d : d }
  const refs = [...new Set(input.replace(/^\uFEFF/, '').split(/[\n,]/).map(text => text.trim().replace(/^"|"$/g, '')).filter(Boolean).map(keep))]
  if (refs[0] === 'subject_ref' || refs[0] === 'Subject reference') refs.shift()
  const selected = refs.flatMap(ref => {
    const found = sourceRows.find(row => row.subject_ref === ref)
    return found ? [{ id: found.id, subject: found.subject_ref, recorded_at: found.recorded_at }] : []
  })
  async function submit(event: FormEvent) {
    event.preventDefault()
    if (busy) return
    if (!refs.length || refs.length > 250 || refs.some(ref => !(reference.test(ref) || (title === 'Blacklist' && phoneNumber(ref)))) || (single && refs.length !== 1)) {
      setError(title === 'Blacklist' ? 'Enter phone numbers (or sub_ references), one per line. The batch limit is 250.' : 'Enter valid synthetic references beginning with sub_. The batch limit is 250 unique references.')
      return
    }
    if ((!single || remove) && !reviewed) {
      if (remove && !selected.length) { setError('None of the references match an active entry.'); return }
      setError('')
      setReviewedEntries(selected)
      setReviewed(true)
      return
    }
    setBusy(true)
    setError('')
    try {
      if (remove) {
        const { data } = await apiRequest<{ removed: number }>(base + '/removals', {
          method: 'POST', body: JSON.stringify({ entries: reviewedEntries, reason: reason.trim() }),
        })
        await saved(data.removed + ' removed')
      } else {
        const { data } = await apiRequest<{ added: number; duplicates: number }>(base + '/import', {
          method: 'POST', body: JSON.stringify({ subjects: refs, source: single ? 'operator' : 'import',
            ...(reason.trim() || title === 'Blacklist' ? { reason: reason.trim() || 'Manual block' } : {}) }),
        })
        await saved(data.added + ' added · ' + data.duplicates + ' already listed')
      }
    } catch (cause) { setError(cause instanceof Error ? cause.message : 'Could not update the register.') }
    finally { setBusy(false) }
  }
  const heading = fullPage && !single ? 'Import DNC numbers' : (remove ? 'Remove numbers from ' : single ? 'Add a number to ' : 'Add numbers to ') + title
  const form = <form className={fullPage ? 'panel list-detail-panel grid gap-3' : 'grid gap-3'} onSubmit={submit}>
      <p className="list-note">{title === 'Blacklist' ? 'Type phone numbers, one per line. A blacklisted number is never dialed, in any campaign of this organization.' : 'Use synthetic subject references such as sub_demo. Scope is every campaign in this organization.'}</p>
      {!reviewed && <>
        <Field label={single ? 'Subject reference' : 'Subject references'}>{single ?
          <input value={input} onChange={e => setInput(e.target.value)} required maxLength={80} placeholder={title === 'Blacklist' ? '2092592594' : undefined}/> :
          <textarea rows={5} value={input} onChange={e => setInput(e.target.value)} required maxLength={65536} placeholder={title === 'Blacklist' ? '2092592594' : 'sub_demo'}/>}</Field>
        {!single && <Field label="CSV or text file"><input type="file" accept=".csv,.txt,text/plain,text/csv" onChange={async event => {
          const file = event.target.files?.[0]
          if (!file) return
          if (file.size > 65536) { setError('Choose a file under 64 KiB.'); return }
          try { setInput(await file.text()); setError('') } catch { setError('Could not read the file.') }
        }}/></Field>}
      </>}
      {reviewed && <p role="status">{remove ? reviewedEntries.length + ' matching entries · ' + (refs.length - reviewedEntries.length) + ' unmatched' :
        (refs.length - reviewedEntries.length) + ' new entries · ' + reviewedEntries.length + ' already listed'}</p>}
      {(single || reviewed || !remove) && <Field label="Reason"><input maxLength={160} value={reason} required={remove}
        disabled={busy} onChange={e => setReason(e.target.value)}/></Field>}
      {error && <ErrorState message={error}/>}
      <div className="actions">
        <Button disabled={busy} onClick={() => reviewed ? setReviewed(false) : close()}>{reviewed ? 'Back' : 'Cancel'}</Button>
        <Button type="submit" variant={remove && reviewed ? 'danger' : 'primary'} disabled={busy}>
          {busy ? 'Saving…' : single ? 'Save entry' : !reviewed ? 'Review' : remove ? 'Confirm removal' : 'Import'}
        </Button>
      </div>
    </form>
  if (fullPage) return <section className="list-workspace" role="region" aria-label="Record editor" onKeyDown={event=>{
    if (event.key === 'Escape' && !busy && !input.trim() && !reason.trim()) close()
  }}>
    <PageHeader title={heading} description={single ? 'Add one subject to the organization’s suppression register.' :
      (reviewed ? 'Review entries before importing.' : 'Choose a CSV file or paste the entries.')}/>
    {form}
  </section>
  return <Modal title={heading} onClose={() => { if (!busy) close() }}>{form}</Modal>
}
