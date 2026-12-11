import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ClipboardCheck } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

type State = 'assigned' | 'submitted' | 'approved' | 'acknowledged' | 'disputed' | 'closed'
interface Review {
  id: number; recording_id: number; template_id: number; assigned_to: number; agent_user_id: number | null; state: State
  qc_code?: { code: string; name: string; outcome: string } | null; score?: { weighted_score?: number; critical_failed?: boolean } | null
  dispute_reason: string | null; resolution: string | null
  events?: { id: number; action: string; note: string | null; shared: boolean; at: string }[]
}
interface Code { id: number; code: string; name: string; outcome: 'pass' | 'fail' | 'review' }
interface Template { id: number; name: string; criteria: string[] }
interface Named { id: number; name?: string; label?: string }
const label = (item: Named) => item.name ?? item.label ?? '#' + item.id
const tone = (state: State) => state === 'approved' || state === 'acknowledged' ? 'good' : state === 'disputed' ? 'warn' : 'neutral'

function Queue({ base, manage, userId }: { base: string; manage: boolean; userId: number }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [filter, setFilter] = useState('')
  const [open, setOpen] = useState<number | null>(null)
  const reviews = useQuery({ queryKey: ['qa-reviews', base, filter], queryFn: ({ signal }) => readDirectory<Review>(base + '/qa-reviews' + (filter ? '?state=' + filter : ''), signal) })
  const codes = useQuery({ queryKey: ['qc-codes', base], queryFn: ({ signal }) => readDirectory<Code>(base + '/qc-codes', signal) })
  const templates = useQuery({ queryKey: ['qa-templates', base], queryFn: ({ signal }) => readDirectory<Template>(base + '/qa-templates', signal) })
  const people = useQuery({ queryKey: ['qa-people', base], enabled: manage, queryFn: ({ signal }) => readDirectory<Named>(base + '/memberships', signal) })
  const recordings = useQuery({ queryKey: ['qa-recordings', base], enabled: manage, queryFn: ({ signal }) => readDirectory<Named>(base + '/recordings', signal) })
  const detail = useQuery({ queryKey: ['qa-review', base, open], enabled: open !== null, queryFn: ({ signal }) => apiRequest<Review>(base + '/qa-reviews/' + open, { signal }) })
  const [create, setCreate] = useState({ recording: '', template: '', evaluator: '', agent: '' })
  const [scores, setScores] = useState<Record<string, string>>({})
  const [text, setText] = useState('')
  const [code, setCode] = useState('')
  const refresh = async () => { await cache.invalidateQueries({ queryKey: ['qa-reviews'] }); await cache.invalidateQueries({ queryKey: ['qa-review'] }) }
  const act = useMutation({
    mutationFn: ({ id, action, body }: { id: number; action: string; body?: unknown }) => apiRequest(base + '/qa-reviews/' + id + '/' + action, { method: 'POST', body: body === undefined ? undefined : JSON.stringify(body) }),
    onSuccess: async (_d, v) => { notify('Review updated: ' + v.action); setText(''); await refresh() },
  })
  const add = useMutation({
    mutationFn: () => apiRequest(base + '/qa-reviews', { method: 'POST', body: JSON.stringify({ recording_id: Number(create.recording), template_id: Number(create.template), assigned_to: Number(create.evaluator), ...(create.agent ? { agent_user_id: Number(create.agent) } : {}) }) }),
    onSuccess: async () => { notify('Review assigned.'); await refresh() },
  })
  const template = (id: number) => templates.data?.find(item => item.id === id)
  const selected = detail.data?.data
  return <section className="panel p-6" aria-labelledby="queue-title">
    <h2 id="queue-title">Review queue</h2>
    <Field label="Show"><select value={filter} onChange={event => setFilter(event.target.value)}>
      <option value="">All states</option>{['assigned', 'submitted', 'approved', 'acknowledged', 'disputed', 'closed'].map(state => <option key={state} value={state}>{state}</option>)}</select></Field>
    {reviews.isError ? <ErrorState message={reviews.error.message} retry={() => void reviews.refetch()} /> : !reviews.data ? <Skeleton /> : reviews.data.length ? <table>
      <thead><tr><th>#</th><th>Recording</th><th>Template</th><th>State</th><th /></tr></thead>
      <tbody>{reviews.data.map(review => <tr key={review.id}><td>{review.id}</td><td>{review.recording_id}</td><td>{template(review.template_id)?.name ?? review.template_id}</td>
        <td><Status tone={tone(review.state)}>{review.state}</Status></td>
        <td><Button onClick={() => { setOpen(review.id); setScores({}); setText(''); setCode('') }}>Open</Button></td></tr>)}</tbody>
    </table> : <EmptyState title="No reviews" />}
    {open !== null && <div className="panel p-4" role="region" aria-label={'Review ' + open}>
      {!selected ? <Skeleton /> : <>
        <h3>Review {selected.id} <Status tone={tone(selected.state)}>{selected.state}</Status></h3>
        {selected.score && <p>Score: <strong>{selected.score.weighted_score}</strong>{selected.score.critical_failed ? ' — critical criterion failed' : ''}{selected.qc_code ? ' · QC code ' + selected.qc_code.code : ''}</p>}
        {selected.dispute_reason && <p>Dispute: {selected.dispute_reason}{selected.resolution ? ' (' + selected.resolution + ')' : ''}</p>}
        <ul>{(selected.events ?? []).map(event => <li key={event.id}>{new Date(event.at).toLocaleString()} · {event.action}{event.note ? ': ' + event.note : ''}{event.shared ? ' (shared with agent)' : ''}</li>)}</ul>
        {selected.state === 'assigned' && selected.assigned_to === userId && <form onSubmit={event => { event.preventDefault(); act.mutate({ id: selected.id, action: 'submit', body: { base_revision: 0, scores: Object.fromEntries((template(selected.template_id)?.criteria ?? []).map(key => [key, Number(scores[key] ?? 0)])) } }) }}>
          <h4>Score each criterion (0 to 5)</h4>
          {(template(selected.template_id)?.criteria ?? []).map(key => <Field key={key} label={key}><input type="number" min={0} max={5} value={scores[key] ?? ''} required onChange={event => setScores({ ...scores, [key]: event.target.value })} /></Field>)}
          <Button type="submit" variant="primary" disabled={act.isPending}>Submit scores</Button></form>}
        {manage && selected.state === 'submitted' && selected.assigned_to !== userId && <div>
          <Field label="QC code"><select value={code} onChange={event => setCode(event.target.value)}><option value="">Choose</option>{(codes.data ?? []).map(item => <option key={item.id} value={item.id}>{item.code} · {item.name}</option>)}</select></Field>
          <Field label="Note"><input value={text} maxLength={1000} onChange={event => setText(event.target.value)} /></Field>
          <Button variant="primary" disabled={!code || act.isPending} onClick={() => act.mutate({ id: selected.id, action: 'approve', body: { qc_code_id: Number(code), ...(text.trim() ? { note: text } : {}) } })}>Approve</Button>
          <Button disabled={!text.trim() || act.isPending} onClick={() => act.mutate({ id: selected.id, action: 'return', body: { note: text } })}>Return for rework</Button></div>}
        {manage && selected.state === 'disputed' && selected.assigned_to !== userId && <div>
          <Field label="Note"><input value={text} maxLength={1000} onChange={event => setText(event.target.value)} /></Field>
          {(['upheld', 'overturned'] as const).map(resolution => <Button key={resolution} disabled={act.isPending} onClick={() => act.mutate({ id: selected.id, action: 'resolve', body: { resolution, ...(text.trim() ? { note: text } : {}) } })}>Resolve: {resolution}</Button>)}</div>}
        {(manage || selected.assigned_to === userId) && <div><Field label="Coaching note"><input value={text} maxLength={1000} onChange={event => setText(event.target.value)} /></Field>
          <Button disabled={!text.trim() || act.isPending} onClick={() => act.mutate({ id: selected.id, action: 'note', body: { note: text, shared: false } })}>Add private note</Button>
          <Button disabled={!text.trim() || act.isPending} onClick={() => act.mutate({ id: selected.id, action: 'note', body: { note: text, shared: true } })}>Add note shared with agent</Button></div>}
        {act.isError && <ErrorState message={act.error.message} />}
      </>}
    </div>}
    {manage && <form onSubmit={event => { event.preventDefault(); add.mutate() }}>
      <h3>Assign a recording for review</h3>
      <Field label="Recording"><select value={create.recording} required onChange={event => setCreate({ ...create, recording: event.target.value })}><option value="">Choose</option>{(recordings.data ?? []).map(item => <option key={item.id} value={item.id}>{label(item)}</option>)}</select></Field>
      <Field label="Template"><select value={create.template} required onChange={event => setCreate({ ...create, template: event.target.value })}><option value="">Choose</option>{(templates.data ?? []).map(item => <option key={item.id} value={item.id}>{item.name}</option>)}</select></Field>
      <Field label="Evaluator"><select value={create.evaluator} required onChange={event => setCreate({ ...create, evaluator: event.target.value })}><option value="">Choose</option>{(people.data ?? []).map(item => <option key={item.id} value={item.id}>{label(item)}</option>)}</select></Field>
      <Field label="Agent being reviewed"><select value={create.agent} onChange={event => setCreate({ ...create, agent: event.target.value })}><option value="">None</option>{(people.data ?? []).map(item => <option key={item.id} value={item.id}>{label(item)}</option>)}</select></Field>
      {add.isError && <ErrorState message={add.error.message} />}
      <Button type="submit" variant="primary" disabled={add.isPending}>Assign review</Button>
    </form>}
  </section>
}

function Codes({ base, manage }: { base: string; manage: boolean }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const codes = useQuery({ queryKey: ['qc-codes', base], queryFn: ({ signal }) => readDirectory<Code>(base + '/qc-codes', signal) })
  const [form, setForm] = useState({ code: '', name: '', outcome: 'pass' })
  const refresh = () => cache.invalidateQueries({ queryKey: ['qc-codes'] })
  const create = useMutation({ mutationFn: () => apiRequest(base + '/qc-codes', { method: 'POST', body: JSON.stringify(form) }), onSuccess: async () => { notify('QC code saved.'); setForm({ ...form, code: '', name: '' }); await refresh() } })
  const archive = useMutation({ mutationFn: (id: number) => apiRequest(base + '/qc-codes/' + id, { method: 'DELETE' }), onSuccess: async () => { notify('QC code archived.'); await refresh() } })
  return <section className="panel p-6" aria-labelledby="codes-title">
    <h2 id="codes-title">QC codes</h2>
    {codes.isError ? <ErrorState message={codes.error.message} retry={() => void codes.refetch()} /> : !codes.data ? <Skeleton /> : codes.data.length ? <table>
      <thead><tr><th>Code</th><th>Name</th><th>Outcome</th>{manage && <th />}</tr></thead>
      <tbody>{codes.data.map(item => <tr key={item.id}><td>{item.code}</td><td>{item.name}</td><td>{item.outcome}</td>{manage && <td><Button variant="danger" disabled={archive.isPending} onClick={() => archive.mutate(item.id)}>Archive</Button></td>}</tr>)}</tbody>
    </table> : <EmptyState title="No QC codes yet" />}
    {archive.isError && <ErrorState message={archive.error.message} />}
    {manage && <form onSubmit={event => { event.preventDefault(); create.mutate() }}>
      <Field label="Code"><input value={form.code} maxLength={24} required pattern="[A-Za-z0-9_-]+" onChange={event => setForm({ ...form, code: event.target.value })} /></Field>
      <Field label="Name"><input value={form.name} maxLength={100} required onChange={event => setForm({ ...form, name: event.target.value })} /></Field>
      <Field label="Outcome"><select value={form.outcome} onChange={event => setForm({ ...form, outcome: event.target.value })}>{['pass', 'fail', 'review'].map(item => <option key={item}>{item}</option>)}</select></Field>
      {create.isError && <ErrorState message={create.error.message} />}
      <Button type="submit" variant="primary" disabled={create.isPending}>Add code</Button>
    </form>}
  </section>
}

export function Mine({ base }: { base: string }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const mine = useQuery({ queryKey: ['qa-reviews', base, 'mine'], queryFn: ({ signal }) => readDirectory<Review>(base + '/qa-reviews/mine', signal) })
  const [reason, setReason] = useState<Record<number, string>>({})
  const act = useMutation({
    mutationFn: ({ id, action, body }: { id: number; action: string; body?: unknown }) => apiRequest(base + '/qa-reviews/' + id + '/' + action, { method: 'POST', body: body === undefined ? undefined : JSON.stringify(body) }),
    onSuccess: async (_d, v) => { notify(v.action === 'acknowledge' ? 'Review acknowledged.' : 'Dispute sent.'); await cache.invalidateQueries({ queryKey: ['qa-reviews'] }) },
  })
  return <section className="panel p-6" aria-labelledby="mine-title">
    <h2 id="mine-title">My QA results</h2>
    {mine.isError ? (mine.error instanceof ApiError && mine.error.status === 403 ? <p>Reviews of your own calls appear here when you take calls.</p> : <ErrorState message={mine.error.message} retry={() => void mine.refetch()} />) : !mine.data ? <Skeleton /> : mine.data.length ? mine.data.map(review => <article key={review.id} className="panel p-4">
      <h3>Review {review.id} <Status tone={tone(review.state)}>{review.state}</Status></h3>
      {review.score && <p>Score {review.score.weighted_score}{review.score.critical_failed ? ' — a critical criterion failed' : ''}{review.qc_code ? ' · ' + review.qc_code.code + ' ' + review.qc_code.name : ''}</p>}
      <ul>{(review.events ?? []).map(event => <li key={event.id}>{event.action}{event.note ? ': ' + event.note : ''}</li>)}</ul>
      {review.state === 'approved' && <div>
        <Button variant="primary" disabled={act.isPending} onClick={() => act.mutate({ id: review.id, action: 'acknowledge' })}>Acknowledge</Button>
        <Field label="Reason to dispute"><input value={reason[review.id] ?? ''} maxLength={1000} onChange={event => setReason({ ...reason, [review.id]: event.target.value })} /></Field>
        <Button disabled={!(reason[review.id] ?? '').trim() || act.isPending} onClick={() => act.mutate({ id: review.id, action: 'dispute', body: { reason: reason[review.id] } })}>Dispute</Button></div>}
    </article>) : <EmptyState title="Nothing to show yet" />}
    {act.isError && <ErrorState message={act.error.message} />}
  </section>
}

function QualityReviews() {
  const { orgId, session } = useWorkspace()
  if (!orgId || !session) return <EmptyState title="Select an organization" />
  const base = '/api/v1/organizations/' + orgId
  const canRead = session.permissions.includes('recordings.read')
  const manage = session.permissions.includes('recordings.manage')
  return <>
    <PageHeader title="QA Reviews" description="Assign recordings for review, approve with a QC code, and let agents acknowledge or dispute" />
    <div className="space-y-4">
      {canRead && <Queue key={'queue-' + orgId} base={base} manage={manage} userId={session.id} />}
      {canRead && <Codes key={'codes-' + orgId} base={base} manage={manage} />}
      <Mine key={'mine-' + orgId} base={base} />
    </div>
  </>
}

export default [
  { path: '/qa-reviews', title: 'QA Reviews', group: 'Operations', icon: ClipboardCheck, authenticated: true, requiresOrg: true, Component: QualityReviews },
] satisfies WorkspacePage[]
