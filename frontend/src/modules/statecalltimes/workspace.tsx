import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Rule { id: number; state: string; name: string; zone: string; opens: string; closes: string; days: number[]; active: boolean }
const dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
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
  if (!orgId) return <EmptyState title="Select an organization" />
  return <>
    <PageHeader title="State Call Times" description="Permitted calling hours for a lead's state, in that state's own time. Outbound calls outside them are refused." />
    <section className="panel p-6" aria-labelledby="rules-title">
      <h2 id="rules-title">Rules</h2>
      {rules.isError ? <ErrorState message={rules.error.message} retry={() => void rules.refetch()} /> : !rules.data ? <Skeleton /> : rules.data.length ? <table>
        <thead><tr><th>State</th><th>Name</th><th>Time zone</th><th>Hours</th><th>Days</th><th>Status</th>{manage && <th />}</tr></thead>
        <tbody>{rules.data.map(rule => <tr key={rule.id}><td>{rule.state}</td><td>{rule.name}</td><td>{rule.zone}</td><td>{rule.opens} to {rule.closes}</td>
          <td>{rule.days.map(day => dayNames[day - 1]).join(', ')}</td><td><Status tone={rule.active ? 'good' : 'neutral'}>{rule.active ? 'Enforced' : 'Off'}</Status></td>
          {manage && <td><Button disabled={toggle.isPending} onClick={() => toggle.mutate(rule)}>{rule.active ? 'Turn off' : 'Turn on'}</Button>
            <Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(rule.id)}>Remove</Button></td>}</tr>)}</tbody>
      </table> : <EmptyState title="No state call times yet" />}
      {(toggle.isError || remove.isError) && <ErrorState message={(toggle.error ?? remove.error)!.message} />}
    </section>
    {manage && <section className="panel p-6" aria-labelledby="new-title"><h2 id="new-title">Add a state call time</h2>
      <form onSubmit={event => { event.preventDefault(); create.mutate() }}>
        <Field label="State or region code"><input value={form.state} maxLength={8} required pattern="[A-Za-z0-9_-]+" onChange={event => setForm({ ...form, state: event.target.value })} /></Field>
        <Field label="Name"><input value={form.name} maxLength={100} required onChange={event => setForm({ ...form, name: event.target.value })} /></Field>
        <Field label="Time zone (IANA)"><input value={form.zone} required onChange={event => setForm({ ...form, zone: event.target.value })} /></Field>
        <Field label="Opens"><input type="time" value={form.opens} required onChange={event => setForm({ ...form, opens: event.target.value })} /></Field>
        <Field label="Closes"><input type="time" value={form.closes} required onChange={event => setForm({ ...form, closes: event.target.value })} /></Field>
        <fieldset><legend>Days</legend>{dayNames.map((name, index) => <label key={name}><input type="checkbox" checked={form.days.includes(index + 1)}
          onChange={event => setForm({ ...form, days: event.target.checked ? [...form.days, index + 1].sort() : form.days.filter(day => day !== index + 1) })} />{name}</label>)}</fieldset>
        {create.isError && <ErrorState message={create.error.message} />}
        <Button type="submit" variant="primary" disabled={create.isPending || form.days.length === 0}>Add rule</Button>
      </form></section>}
  </>
}

export default [
  { path: '/state-call-times', title: 'State Call Times', group: 'Operations', icon: Clock, authenticated: true, requiresOrg: true, permission: 'campaigns.read', Component: StateCallTimes },
] satisfies WorkspacePage[]
