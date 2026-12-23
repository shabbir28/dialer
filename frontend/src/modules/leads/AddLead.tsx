import { useEffect, useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, UserPlus } from 'lucide-react'
import { Button, EmptyState } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import './add-lead.css'

interface ListRow { id: number; name: string; summary?: { leads: number; archived: boolean; campaign: string | null } }
interface Report { accepted: number; duplicates: number; quarantined: { row: number; reason: string }[] }
type Values = Record<'phone_number' | 'first_name' | 'last_name' | 'email' | 'alt_phone' | 'address' | 'city' | 'state' | 'zip' | 'vendor_lead_code' | 'comments', string>
const EMPTY: Values = { phone_number: '', first_name: '', last_name: '', email: '', alt_phone: '', address: '', city: '', state: '', zip: '', vendor_lead_code: '', comments: '' }
const digits = (value: string) => value.replace(/\D/g, '')
const isPhone = (value: string) => /^[0-9]{7,15}$/.test(digits(value))
const showPhone = (value: string) => {
  const d = digits(value); const ten = d.length === 11 && d.startsWith('1') ? d.slice(1) : d
  return ten.length === 10 ? '(' + ten.slice(0, 3) + ') ' + ten.slice(3, 6) + '-' + ten.slice(6) : value
}
const REASONS: Record<string, string> = {
  invalid_phone: 'That is not a valid phone number.',
  invalid_area_code: 'That area code is not a North American one.',
  suppressed: 'This person is on the suppression list, so they cannot be added.',
}

/**
 * One lead, typed by hand: pick the list, type the number and whatever else is known. The lead goes in through the same
 * loader as pasted numbers, so its reference, duplicate check, suppression check and the list's fields are handled there.
 */
export function AddLead({ initialList, onDone, onOpenList, bare = false }: { initialList?: number; onDone?: () => void; onOpenList?: (id: number) => void; bare?: boolean }) {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const canAdd = !!session?.permissions.includes('leads.manage') && ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const lists = useQuery({ queryKey: ['register', base, 'directory'], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<ListRow>(base + '?include_archived=1', signal) })
  const open = (lists.data ?? []).filter((l) => !l.summary?.archived)
  const [listId, setListId] = useState(initialList ? String(initialList) : '')
  useEffect(() => { if (!listId && open.length === 1) setListId(String(open[0]!.id)) }, [open.length]) // eslint-disable-line react-hooks/exhaustive-deps
  const [values, setValues] = useState<Values>(EMPTY)
  const set = (key: keyof Values) => (event: { target: { value: string } }) => { setValues((v) => ({ ...v, [key]: event.target.value })); setProblem(''); setDone(null) }
  const [touched, setTouched] = useState(false)
  const [saving, setSaving] = useState(false)
  const [problem, setProblem] = useState('')
  const [done, setDone] = useState<{ phone: string; list: ListRow } | null>(null)
  const phoneOk = isPhone(values.phone_number)
  const emailOk = !values.email.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.email.trim())
  // A number on a DNC list can still be stored, but it is never dialed: say so before saving.
  const dnc = useQuery({ queryKey: ['dnc', orgId, 'check', digits(values.phone_number)], enabled: !!orgId && phoneOk, staleTime: 30_000,
    queryFn: async ({ signal }) => Number((await apiRequest<unknown[]>('/api/v1/organizations/' + orgId + '/dnc-numbers?all=1&per_page=1&search=' + digits(values.phone_number), { signal })).meta?.total ?? 0) })
  if (!orgId) return <EmptyState title="Select an organization" />
  const list = open.find((l) => String(l.id) === listId)

  async function submit(event: FormEvent) {
    event.preventDefault()
    setTouched(true)
    if (!list || !phoneOk || !emailOk || saving) return
    setSaving(true); setProblem('')
    const row = Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v.trim()]).filter(([, v]) => v !== ''))
    try {
      const { data } = await apiRequest<Report>(base + '/' + list.id + '/bulk-imports', { method: 'POST',
        body: JSON.stringify({ mode: 'apply', provenance: 'authorized-import', dupcheck: 'list', rows: [row] }) })
      if (data.accepted === 1) {
        setDone({ phone: values.phone_number, list })
        setValues(EMPTY); setTouched(false)
        await cache.invalidateQueries({ queryKey: ['register'] })
        onDone?.()
      } else if (data.duplicates > 0) {
        setProblem(showPhone(values.phone_number) + ' is already a lead on ' + list.name + '.')
      } else {
        setProblem(REASONS[data.quarantined[0]?.reason ?? ''] ?? 'The lead could not be added.')
      }
    } catch (cause) {
      setProblem(cause instanceof ApiError ? (Object.values(cause.fields)[0] ?? cause.message) : 'The lead could not be added.')
    } finally { setSaving(false) }
  }

  const field = (key: keyof Values, label: string, props: Record<string, unknown> = {}) => (
    <label className="al-field"><span>{label}</span><input value={values[key]} onChange={set(key)} disabled={!canAdd} {...props} /></label>
  )

  return (
    <form className={'al' + (bare ? ' al-bare' : '')} onSubmit={submit} noValidate>
      {!bare && <header className="al-head">
        <span className="al-head-icon" aria-hidden="true"><UserPlus /></span>
        <div><h1>Add a new lead</h1><p>One person at a time. To add many, use Paste numbers or Import file on Lead Lists.</p></div>
      </header>}

      {!canAdd && <p className="al-note">You can look at leads but not add them. Ask a manager.</p>}
      {done && <div className="al-ok" role="status"><CheckCircle2 aria-hidden="true" />
        <span><b>{showPhone(done.phone)}</b> was added to <b>{done.list.name}</b>. The form is ready for the next lead.</span>
        {onOpenList && <button type="button" className="al-link" onClick={() => onOpenList(done.list.id)}>Open list</button>}</div>}
      {problem && <div className="al-bad" role="alert"><AlertTriangle aria-hidden="true" /><span>{problem}</span></div>}

      <section className="al-card">
        <h2>Where it goes</h2>
        <div className="al-grid">
          <label className={'al-field' + (touched && !list ? ' is-bad' : '')}><span>List <i>required</i></span>
            <select value={listId} onChange={(e) => { setListId(e.target.value); setProblem(''); setDone(null) }} disabled={!canAdd || lists.isPending} required>
              <option value="">{lists.isPending ? 'Loading lists…' : open.length ? 'Choose a list' : 'No lists yet'}</option>
              {open.map((l) => <option key={l.id} value={l.id}>{l.name} · {(l.summary?.leads ?? 0).toLocaleString()} {l.summary?.leads === 1 ? 'lead' : 'leads'}{l.summary?.campaign ? ' · ' + l.summary.campaign : ''}</option>)}
            </select>
            {touched && !list && <small className="al-err">Choose the list for this lead.</small>}
          </label>
          <label className={'al-field' + (touched && !phoneOk ? ' is-bad' : '')}><span>Phone number <i>required</i></span>
            <input value={values.phone_number} onChange={set('phone_number')} inputMode="tel" autoComplete="off" placeholder="(209) 259-2594" disabled={!canAdd} required maxLength={25} />
            {touched && !phoneOk ? <small className="al-err">Type a phone number of 7 to 15 digits.</small>
              : phoneOk && (dnc.data ?? 0) > 0 ? <small className="al-warn">On a DNC list: the lead is saved but never dialed.</small>
              : <small>Digits only or with ( ) - spaces; the country code 1 is optional.</small>}
          </label>
        </div>
      </section>

      <section className="al-card">
        <h2>Person</h2>
        <div className="al-grid">
          {field('first_name', 'First name', { autoComplete: 'off', maxLength: 120 })}
          {field('last_name', 'Last name', { autoComplete: 'off', maxLength: 120 })}
          <label className={'al-field' + (!emailOk ? ' is-bad' : '')}><span>Email</span>
            <input value={values.email} onChange={set('email')} type="email" inputMode="email" autoComplete="off" disabled={!canAdd} maxLength={120} />
            {!emailOk && <small className="al-err">That is not an email address.</small>}</label>
          {field('alt_phone', 'Other phone', { inputMode: 'tel', autoComplete: 'off', maxLength: 25 })}
        </div>
      </section>

      <section className="al-card">
        <h2>Address</h2>
        <div className="al-grid al-grid-address">
          {field('address', 'Street address', { autoComplete: 'off', maxLength: 120 })}
          {field('city', 'City', { autoComplete: 'off', maxLength: 120 })}
          {field('state', 'State', { autoComplete: 'off', maxLength: 40, placeholder: 'TX' })}
          {field('zip', 'ZIP code', { autoComplete: 'off', inputMode: 'numeric', maxLength: 10 })}
        </div>
        <small className="al-hint">No state? It is taken from the phone number's area code, because the state decides the calling hours.</small>
      </section>

      <section className="al-card">
        <h2>Other</h2>
        <div className="al-grid">
          {field('vendor_lead_code', 'Vendor lead code', { autoComplete: 'off', maxLength: 120 })}
          <label className="al-field al-wide"><span>Notes</span>
            <textarea value={values.comments} onChange={set('comments')} rows={2} maxLength={120} disabled={!canAdd} /></label>
        </div>
      </section>

      {canAdd && <footer className="al-foot">
        <Button type="button" disabled={saving} onClick={() => { setValues(EMPTY); setTouched(false); setProblem(''); setDone(null) }}>Clear</Button>
        <Button type="submit" variant="primary" disabled={saving}>{saving ? 'Adding…' : 'Add lead'}</Button>
      </footer>}
    </form>
  )
}
