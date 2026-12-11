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

function DialPolicy() {
  const { orgId } = useWorkspace()
  if (!orgId) return <EmptyState title="Select an organization" />
  return <>
    <PageHeader title="Dialing aids" description="Local caller ID by area code, quick-dial presets and lead recycle. None of them skips consent, suppression or calling-hours checks." />
    <div className="space-y-4">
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
