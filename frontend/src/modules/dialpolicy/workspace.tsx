import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PhoneCall } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Item { id: number; active: boolean; areacode?: string; caller_id?: string; name?: string; number?: string; status?: string; delay_minutes?: number; max_attempts?: number }

function Section({ kind, title, intro, columns, fields }: {
  kind: 'areacode-caller-ids' | 'dial-presets' | 'lead-recycle-rules'; title: string; intro: string
  columns: { head: string; cell: (item: Item) => string }[]
  fields: { key: string; label: string; placeholder?: string; pattern?: string; options?: string[]; number?: boolean }[]
}) {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/' + kind
  const rows = useQuery({ queryKey: [kind, orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<Item>(base, signal) })
  const manage = session?.permissions.includes('campaigns.manage') === true
  const [form, setForm] = useState<Record<string, string>>({})
  const refresh = () => cache.invalidateQueries({ queryKey: [kind] })
  const create = useMutation({ mutationFn: () => apiRequest(base, { method: 'POST', body: JSON.stringify(Object.fromEntries(Object.entries(form).map(([key, value]) => [key, fields.find(field => field.key === key)?.number ? Number(value) : value]))) }), onSuccess: async () => { notify('Saved.'); setForm({}); await refresh() } })
  const toggle = useMutation({ mutationFn: (item: Item) => apiRequest(base + '/' + item.id, { method: 'PATCH', body: JSON.stringify({ active: !item.active }) }), onSuccess: refresh })
  const remove = useMutation({ mutationFn: (id: number) => apiRequest(base + '/' + id, { method: 'DELETE' }), onSuccess: async () => { notify('Removed.'); await refresh() } })
  return <section className="panel p-6" aria-labelledby={kind + '-title'}>
    <h2 id={kind + '-title'}>{title}</h2><p>{intro}</p>
    {rows.isError ? <ErrorState message={rows.error.message} retry={() => void rows.refetch()} /> : !rows.data ? <Skeleton /> : rows.data.length ? <table>
      <thead><tr>{columns.map(column => <th key={column.head}>{column.head}</th>)}<th>Status</th>{manage && <th />}</tr></thead>
      <tbody>{rows.data.map(item => <tr key={item.id}>{columns.map(column => <td key={column.head}>{column.cell(item)}</td>)}
        <td><Status tone={item.active ? 'good' : 'neutral'}>{item.active ? 'On' : 'Off'}</Status></td>
        {manage && <td><Button disabled={toggle.isPending} onClick={() => toggle.mutate(item)}>{item.active ? 'Turn off' : 'Turn on'}</Button>
          <Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(item.id)}>Remove</Button></td>}</tr>)}</tbody>
    </table> : <EmptyState title="Nothing here yet" />}
    {(toggle.isError || remove.isError) && <ErrorState message={(toggle.error ?? remove.error)!.message} />}
    {manage && <form onSubmit={event => { event.preventDefault(); create.mutate() }}>
      {fields.map(field => <Field key={field.key} label={field.label}>{field.options
        ? <select value={form[field.key] ?? ''} required onChange={event => setForm({ ...form, [field.key]: event.target.value })}><option value="">Choose</option>{field.options.map(option => <option key={option}>{option}</option>)}</select>
        : <input value={form[field.key] ?? ''} required placeholder={field.placeholder} pattern={field.pattern} inputMode={field.number ? 'numeric' : undefined}
          onChange={event => setForm({ ...form, [field.key]: event.target.value })} />}</Field>)}
      {create.isError && <ErrorState message={create.error.message} />}
      <Button type="submit" variant="primary" disabled={create.isPending}>Add</Button>
    </form>}
  </section>
}

interface HopperState { enabled: boolean; size: number; filled_at: string | null; queued: number; per_list: { list_id: number; list_name: string; leads: number }[] }
interface MixItem { list_id: number; list_name: string; weight: number }

function HopperPanel() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId
  const manage = session?.permissions.includes('campaigns.manage') === true
  const hopper = useQuery({ queryKey: ['hopper', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<HopperState>(base + '/hopper', { signal })).data })
  const mix = useQuery({ queryKey: ['list-mix', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<MixItem[]>(base + '/list-mix', { signal })).data })
  const lists = useQuery({ queryKey: ['hopper-lists', orgId], enabled: !!orgId && manage, queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/lead-lists', signal) })
  const [size, setSize] = useState('')
  const [weights, setWeights] = useState<Record<number, string>>({})
  const refresh = async () => { await cache.invalidateQueries({ queryKey: ['hopper'] }); await cache.invalidateQueries({ queryKey: ['list-mix'] }) }
  const settings = useMutation({ mutationFn: (body: object) => apiRequest(base + '/hopper/settings', { method: 'PUT', body: JSON.stringify(body) }), onSuccess: async () => { notify('Hopper settings saved.'); await refresh() } })
  const refill = useMutation({ mutationFn: () => apiRequest(base + '/hopper/refill', { method: 'POST', body: '{}' }), onSuccess: async () => { notify('Hopper refilled.'); await refresh() } })
  const saveMix = useMutation({
    mutationFn: () => apiRequest(base + '/list-mix', { method: 'PUT', body: JSON.stringify({ items: Object.entries(weights).filter(([, weight]) => Number(weight) > 0).map(([list, weight]) => ({ list_id: Number(list), weight: Number(weight) })) }) }),
    onSuccess: async () => { notify('List mix saved. Refill the hopper to apply it.'); await refresh() },
  })
  const current = Object.fromEntries((mix.data ?? []).map(item => [item.list_id, String(item.weight)]))
  const shown = (id: number) => weights[id] ?? current[id] ?? ''
  const error = settings.error ?? refill.error ?? saveMix.error
  return <section className="panel p-6" aria-labelledby="hopper-title">
    <h2 id="hopper-title">Hopper and list mix</h2>
    <p>With the hopper on, Active mode offers leads from a prepared queue in list-mix order. Every offer is checked again for consent, suppression and recycle rules, so the queue never makes a lead dialable.</p>
    {hopper.isError ? <ErrorState message={hopper.error.message} retry={() => void hopper.refetch()} /> : !hopper.data ? <Skeleton /> : <>
      <p><Status tone={hopper.data.enabled ? 'good' : 'neutral'}>{hopper.data.enabled ? 'On' : 'Off'}</Status> {hopper.data.queued} leads queued of {hopper.data.size}
        {hopper.data.filled_at ? ' · filled ' + new Date(hopper.data.filled_at).toLocaleString() : ''}</p>
      <ul>{hopper.data.per_list.map(item => <li key={item.list_id}>{item.list_name}: {item.leads}</li>)}</ul>
      {manage && <div className="flex flex-wrap items-end gap-2">
        <Button disabled={settings.isPending} onClick={() => settings.mutate({ enabled: !hopper.data.enabled })}>{hopper.data.enabled ? 'Turn off' : 'Turn on'}</Button>
        <Field label="Hopper size (10 to 1000)"><input inputMode="numeric" value={size} placeholder={String(hopper.data.size)} onChange={event => setSize(event.target.value)} /></Field>
        <Button disabled={settings.isPending || !/^\d+$/.test(size)} onClick={() => settings.mutate({ size: Number(size) })}>Save size</Button>
        <Button variant="primary" disabled={refill.isPending} onClick={() => refill.mutate()}>Refill now</Button>
      </div>}
    </>}
    <h3>List mix</h3>
    <p>Leave a weight empty to leave the list out of the mix once any weights are set. A weight of 2 means two leads from that list for each lead from a list with weight 1.</p>
    {mix.isError || lists.isError ? <ErrorState message="The lists could not be loaded. Changing the list mix needs access to lead lists." /> : !mix.data || (manage && !lists.data) ? <Skeleton /> : manage ? <form onSubmit={event => { event.preventDefault(); saveMix.mutate() }}>
      {lists.data!.map(list => <Field key={list.id} label={list.name + ' weight (1 to 20)'}><input inputMode="numeric" pattern="[0-9]*" value={shown(list.id)} onChange={event => setWeights({ ...current, ...weights, [list.id]: event.target.value })} /></Field>)}
      <Button type="submit" variant="primary" disabled={saveMix.isPending}>Save list mix</Button>
    </form> : mix.data.length ? <ul>{mix.data.map(item => <li key={item.list_id}>{item.list_name}: {item.weight}</li>)}</ul> : <p>No list mix set.</p>}
    {error && <ErrorState message={error.message} />}
  </section>
}

function DialPolicy() {
  const { orgId } = useWorkspace()
  if (!orgId) return <EmptyState title="Select an organization" />
  return <>
    <PageHeader title="Dialing aids" description="Local caller ID by area code, quick-dial presets and lead recycle. None of them skips consent, suppression or calling-hours checks." />
    <div className="space-y-4">
      <HopperPanel key={'hopper-' + orgId} />
      <Section key={'ac-' + orgId} kind="areacode-caller-ids" title="Area code caller ID"
        intro="When an agent calls a number in an area code listed here, customers see this number. It must be an approved inbound number of the workspace. An agent's own pick still wins."
        columns={[{ head: 'Area code', cell: item => item.areacode ?? '' }, { head: 'Caller ID', cell: item => item.caller_id ?? '' }]}
        fields={[{ key: 'areacode', label: 'Area code', placeholder: '212', pattern: '[2-9][0-9]{2}' }, { key: 'caller_id', label: 'Caller ID (approved inbound number)', placeholder: '2125550100' }]} />
      <Section key={'pr-' + orgId} kind="dial-presets" title="Quick-dial presets" intro="Named numbers shown on the softphone. Choosing one only fills the number."
        columns={[{ head: 'Name', cell: item => item.name ?? '' }, { head: 'Number', cell: item => item.number ?? '' }]}
        fields={[{ key: 'name', label: 'Name' }, { key: 'number', label: 'Number', placeholder: '+15550100000' }]} />
      <Section key={'lr-' + orgId} kind="lead-recycle-rules" title="Lead recycle"
        intro="Active mode waits before calling a lead again and stops after the maximum attempts. The rule applies to the result of the lead's last call. Results with no rule are not restricted."
        columns={[{ head: 'Last result', cell: item => item.status ?? '' }, { head: 'Wait (minutes)', cell: item => String(item.delay_minutes ?? '') }, { head: 'Max attempts', cell: item => String(item.max_attempts ?? '') }]}
        fields={[{ key: 'status', label: 'Last result', options: ['no_answer', 'busy', 'missed', 'declined', 'cancelled', 'completed', 'information_provided', 'callback_requested', 'not_interested', 'wrong_number', 'voicemail_left'] },
          { key: 'delay_minutes', label: 'Wait before calling again (minutes)', number: true, pattern: '[0-9]+' }, { key: 'max_attempts', label: 'Maximum attempts', number: true, pattern: '[0-9]+' }]} />
    </div>
  </>
}

export default [
  { path: '/dialing-aids', title: 'Dialing aids', group: 'Operations', icon: PhoneCall, authenticated: true, requiresOrg: true, permission: 'campaigns.read', Component: DialPolicy },
] satisfies WorkspacePage[]
