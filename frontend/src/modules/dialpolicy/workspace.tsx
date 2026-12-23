import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PhoneCall } from 'lucide-react'
import type { ReactNode } from 'react'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'
import './dialing-aids.css'

/** A labelled input with a short line saying what to type. */
function Field({ label, hint, children }: { label: string; hint?: string; children: ReactNode }) {
  return <label className="field da-field"><span>{label}</span>{children}{hint && <small className="da-hint">{hint}</small>}</label>
}

const RESULT_LABELS: Record<string, string> = { no_answer: 'No answer', busy: 'Busy', missed: 'Missed', declined: 'Declined', cancelled: 'Cancelled', completed: 'Completed', information_provided: 'Information provided', callback_requested: 'Callback requested', not_interested: 'Not interested', wrong_number: 'Wrong number', voicemail_left: 'Voicemail left' }

interface Item { id: number; active: boolean; areacode?: string; caller_id?: string; name?: string; number?: string; status?: string; delay_minutes?: number; max_attempts?: number }

function Section({ kind, title, intro, example, columns, fields }: {
  kind: 'areacode-caller-ids' | 'dial-presets' | 'lead-recycle-rules'; title: string; intro: string; example: string
  columns: { head: string; cell: (item: Item) => string }[]
  fields: { key: string; label: string; hint?: string; placeholder?: string; pattern?: string; options?: { value: string; label: string }[]; number?: boolean }[]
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
  return <section className="panel da-panel" aria-labelledby={kind + '-title'}>
    <header className="da-head"><h2 id={kind + '-title'}>{title}</h2><p className="da-intro">{intro}</p><p className="da-example"><b>Example:</b> {example}</p></header>
    {rows.isError ? <ErrorState message={rows.error.message} retry={() => void rows.refetch()} /> : !rows.data ? <Skeleton /> : rows.data.length ? <div className="da-scroll"><table className="da-table">
      <thead><tr>{columns.map(column => <th key={column.head}>{column.head}</th>)}<th>Status</th>{manage && <th className="da-right">Actions</th>}</tr></thead>
      <tbody>{rows.data.map(item => <tr key={item.id}>{columns.map(column => <td key={column.head}>{column.cell(item)}</td>)}
        <td><Status tone={item.active ? 'good' : 'neutral'}>{item.active ? 'On' : 'Off'}</Status></td>
        {manage && <td className="da-right"><div className="da-row-actions"><Button disabled={toggle.isPending} onClick={() => toggle.mutate(item)}>{item.active ? 'Turn off' : 'Turn on'}</Button>
          <Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(item.id)}>Remove</Button></div></td>}</tr>)}</tbody>
    </table></div> : <p className="da-empty">Nothing added yet.</p>}
    {(toggle.isError || remove.isError) && <ErrorState message={(toggle.error ?? remove.error)!.message} />}
    {manage && <form className="da-form" onSubmit={event => { event.preventDefault(); create.mutate() }}>
      <div className="da-fields">{fields.map(field => <Field key={field.key} label={field.label} hint={field.hint}>{field.options
        ? <select value={form[field.key] ?? ''} required onChange={event => setForm({ ...form, [field.key]: event.target.value })}><option value="">Choose a result</option>{field.options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}</select>
        : <input value={form[field.key] ?? ''} required placeholder={field.placeholder} pattern={field.pattern} inputMode={field.number ? 'numeric' : undefined}
          onChange={event => setForm({ ...form, [field.key]: event.target.value })} />}</Field>)}</div>
      {create.isError && <ErrorState message={create.error.message} />}
      <div className="da-actions"><Button type="submit" variant="primary" disabled={create.isPending}>{create.isPending ? 'Adding…' : 'Add'}</Button></div>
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
  return <section className="panel da-panel" aria-labelledby="hopper-title">
    <header className="da-head"><h2 id="hopper-title">Hopper and list mix</h2>
      <p className="da-intro">The hopper is a ready queue of leads. With it on, Active mode takes the next lead from the queue instead of searching the lists each time. Every lead is still checked again for consent, suppression and recycle rules, so the queue never makes a lead dialable.</p></header>
    {hopper.isError ? <ErrorState message={hopper.error.message} retry={() => void hopper.refetch()} /> : !hopper.data ? <Skeleton /> : <>
      <div className="da-stats">
        <span><small>Hopper</small><Status tone={hopper.data.enabled ? 'good' : 'neutral'}>{hopper.data.enabled ? 'On' : 'Off'}</Status></span>
        <span><small>Leads queued</small><b>{hopper.data.queued}</b> of {hopper.data.size}</span>
        <span><small>Last filled</small><b>{hopper.data.filled_at ? new Date(hopper.data.filled_at).toLocaleString() : 'Never'}</b></span>
      </div>
      {hopper.data.per_list.length > 0 && <ul className="da-lists">{hopper.data.per_list.map(item => <li key={item.list_id}><span>{item.list_name}</span><b>{item.leads} queued</b></li>)}</ul>}
      {manage && <div className="da-controls">
        <div className="da-size"><Field label="Hopper size" hint="How many leads to keep ready (10 to 1000)."><input inputMode="numeric" value={size} placeholder={'Now ' + hopper.data.size + ' — type a new size'} onChange={event => setSize(event.target.value)} /></Field>
          <Button disabled={settings.isPending || !/^\d+$/.test(size)} onClick={() => settings.mutate({ size: Number(size) })}>Save size</Button></div>
        <div className="da-actions"><Button disabled={settings.isPending} onClick={() => settings.mutate({ enabled: !hopper.data.enabled })}>{hopper.data.enabled ? 'Turn off' : 'Turn on'}</Button>
          <Button variant="primary" disabled={refill.isPending} onClick={() => refill.mutate()}>{refill.isPending ? 'Refilling…' : 'Refill now'}</Button></div>
      </div>}
    </>}
    <h3 className="da-sub">List mix</h3>
    <p className="da-intro">Decides how many leads each list gives to the queue. A list with weight 2 gives two leads for every one lead of a list with weight 1. Once any weight is set, a list with an empty weight is left out of the mix.</p>
    {mix.isError || lists.isError ? <ErrorState message="The lists could not be loaded. Changing the list mix needs access to lead lists." /> : !mix.data || (manage && !lists.data) ? <Skeleton /> : manage ? <form className="da-form" onSubmit={event => { event.preventDefault(); saveMix.mutate() }}>
      {lists.data!.length === 0 ? <p className="da-empty">No lead lists yet. Upload a list first.</p> : <div className="da-mix">{lists.data!.map(list => <label key={list.id} className="da-mix-row"><span>{list.name}</span>
        <input inputMode="numeric" pattern="[0-9]*" aria-label={list.name + ' weight (1 to 20)'} placeholder="Weight 1–20, empty = not in mix" value={shown(list.id)} onChange={event => setWeights({ ...current, ...weights, [list.id]: event.target.value })} /></label>)}</div>}
      <div className="da-actions"><Button type="submit" variant="primary" disabled={saveMix.isPending}>{saveMix.isPending ? 'Saving…' : 'Save list mix'}</Button></div>
    </form> : mix.data.length ? <ul className="da-lists">{mix.data.map(item => <li key={item.list_id}><span>{item.list_name}</span><b>Weight {item.weight}</b></li>)}</ul> : <p className="da-empty">No list mix set.</p>}
    {error && <ErrorState message={error.message} />}
  </section>
}

function DialPolicy() {
  const { orgId } = useWorkspace()
  if (!orgId) return <EmptyState title="Select an organization" />
  return <>
    <PageHeader title="Dialing aids" description="Local caller ID by area code, quick-dial presets and lead recycle. None of them skips consent, suppression or calling-hours checks." />
    <div className="da-page">
      <HopperPanel key={'hopper-' + orgId} />
      <Section key={'ac-' + orgId} kind="areacode-caller-ids" title="Area code caller ID"
        intro="Shows the customer a local-looking number. When an agent calls a number in the area code listed here, the customer sees this caller ID instead. It must be an approved inbound number of the workspace. If an agent picks a caller ID themselves, that choice wins." example="area code 212 → caller ID 2125550100, so a customer in New York sees a New York number."
        columns={[{ head: 'Area code', cell: item => item.areacode ?? '' }, { head: 'Caller ID', cell: item => item.caller_id ?? '' }]}
        fields={[{ key: 'areacode', label: 'Area code', hint: 'The first 3 digits of the number being called.', placeholder: 'e.g. 212', pattern: '[2-9][0-9]{2}' }, { key: 'caller_id', label: 'Caller ID', hint: 'An approved inbound number of this workspace.', placeholder: 'e.g. 2125550100' }]} />
      <Section key={'pr-' + orgId} kind="dial-presets" title="Quick-dial presets" intro="Saved names and numbers that agents see on the softphone. Choosing one only fills in the number; the agent still presses Call, and every dial check still applies." example="Support line → +15550100000."
        columns={[{ head: 'Name', cell: item => item.name ?? '' }, { head: 'Number', cell: item => item.number ?? '' }]}
        fields={[{ key: 'name', label: 'Name', hint: 'What the agent sees.', placeholder: 'e.g. Support line' }, { key: 'number', label: 'Number', hint: 'With country code.', placeholder: 'e.g. +15550100000' }]} />
      <Section key={'lr-' + orgId} kind="lead-recycle-rules" title="Lead recycle"
        intro="Decides when Active mode may call the same lead again. Pick the result of the lead's last call, how long to wait, and how many attempts in total are allowed. Results with no rule here are not restricted." example="No answer → wait 60 minutes, at most 3 attempts."
        columns={[{ head: 'Last result', cell: item => RESULT_LABELS[item.status ?? ''] ?? item.status ?? '' }, { head: 'Wait (minutes)', cell: item => String(item.delay_minutes ?? '') }, { head: 'Max attempts', cell: item => String(item.max_attempts ?? '') }]}
        fields={[{ key: 'status', label: 'Last result', hint: 'How the lead\'s last call ended.', options: Object.entries(RESULT_LABELS).map(([value, label]) => ({ value, label })) },
          { key: 'delay_minutes', label: 'Wait before calling again', hint: 'In minutes.', placeholder: 'e.g. 60', number: true, pattern: '[0-9]+' }, { key: 'max_attempts', label: 'Maximum attempts', hint: 'Total calls allowed to this lead.', placeholder: 'e.g. 3', number: true, pattern: '[0-9]+' }]} />
    </div>
  </>
}

export default [
  { path: '/dialing-aids', title: 'Dialing aids', group: 'Operations', icon: PhoneCall, authenticated: true, requiresOrg: true, permission: 'campaigns.read', Component: DialPolicy },
] satisfies WorkspacePage[]
