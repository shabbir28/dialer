import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Download } from 'lucide-react'
import { Button, EmptyState, ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { usePaging } from '../../usePaging'
import { downloadInventory } from '../inventory-csv'

const hms = (seconds: number) => {
  const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60
  return h + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0')
}
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : '—')
const dayKey = (d: Date) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
const shift = (days: number) => { const d = new Date(); d.setDate(d.getDate() + days); return dayKey(d) }

type Preset = 'today' | 'yesterday' | 'week' | 'month' | 'custom'
const PRESETS: { key: Preset; label: string }[] = [
  { key: 'today', label: 'Today' }, { key: 'yesterday', label: 'Yesterday' }, { key: 'week', label: 'This week' }, { key: 'month', label: 'This month' }, { key: 'custom', label: 'Custom' },
]
/** The first and last day a preset stands for (a week starts on Monday; the month may not run past today). */
function rangeOf(preset: Exclude<Preset, 'custom'>): { from: string; to: string } {
  const now = new Date()
  if (preset === 'today') return { from: shift(0), to: shift(0) }
  if (preset === 'yesterday') return { from: shift(-1), to: shift(-1) }
  if (preset === 'week') return { from: shift(-((now.getDay() + 6) % 7)), to: shift(0) }
  return { from: shift(1 - now.getDate()), to: shift(0) }
}

type Stats = { from: string; to: string; total: { calls: number; seconds: number }; statuses: { status: string; calls: number; seconds: number }[]
  sessions: { event: 'LOGIN' | 'LOGOUT'; at: string }[]; calls: { started_at: string; seconds: number; direction: string; number: string; status: string }[] }
type Status = { active: boolean; signed_in: boolean; last_seen: string | null; last_sign_in: string | null; last_sign_out: string | null
  workspaces: { organization_id: number; name: string; paused: boolean; pause_code: string | null; call_state: string | null }[] }
type Sheet = { days: { date: string; first_sign_in: string | null; last_activity: string | null; sign_ins: number; logged_in_seconds: number; calls: number; talk_seconds: number }[] }

function Table({ head, rows, empty, records }: { head: string[]; rows: (string | number)[][]; empty: string; records: string }) {
  const paging = usePaging(rows, 10, records)
  if (rows.length === 0) return <p className="vc-muted ua-empty">{empty}</p>
  return (
    <>
      <div className="vc-scroll"><table className="vc-table"><thead><tr>{head.map((h) => <th key={h}>{h}</th>)}</tr></thead>
        <tbody>{paging.rows.map((row, i) => <tr key={i}>{row.map((cell, j) => <td key={j}>{cell}</td>)}</tr>)}</tbody></table></div>
      {paging.pager}
    </>
  )
}

/** One page per user: status now, login and logout totals, the time sheet, sign-in events and calls for a date range, with CSV export. */
export function UserActivity({ id, name, onBack }: { id: number; name: string; onBack: () => void }) {
  const [preset, setPreset] = useState<Preset>('today')
  const [range, setRange] = useState(rangeOf('today'))
  const query = 'from=' + range.from + '&to=' + range.to
  const base = '/api/v1/identity/users/' + id
  const status = useQuery({ queryKey: ['identity', 'user-status', id], refetchInterval: 15000, queryFn: async ({ signal }) => (await apiRequest<Status>(base + '/status', { signal })).data })
  const stats = useQuery({ queryKey: ['identity', 'user-stats', id, range], queryFn: async ({ signal }) => (await apiRequest<Stats>(base + '/stats?' + query, { signal })).data })
  const sheet = useQuery({ queryKey: ['identity', 'user-time-sheet', id, range], queryFn: async ({ signal }) => (await apiRequest<Sheet>(base + '/time-sheet?' + query, { signal })).data })
  const pick = (key: Preset) => { setPreset(key); if (key !== 'custom') setRange(rangeOf(key)) }
  const ready = !!stats.data && !!sheet.data
  const logins = stats.data?.sessions.filter((s) => s.event === 'LOGIN').length ?? 0
  const logouts = stats.data?.sessions.filter((s) => s.event === 'LOGOUT').length ?? 0
  const loggedIn = sheet.data?.days.reduce((n, d) => n + d.logged_in_seconds, 0) ?? 0
  const online = status.data?.signed_in
  const exportCsv = () => {
    if (!stats.data || !sheet.data) return
    downloadInventory('user-' + id + '-activity-' + range.from + '-to-' + range.to + '.csv', [
      ['User', name, 'ID', id], ['From', range.from, 'To', range.to], [],
      ['Total logins', logins, 'Total logouts', logouts, 'Logged-in time', hms(loggedIn), 'Calls', stats.data.total.calls, 'Talk time', hms(stats.data.total.seconds)], [],
      ['TIME SHEET'], ['Date', 'First login', 'Last activity', 'Logins', 'Logged-in time', 'Calls', 'Talk time'],
      ...sheet.data.days.map((d) => [d.date, d.first_sign_in ?? '', d.last_activity ?? '', d.sign_ins, hms(d.logged_in_seconds), d.calls, hms(d.talk_seconds)]), [],
      ['LOGIN AND LOGOUT'], ['Event', 'Date and time'], ...stats.data.sessions.map((s) => [s.event, s.at]), [],
      ['TALK TIME BY STATUS'], ['Status', 'Count', 'Hours:MM:SS'], ...stats.data.statuses.map((s) => [s.status, s.calls, hms(s.seconds)]), [],
      ['CALLS'], ['Date and time', 'Length', 'Status', 'Phone', 'Direction'], ...stats.data.calls.map((c) => [c.started_at, hms(c.seconds), c.status, c.number, c.direction]),
    ])
  }
  return (
    <div className="vc-modify ua-page">
      <div className="vc-card">
        <div className="vc-card-head ua-head">
          <div className="ua-title">
            <button type="button" className="ua-back" onClick={onBack} aria-label="Back to users" title="Back to users"><ArrowLeft aria-hidden="true" size={16} /></button>
            <h2>{name} <span className="vc-sub">· user {id}</span></h2>
            {status.data && <span className={'ua-state ' + (online ? 'on' : 'off')}>{online ? 'Online' : 'Offline'}</span>}
          </div>
          <Button type="button" onClick={exportCsv} disabled={!ready}><Download size={14} aria-hidden="true" /> Export CSV</Button>
        </div>
        <div className="ua-range">
          <div className="ua-presets" role="group" aria-label="Date range">
            {PRESETS.map((p) => <button key={p.key} type="button" aria-pressed={preset === p.key} onClick={() => pick(p.key)}>{p.label}</button>)}
          </div>
          <label className="vc-check">From <input type="date" aria-label="From date" value={range.from} max={range.to} onChange={(e) => { setPreset('custom'); setRange({ ...range, from: e.target.value }) }} /></label>
          <label className="vc-check">To <input type="date" aria-label="To date" value={range.to} min={range.from} max={shift(0)} onChange={(e) => { setPreset('custom'); setRange({ ...range, to: e.target.value }) }} /></label>
        </div>
        <p className="vc-muted ua-note">Showing {range.from === range.to ? range.from : range.from + ' to ' + range.to}. A range can be at most 31 days.</p>
      </div>

      {stats.isError || sheet.isError ? <ErrorState message="Activity could not be loaded. Check the date range." retry={() => { void stats.refetch(); void sheet.refetch() }} />
        : !ready ? <Skeleton label="Loading activity" /> : (
          <>
            <div className="ua-kpis" aria-label="Totals for the range">
              <div><b>{logins}</b><span>Total logins</span></div>
              <div><b>{logouts}</b><span>Total logouts</span></div>
              <div><b>{hms(loggedIn)}</b><span>Logged-in time</span></div>
              <div><b>{stats.data.total.calls}</b><span>Calls</span></div>
              <div><b>{hms(stats.data.total.seconds)}</b><span>Talk time</span></div>
            </div>
            <div className="vc-card"><div className="vc-card-head"><h2>Status now</h2></div>
              <div className="ua-facts">
                <span><i>Last seen</i>{when(status.data?.last_seen ?? null)}</span>
                <span><i>Last sign-in</i>{when(status.data?.last_sign_in ?? null)}</span>
                <span><i>Last sign-out</i>{when(status.data?.last_sign_out ?? null)}</span>
                <span><i>Account active</i>{status.data ? (status.data.active ? 'Yes' : 'No') : '—'}</span>
              </div>
              {status.data && status.data.workspaces.length > 0 && (
                <Table head={['Workspace', 'State', 'Pause code']} records="workspaces" empty="" rows={status.data.workspaces.map((w) => [w.name,
                  w.call_state ? w.call_state.toUpperCase() : w.paused ? 'PAUSED' : status.data.signed_in ? 'READY' : 'LOGGED OUT', w.pause_code ?? '—'])} />
              )}
            </div>
            <div className="vc-card"><div className="vc-card-head"><h2>Time sheet</h2></div>
              <Table head={['Date', 'First login', 'Last activity', 'Logins', 'Logged-in time', 'Calls', 'Talk time']} records="days" empty="No days in this range."
                rows={sheet.data.days.map((d) => [d.date, when(d.first_sign_in), when(d.last_activity), d.sign_ins, hms(d.logged_in_seconds), d.calls, hms(d.talk_seconds)])} /></div>
            <div className="vc-card"><div className="vc-card-head"><h2>Login and logout</h2></div>
              <Table head={['Event', 'Date and time']} records="events" empty="No sign-ins or sign-outs in this range." rows={stats.data.sessions.map((s) => [s.event === 'LOGIN' ? 'Login' : 'Logout', when(s.at)])} /></div>
            <div className="vc-card"><div className="vc-card-head"><h2>Talk time by status</h2></div>
              <Table head={['Status', 'Count', 'Hours:MM:SS']} records="statuses" empty="No calls in this range."
                rows={[...stats.data.statuses.map((s) => [s.status, s.calls, hms(s.seconds)]), ...(stats.data.statuses.length ? [['TOTAL', stats.data.total.calls, hms(stats.data.total.seconds)]] : [])]} /></div>
            <div className="vc-card"><div className="vc-card-head"><h2>Calls</h2></div>
              {stats.data.calls.length === 0 ? <EmptyState title="No calls in this range" /> : (
                <Table head={['#', 'Date and time', 'Length', 'Status', 'Phone', 'Direction']} records="calls"
                  empty="" rows={stats.data.calls.map((c, i) => [i + 1, when(c.started_at), hms(c.seconds), c.status, c.number, c.direction])} />)}</div>
          </>
        )}
    </div>
  )
}
