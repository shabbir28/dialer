import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Entry { id: number; clocked_in_at: string; clocked_out_at: string | null }
interface ClockState { open: Entry | null; today_seconds: number }
interface Shift { id: number; name: string; days: number[]; starts: string; ends: string; zone: string; team_ids: number[]; teams: string[] }

const dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const hms = (seconds: number) => [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].map(n => String(n).padStart(2, '0')).join(':')
const when = (value: string | null) => value ? new Date(value).toLocaleString() : 'still in'
const seconds = (entry: Entry) => Math.max(0, Math.round(((entry.clocked_out_at ? Date.parse(entry.clocked_out_at) : Date.now()) - Date.parse(entry.clocked_in_at)) / 1000))

export function MyClock({ base }: { base: string }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const state = useQuery({ queryKey: ['time-clock', base], queryFn: ({ signal }) => apiRequest<ClockState>(base + '/time-clock', { signal }) })
  const entries = useQuery({ queryKey: ['time-clock-entries', base], queryFn: ({ signal }) => readDirectory<Entry>(base + '/time-clock/entries', signal) })
  const change = useMutation({
    mutationFn: (action: 'clock-in' | 'clock-out') => apiRequest(base + '/time-clock/' + action, { method: 'POST' }),
    onSuccess: async (_data, action) => {
      notify(action === 'clock-in' ? 'You are clocked in.' : 'You are clocked out.')
      await cache.invalidateQueries({ queryKey: ['time-clock'] })
      await cache.invalidateQueries({ queryKey: ['time-clock-entries'] })
    },
  })
  const current = state.data?.data
  return <section className="panel p-6" aria-labelledby="clock-title">
    <h2 id="clock-title" className="mb-3 text-lg font-bold">My time clock</h2>
    {state.isError ? <ErrorState message={state.error.message} retry={() => void state.refetch()} /> : !current ? <Skeleton /> : <>
      <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-[var(--line)] px-4 py-3">
        <div className="grid gap-1.5">
          <p><Status tone={current.open ? 'good' : 'neutral'}>{current.open ? 'Clocked in since ' + when(current.open.clocked_in_at) : 'Clocked out'}</Status></p>
          <p className="text-sm text-[var(--quiet)]">Today <strong className="ml-1 text-xl font-bold tabular-nums text-[var(--ink)]">{hms(current.today_seconds)}</strong></p>
        </div>
        <Button variant="primary" className="min-w-28" disabled={change.isPending} onClick={() => change.mutate(current.open ? 'clock-out' : 'clock-in')}>{current.open ? 'Clock out' : 'Clock in'}</Button>
      </div>
      {change.isError && <ErrorState message={change.error.message} />}
    </>}
    <h3 className="mb-2 mt-6 text-base font-bold">Recent entries</h3>
    {entries.data?.length ? <table><thead><tr><th>Clock in</th><th>Clock out</th><th>Time</th></tr></thead><tbody>
      {entries.data.map(entry => <tr key={entry.id}><td>{when(entry.clocked_in_at)}</td><td>{when(entry.clocked_out_at)}</td><td>{hms(seconds(entry))}</td></tr>)}
    </tbody></table> : <EmptyState title="No entries yet" />}
  </section>
}

function Shifts({ base, manage }: { base: string; manage: boolean }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const shifts = useQuery({ queryKey: ['shifts', base], queryFn: ({ signal }) => readDirectory<Shift>(base + '/shifts', signal) })
  const teams = useQuery({ queryKey: ['shift-teams', base], enabled: manage, queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/teams', signal) })
  const [form, setForm] = useState({ name: '', starts: '09:00', ends: '17:00', zone: Intl.DateTimeFormat().resolvedOptions().timeZone, days: [1, 2, 3, 4, 5], team: '' })
  const refresh = () => cache.invalidateQueries({ queryKey: ['shifts'] })
  const create = useMutation({
    mutationFn: () => apiRequest(base + '/shifts', { method: 'POST', body: JSON.stringify({ name: form.name.trim(), days: form.days, starts: form.starts, ends: form.ends, zone: form.zone, team_ids: form.team ? [Number(form.team)] : [] }) }),
    onSuccess: async () => { notify('Shift saved.'); setForm(current => ({ ...current, name: '' })); await refresh() },
  })
  const archive = useMutation({
    mutationFn: (id: number) => apiRequest(base + '/shifts/' + id, { method: 'DELETE' }),
    onSuccess: async () => { notify('Shift archived.'); await refresh() },
  })
  return <section className="panel p-6" aria-labelledby="shifts-title">
    <h2 id="shifts-title">Shifts</h2>
    <p className="muted">Shifts describe expected working hours for a user group. They do not stop anyone from signing in.</p>
    {shifts.isError ? <ErrorState message={shifts.error.message} retry={() => void shifts.refetch()} /> : !shifts.data ? <Skeleton /> : shifts.data.length ? <table>
      <thead><tr><th>Name</th><th>Days</th><th>Hours</th><th>Zone</th><th>Groups</th>{manage && <th />}</tr></thead>
      <tbody>{shifts.data.map(shift => <tr key={shift.id}><td>{shift.name}</td><td>{shift.days.map(day => dayNames[day - 1]).join(', ')}</td>
        <td>{shift.starts} to {shift.ends}</td><td>{shift.zone}</td><td>{shift.teams.join(', ') || 'None'}</td>
        {manage && <td><Button variant="danger" disabled={archive.isPending} onClick={() => archive.mutate(shift.id)}>Archive</Button></td>}</tr>)}</tbody>
    </table> : <EmptyState title="No shifts yet" />}
    {manage && <form onSubmit={event => { event.preventDefault(); create.mutate() }}>
      <h3>Add a shift</h3>
      <Field label="Name"><input value={form.name} maxLength={100} required onChange={event => setForm({ ...form, name: event.target.value })} /></Field>
      <Field label="Starts"><input type="time" value={form.starts} required onChange={event => setForm({ ...form, starts: event.target.value })} /></Field>
      <Field label="Ends"><input type="time" value={form.ends} required onChange={event => setForm({ ...form, ends: event.target.value })} /></Field>
      <Field label="Time zone"><input value={form.zone} required onChange={event => setForm({ ...form, zone: event.target.value })} /></Field>
      <fieldset><legend>Days</legend>{dayNames.map((name, index) => <label key={name}><input type="checkbox" checked={form.days.includes(index + 1)}
        onChange={event => setForm({ ...form, days: event.target.checked ? [...form.days, index + 1].sort() : form.days.filter(day => day !== index + 1) })} /> {name}</label>)}</fieldset>
      <Field label="User group"><select value={form.team} onChange={event => setForm({ ...form, team: event.target.value })}>
        <option value="">None</option>{(teams.data ?? []).map(team => <option key={team.id} value={team.id}>{team.name}</option>)}</select></Field>
      {create.isError && <ErrorState message={create.error.message} />}
      <Button type="submit" variant="primary" disabled={create.isPending || form.days.length === 0}>Save shift</Button>
    </form>}
  </section>
}

function TimeClock() {
  const { orgId, session } = useWorkspace()
  if (!orgId) return <EmptyState title="Select an organization" />
  const base = '/api/v1/organizations/' + orgId
  return <>
    <PageHeader title="Time Clock" description="Clock in and out, and see the shifts for your user groups" />
    <div className="space-y-4">
      <MyClock key={'clock-' + orgId} base={base} />
      {session?.permissions.includes('agents.read') && <Shifts key={'shifts-' + orgId} base={base} manage={session.permissions.includes('agents.manage')} />}
    </div>
  </>
}

export default [
  { path: '/time-clock', title: 'Time Clock', group: 'Operations', icon: Clock, authenticated: true, requiresOrg: true, Component: TimeClock },
] satisfies WorkspacePage[]
