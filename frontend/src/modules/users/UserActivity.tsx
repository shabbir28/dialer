import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { EmptyState, ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'

const hms = (seconds: number) => {
  const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60
  return h + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0')
}
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : '—')
const today = () => new Date().toISOString().slice(0, 10)

function Range({ from, to, onChange }: { from: string; to: string; onChange: (from: string, to: string) => void }) {
  return (
    <div className="vc-tools">
      <label className="vc-check">Date <input type="date" aria-label="From date" value={from} max={to} onChange={(e) => onChange(e.target.value, to)} /></label>
      <label className="vc-check">To <input type="date" aria-label="To date" value={to} min={from} onChange={(e) => onChange(from, e.target.value)} /></label>
    </div>
  )
}

type Stats = { from: string; to: string; total: { calls: number; seconds: number }; statuses: { status: string; calls: number; seconds: number }[]
  sessions: { event: 'LOGIN' | 'LOGOUT'; at: string }[]; calls: { started_at: string; seconds: number; direction: string; number: string; status: string }[] }

/** VICIdial User Stats: talk time by status, sign-in events and the calls of the period. */
export function UserStats({ id, name }: { id: number; name: string }) {
  const [range, setRange] = useState({ from: today(), to: today() })
  const stats = useQuery({ queryKey: ['identity', 'user-stats', id, range], queryFn: async ({ signal }) =>
    (await apiRequest<Stats>('/api/v1/identity/users/' + id + '/stats?from=' + range.from + '&to=' + range.to, { signal })).data })
  return (
    <div className="vc-modify">
      <div className="vc-card"><div className="vc-card-head"><h2>User stats: <b>{id}</b> <span className="vc-sub">· {name}</span></h2>
        <Range from={range.from} to={range.to} onChange={(from, to) => setRange({ from, to })} /></div></div>
      {stats.isPending ? <Skeleton label="Loading stats" /> : stats.isError ? <ErrorState message="Stats could not be loaded." retry={() => void stats.refetch()} /> : (
        <>
          <div className="vc-card"><div className="vc-card-head"><h2>Agent talk time and status</h2></div>
            <table className="vc-table"><thead><tr><th>Status</th><th>Count</th><th>Hours:MM:SS</th></tr></thead><tbody>
              {stats.data.statuses.map((s) => <tr key={s.status}><td className="vc-code">{s.status}</td><td>{s.calls}</td><td>{hms(s.seconds)}</td></tr>)}
              <tr><td><b>TOTAL CALLS</b></td><td><b>{stats.data.total.calls}</b></td><td><b>{hms(stats.data.total.seconds)}</b></td></tr>
            </tbody></table></div>
          <div className="vc-card"><div className="vc-card-head"><h2>Agent login and logout time</h2></div>
            {stats.data.sessions.length === 0 ? <p className="vc-muted">No sign-ins in this period.</p> : (
              <table className="vc-table"><thead><tr><th>Event</th><th>Date</th></tr></thead><tbody>
                {stats.data.sessions.map((s, i) => <tr key={i}><td>{s.event}</td><td>{when(s.at)}</td></tr>)}</tbody></table>)}</div>
          <div className="vc-card"><div className="vc-card-head"><h2>Calls for this time period</h2></div>
            {stats.data.calls.length === 0 ? <EmptyState title="No calls in this period" /> : (
              <div className="vc-scroll"><table className="vc-table"><thead><tr><th>#</th><th>Date/time</th><th>Length</th><th>Status</th><th>Phone</th><th>Direction</th></tr></thead><tbody>
                {stats.data.calls.map((c, i) => <tr key={i}><td>{i + 1}</td><td>{when(c.started_at)}</td><td>{hms(c.seconds)}</td><td className="vc-code">{c.status}</td><td>{c.number}</td><td>{c.direction}</td></tr>)}
              </tbody></table></div>)}</div>
        </>
      )}
    </div>
  )
}

type Status = { active: boolean; signed_in: boolean; last_seen: string | null; last_sign_in: string | null; last_sign_out: string | null
  workspaces: { organization_id: number; name: string; paused: boolean; pause_code: string | null; call_state: string | null }[] }

/** VICIdial User Status: whether the account is signed in now and what it is doing in each workspace. */
export function UserStatus({ id, name }: { id: number; name: string }) {
  const status = useQuery({ queryKey: ['identity', 'user-status', id], refetchInterval: 15000,
    queryFn: async ({ signal }) => (await apiRequest<Status>('/api/v1/identity/users/' + id + '/status', { signal })).data })
  if (status.isPending) return <Skeleton label="Loading status" />
  if (status.isError) return <ErrorState message="Status could not be loaded." retry={() => void status.refetch()} />
  const s = status.data
  return (
    <div className="vc-modify">
      <div className="vc-card"><div className="vc-card-head"><h2>User status: <b>{id}</b> <span className="vc-sub">· {name}</span></h2></div>
        <div className="vc-grid">
          <div className="vc-row"><span className="vc-label">Signed in now</span><span><span className={'vc-yn ' + (s.signed_in ? 'y' : 'n')}>{s.signed_in ? 'Y' : 'N'}</span></span></div>
          <div className="vc-row"><span className="vc-label">Account active</span><span>{s.active ? 'Y' : 'N'}</span></div>
          <div className="vc-row"><span className="vc-label">Last seen</span><span>{when(s.last_seen)}</span></div>
          <div className="vc-row"><span className="vc-label">Last sign-in</span><span>{when(s.last_sign_in)}</span></div>
          <div className="vc-row"><span className="vc-label">Last sign-out</span><span>{when(s.last_sign_out)}</span></div>
        </div></div>
      <div className="vc-card"><div className="vc-card-head"><h2>Workspaces</h2></div>
        {s.workspaces.length === 0 ? <p className="vc-muted">Not a member of any workspace you can see.</p> : (
          <table className="vc-table"><thead><tr><th>Workspace</th><th>State</th><th>Pause code</th></tr></thead><tbody>
            {s.workspaces.map((w) => <tr key={w.organization_id}><td>{w.name}</td>
              <td>{w.call_state ? w.call_state.toUpperCase() : w.paused ? 'PAUSED' : s.signed_in ? 'READY' : 'LOGGED OUT'}</td><td>{w.pause_code ?? '—'}</td></tr>)}
          </tbody></table>)}</div>
    </div>
  )
}

type Sheet = { days: { date: string; first_sign_in: string | null; last_activity: string | null; sign_ins: number; logged_in_seconds: number; calls: number; talk_seconds: number }[] }

/** VICIdial Agent Time Sheet: first sign-in, last activity and time signed in, day by day. */
export function TimeSheet({ id, name }: { id: number; name: string }) {
  const [range, setRange] = useState({ from: today(), to: today() })
  const sheet = useQuery({ queryKey: ['identity', 'user-time-sheet', id, range], queryFn: async ({ signal }) =>
    (await apiRequest<Sheet>('/api/v1/identity/users/' + id + '/time-sheet?from=' + range.from + '&to=' + range.to, { signal })).data })
  return (
    <div className="vc-modify">
      <div className="vc-card"><div className="vc-card-head"><h2>Agent time sheet: <b>{id}</b> <span className="vc-sub">· {name}</span></h2>
        <Range from={range.from} to={range.to} onChange={(from, to) => setRange({ from, to })} /></div>
        {sheet.isPending ? <Skeleton label="Loading time sheet" /> : sheet.isError ? <ErrorState message="The time sheet could not be loaded." retry={() => void sheet.refetch()} /> : (
          <div className="vc-scroll"><table className="vc-table"><thead><tr><th>Date</th><th>First login</th><th>Last log activity</th><th>Logins</th><th>Total logged-in time</th><th>Calls</th><th>Talk time</th></tr></thead><tbody>
            {sheet.data.days.map((d) => <tr key={d.date}><td>{d.date}</td><td>{when(d.first_sign_in)}</td><td>{when(d.last_activity)}</td><td>{d.sign_ins}</td>
              <td>{hms(d.logged_in_seconds)}</td><td>{d.calls}</td><td>{hms(d.talk_seconds)}</td></tr>)}
            <tr><td><b>TOTAL</b></td><td /><td /><td><b>{sheet.data.days.reduce((n, d) => n + d.sign_ins, 0)}</b></td>
              <td><b>{hms(sheet.data.days.reduce((n, d) => n + d.logged_in_seconds, 0))}</b></td><td><b>{sheet.data.days.reduce((n, d) => n + d.calls, 0)}</b></td>
              <td><b>{hms(sheet.data.days.reduce((n, d) => n + d.talk_seconds, 0))}</b></td></tr>
          </tbody></table></div>)}
      </div>
    </div>
  )
}
