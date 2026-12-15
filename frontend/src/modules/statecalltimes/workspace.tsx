import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, Globe2, Trash2 } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'
import './state-call-times.css'
import { usePaging } from '../../usePaging'

interface Rule { id: number; state: string; name: string; zone: string; opens: string; closes: string; days: number[]; active: boolean }
const dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const presets: [string, string, string][] = [['8 AM – 9 PM', '08:00', '21:00'], ['9 AM – 5 PM', '09:00', '17:00'], ['9 AM – 8 PM', '09:00', '20:00'], ['10 AM – 6 PM', '10:00', '18:00']]
const zones = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'America/Anchorage', 'Pacific/Honolulu', 'America/Toronto', 'America/Vancouver', 'America/Mexico_City', 'Europe/London', 'Europe/Paris', 'Asia/Karachi', 'Asia/Dubai', 'Asia/Kolkata', 'Australia/Sydney', 'UTC']
const pct = (time: string) => { const [h = '0', m = '0'] = time.split(':'); return Math.min(100, ((Number(h) * 60 + Number(m)) / 1440) * 100) }
const blank = { state: '', name: '', zone: 'America/New_York', opens: '08:00', closes: '21:00', days: [1, 2, 3, 4, 5] as number[] }

function StateCallTimes() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [form, setForm] = useState(blank)
  const base = '/api/v1/organizations/' + orgId + '/state-call-times'
  const rules = useQuery({ queryKey: ['state-call-times', orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<Rule>(base, signal) })
  const manage = session?.permissions.includes('campaigns.manage') === true
  const refresh = () => cache.invalidateQueries({ queryKey: ['state-call-times'] })
  const create = useMutation({
    mutationFn: () => apiRequest(base, { method: 'POST', body: JSON.stringify(form) }),
    onSuccess: async () => { notify('State call time saved.'); setForm(blank); await refresh() },
  })
  const toggle = useMutation({
    mutationFn: (rule: Rule) => apiRequest(base + '/' + rule.id, { method: 'PATCH', body: JSON.stringify({ active: !rule.active }) }),
    onSuccess: refresh,
  })
  const remove = useMutation({
    mutationFn: (id: number) => apiRequest(base + '/' + id, { method: 'DELETE' }),
    onSuccess: async () => { notify('State call time removed.'); await refresh() },
  })
  const paged = usePaging(rules.data ?? [], 8, 'rules')
  if (!orgId) return <EmptyState title="Select an organization" />
  const activeCount = rules.data?.filter(rule => rule.active).length ?? 0
  return <div className="sct">
    <PageHeader title="State Call Times" description="Permitted calling hours for a lead's state, in that state's own time. Outbound calls outside them are refused." />
    <div className="sct-stats">
      <div><small>Rules</small><strong>{rules.data?.length ?? '–'}</strong></div>
      <div><small>Enforced now</small><strong>{rules.data ? activeCount : '–'}</strong></div>
      <div><small>Turned off</small><strong>{rules.data ? rules.data.length - activeCount : '–'}</strong></div>
    </div>
    <div className={'sct-layout' + (manage ? '' : ' single')}>
      <section className="sct-card" aria-labelledby="rules-title">
        <div className="sct-card-head"><h2 id="rules-title">Rules</h2></div>
        {rules.isError ? <ErrorState message={rules.error.message} retry={() => void rules.refetch()} /> : !rules.data ? <Skeleton /> : rules.data.length ? <ul className="sct-rules">
          {paged.rows.map(rule => <li key={rule.id} className={'sct-rule' + (rule.active ? '' : ' off')}>
            <div className="sct-badge" aria-hidden="true">{rule.state.slice(0, 3).toUpperCase()}</div>
            <div className="sct-main">
              <div className="sct-title"><b>{rule.name}</b><Status tone={rule.active ? 'good' : 'neutral'}>{rule.active ? 'Enforced' : 'Off'}</Status></div>
              <div className="sct-meta"><Globe2 size={13} aria-hidden="true" />{rule.zone}<Clock size={13} aria-hidden="true" />{rule.opens} to {rule.closes}</div>
              <div className="sct-bar" role="img" aria-label={'Open ' + rule.opens + ' to ' + rule.closes}><span style={{ left: pct(rule.opens) + '%', width: Math.max(2, pct(rule.closes) - pct(rule.opens)) + '%' }} /></div>
              <div className="sct-days">{dayNames.map((name, index) => <i key={name} className={rule.days.includes(index + 1) ? 'on' : ''}>{name}</i>)}</div>
            </div>
            {manage && <div className="sct-actions">
              <Button disabled={toggle.isPending} onClick={() => toggle.mutate(rule)}>{rule.active ? 'Turn off' : 'Turn on'}</Button>
              <button type="button" className="sct-remove" aria-label={'Remove ' + rule.name} title="Remove" disabled={remove.isPending} onClick={() => remove.mutate(rule.id)}><Trash2 size={15} /></button>
            </div>}
          </li>)}
        </ul> : <EmptyState title="No state call times yet">{manage ? 'Add the first rule on the right.' : 'An administrator can add rules.'}</EmptyState>}
        {paged.pager}
        {(toggle.isError || remove.isError) && <ErrorState message={(toggle.error ?? remove.error)!.message} />}
      </section>
      {manage && <section className="sct-card sct-new" aria-labelledby="new-title">
        <div className="sct-card-head"><h2 id="new-title">Add a state call time</h2></div>
        <form onSubmit={event => { event.preventDefault(); create.mutate() }}>
          <div className="sct-presets" aria-label="Quick hours">
            {presets.map(([label, opens, closes]) => <button key={label} type="button" className={form.opens === opens && form.closes === closes ? 'on' : ''} onClick={() => setForm({ ...form, opens, closes })}>{label}</button>)}
          </div>
          <div className="sct-grid">
            <Field label="State code"><input value={form.state} maxLength={8} required placeholder="e.g. NY" pattern="[A-Za-z0-9_-]+" onChange={event => setForm({ ...form, state: event.target.value.toUpperCase() })} /></Field>
            <Field label="Name"><input value={form.name} maxLength={100} required placeholder="e.g. New York" onChange={event => setForm({ ...form, name: event.target.value })} /></Field>
          </div>
          <Field label="Time zone">
            <input value={form.zone} required list="sct-zones" placeholder="America/New_York" onChange={event => setForm({ ...form, zone: event.target.value })} />
            <datalist id="sct-zones">{zones.map(zone => <option key={zone} value={zone} />)}</datalist>
          </Field>
          <div className="sct-grid">
            <Field label="Opens"><input type="time" value={form.opens} required onChange={event => setForm({ ...form, opens: event.target.value })} /></Field>
            <Field label="Closes"><input type="time" value={form.closes} required onChange={event => setForm({ ...form, closes: event.target.value })} /></Field>
          </div>
          <fieldset className="sct-daypick"><legend>Days</legend>
            {dayNames.map((name, index) => <label key={name} className={form.days.includes(index + 1) ? 'on' : ''}><input type="checkbox" checked={form.days.includes(index + 1)}
              onChange={event => setForm({ ...form, days: event.target.checked ? [...form.days, index + 1].sort() : form.days.filter(day => day !== index + 1) })} /><span>{name}</span></label>)}
          </fieldset>
          {create.isError && <ErrorState message={create.error.message} />}
          <Button type="submit" variant="primary" disabled={create.isPending || form.days.length === 0}>{create.isPending ? 'Saving…' : 'Add rule'}</Button>
        </form>
      </section>}
    </div>
  </div>
}

export default [
  { path: '/state-call-times', title: 'State Call Times', group: 'Operations', icon: Clock, authenticated: true, requiresOrg: true, permission: 'campaigns.read', Component: StateCallTimes },
] satisfies WorkspacePage[]
