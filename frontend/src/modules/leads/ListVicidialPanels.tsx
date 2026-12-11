import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { Button, EmptyState, ErrorState, RegisterSummary, Skeleton } from '../../ui'
import './list-vicidial.css'

type Field = { key: string; label: string; type: 'text' | 'choice'; default: string; max?: number; options?: string[]; labels?: Record<string, string>; note?: string }
type Section = { name: string; fields: Field[] }
type View = { sections: Section[]; version: number; settings: Record<string, string>; reset_at: string | null }
type Split = { called: number; not_called: number }
type Stats = {
  list_id: number
  total: number
  reset_at: string | null
  statuses: (Split & { status: string; name: string; dialable: number; penetration: number })[]
  owners: (Split & { owner: string })[]
  ranks: (Split & { rank: string })[]
  time_zones: (Split & { zone: string; gmt: string })[]
  called_counts: { max: number; rows: { status: string; name: string; counts: number[]; subtotal: number }[] }
}

/** The VICIdial Modify List screen: calling settings and overrides of one list. */
export function ListSettings({ base, writable }: { base: string; writable: boolean }) {
  const cache = useQueryClient()
  const key = ['list-vicidial', base]
  const view = useQuery({ queryKey: key, queryFn: async ({ signal }) => (await apiRequest<View>(base, { signal })).data })
  const [draft, setDraft] = useState<Record<string, string>>({})
  const [saved, setSaved] = useState(false)
  useEffect(() => { if (view.data) setDraft(view.data.settings) }, [view.data])
  const save = useMutation({
    mutationFn: async () => (await apiRequest<View>(base, { method: 'PUT', body: JSON.stringify({ expected_version: view.data!.version, settings: draft }) })).data,
    onSuccess: (next) => { cache.setQueryData(key, next); setSaved(true) },
  })
  if (view.isPending) return <Skeleton />
  if (view.isError) return <ErrorState message={view.error.message} retry={() => void view.refetch()} />
  return (
    <form className="lv-form" onSubmit={(e) => { e.preventDefault(); setSaved(false); save.mutate() }}>
      {view.data.sections.map((section) => (
        <section key={section.name} className="panel lv-section">
          <h2>{section.name}</h2>
          <div className="lv-grid">
            {section.fields.map((f) => (
              <label key={f.key} className="lv-field">
                <span>{f.label}</span>
                {f.type === 'choice'
                  ? <select value={draft[f.key] ?? f.default} disabled={!writable} onChange={(e) => setDraft({ ...draft, [f.key]: e.target.value })}>
                      {f.options!.map((o) => <option key={o} value={o}>{f.labels?.[o] ?? o}</option>)}
                    </select>
                  : <input value={draft[f.key] ?? ''} maxLength={f.max} disabled={!writable} onChange={(e) => setDraft({ ...draft, [f.key]: e.target.value })} />}
                {f.note && <small>{f.note}</small>}
              </label>
            ))}
          </div>
        </section>
      ))}
      {save.isError && <ErrorState message={save.error.message} />}
      {writable && <div className="lv-actions"><Button type="submit" variant="primary" disabled={save.isPending}>SUBMIT</Button>{saved && <span role="status">Saved</span>}</div>}
    </form>
  )
}

const pct = (n: number, total: number) => (total ? Math.round((100 * n) / total) : 0) + '%'

/** The tables VICIdial shows under a list: statuses, owners, ranks and called counts. */
export function ListStatistics({ base }: { base: string }) {
  const stats = useQuery({ queryKey: ['list-vicidial-stats', base], queryFn: async ({ signal }) => (await apiRequest<Stats>(base + '/stats', { signal })).data })
  if (stats.isPending) return <Skeleton />
  if (stats.isError) return <ErrorState message={stats.error.message} retry={() => void stats.refetch()} />
  const s = stats.data
  if (s.total === 0) return <EmptyState title="This list has no leads yet" />
  const called = s.statuses.reduce((n, r) => n + r.called, 0)
  const notCalled = s.statuses.reduce((n, r) => n + r.not_called, 0)
  const dialable = s.statuses.reduce((n, r) => n + r.dialable, 0)
  const split = (title: string, name: string, rows: { label: string; called: number; not_called: number }[]) => (
    <section className="panel lv-section"><h2>{title}</h2>
      <table className="lv-table"><thead><tr><th>{name}</th><th className="num">Called</th><th className="num">Not called</th></tr></thead>
        <tbody>{rows.map((r) => <tr key={r.label}><td>{r.label || '—'}</td><td className="num">{r.called}</td><td className="num">{r.not_called}</td></tr>)}</tbody>
        <tfoot><tr><td>TOTAL</td><td className="num">{rows.reduce((n, r) => n + r.called, 0)}</td><td className="num">{rows.reduce((n, r) => n + r.not_called, 0)}</td></tr></tfoot></table>
    </section>
  )
  return (
    <div className="lv-stats">
      <RegisterSummary metrics={[{ label: 'Leads', value: s.total }, { label: 'Called', value: called }, { label: 'Not called', value: notCalled }, { label: 'Dialable', value: dialable }]} />
      <section className="panel lv-section"><h2>Statuses within this list</h2>
        <div className="lv-scroll"><table className="lv-table">
          <thead><tr><th>Status</th><th>Status name</th><th className="num">Called</th><th className="num">Not called</th><th className="num">Dialable</th><th className="num">Penetration</th></tr></thead>
          <tbody>{s.statuses.map((r) => <tr key={r.status}><td>{r.status}</td><td>{r.name}</td><td className="num">{r.called}</td><td className="num">{r.not_called}</td><td className="num">{r.dialable}</td><td className="num">{r.penetration}%</td></tr>)}</tbody>
          <tfoot><tr><td colSpan={2}>TOTAL</td><td className="num">{called}</td><td className="num">{notCalled}</td><td className="num">{dialable}</td><td className="num">{pct(called, s.total)}</td></tr></tfoot>
        </table></div>
      </section>
      {split('Owners within this list', 'Owner', s.owners.map((r) => ({ label: r.owner, called: r.called, not_called: r.not_called })))}
      {split('Time zones within this list', 'GMT offset', s.time_zones.map((r) => ({ label: (Number(r.gmt) >= 0 ? '+' : '') + r.gmt + ' (' + r.zone + ')', called: r.called, not_called: r.not_called })))}
      {split('Ranks within this list', 'Rank', s.ranks.map((r) => ({ label: r.rank, called: r.called, not_called: r.not_called })))}
      {s.called_counts.max > 0 && (
        <section className="panel lv-section"><h2>Called counts within this list</h2>
          <div className="lv-scroll"><table className="lv-table">
            <thead><tr><th>Status</th><th>Status name</th>{Array.from({ length: s.called_counts.max }, (_, i) => <th key={i} className="num">{i + 1}</th>)}<th className="num">Subtotal</th></tr></thead>
            <tbody>{s.called_counts.rows.map((r) => <tr key={r.status}><td>{r.status}</td><td>{r.name}</td>{r.counts.map((c, i) => <td key={i} className="num">{c || ''}</td>)}<td className="num">{r.subtotal}</td></tr>)}</tbody>
          </table></div>
        </section>
      )}
    </div>
  )
}

/** "Reset Lead-Called-Status for this list". */
export function ListReset({ base, writable }: { base: string; writable: boolean }) {
  const cache = useQueryClient()
  const [confirm, setConfirm] = useState(false)
  const view = useQuery({ queryKey: ['list-vicidial', base], queryFn: async ({ signal }) => (await apiRequest<View>(base, { signal })).data })
  const reset = useMutation({
    mutationFn: async () => (await apiRequest<View>(base + '/reset', { method: 'POST' })).data,
    onSuccess: async () => { setConfirm(false); await cache.invalidateQueries({ queryKey: ['list-vicidial'] }); await cache.invalidateQueries({ queryKey: ['list-vicidial-stats'] }) },
  })
  return (
    <section className="panel lv-section">
      <h2>Reset lead called status</h2>
      <p>Every lead of this list counts as not called again, so the campaign's Dial Statuses and call limits start over. The call history stays in the reports.</p>
      <p>{view.data?.reset_at ? 'Last reset: ' + new Date(view.data.reset_at).toLocaleString() : 'This list has never been reset.'}</p>
      {reset.isError && <ErrorState message={reset.error.message} />}
      {writable && (confirm
        ? <div className="lv-actions"><Button variant="primary" disabled={reset.isPending} onClick={() => reset.mutate()}>Yes, reset this list</Button><Button onClick={() => setConfirm(false)}>Cancel</Button></div>
        : <Button onClick={() => setConfirm(true)}>Reset lead called status…</Button>)}
    </section>
  )
}
