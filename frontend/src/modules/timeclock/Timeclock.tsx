import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import '../scripts/scripts.css'

interface State { status: 'in' | 'out'; since: string | null; seconds_today: number }
interface UserRow { user_id: number; name: string; user_group: string | null; clock_ins: number; seconds: number }
interface StatusRow { user_id: number; name: string; user_group: string | null; status: 'in' | 'out'; since: string | null }
interface DetailRow { event: string; at: string; ip: string | null }

const hours = (seconds: number) => Math.floor(seconds / 3600) + ':' + String(Math.floor((seconds % 3600) / 60)).padStart(2, '0')
// Local calendar dates: the report window is read in the browser's own time zone.
const day = (offset = 0) => {
  const d = new Date(Date.now() + offset * 86400000)
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
}

/** VICIdial's Timeclock: clock in and out, and (with the agents permission) the three timeclock reports. */
export function Timeclock({ orgId, canReport }: { orgId: number; canReport: boolean }) {
  const cache = useQueryClient()
  const root = '/api/v1/organizations/' + orgId + '/timeclock'
  const state = useQuery({ queryKey: ['timeclock', orgId], queryFn: ({ signal }) => apiRequest<State>(root, { signal }).then((r) => r.data) })
  const punch = useMutation({
    mutationFn: (action: 'in' | 'out') => apiRequest<State>(root, { method: 'POST', body: JSON.stringify({ action }) }),
    onSettled: () => void cache.invalidateQueries({ queryKey: ['timeclock', orgId] }),
  })
  if (state.isPending) return <Skeleton />
  if (state.isError) return <ErrorState message={state.error.message} retry={() => void state.refetch()} />
  const clockedIn = state.data.status === 'in'
  return (
    <div className="sc-page">
      <section className="sc-form">
        <h2>Timeclock</h2>
        <p>{clockedIn ? 'You are clocked in' + (state.data.since ? ' since ' + new Date(state.data.since).toLocaleString() : '') + '.' : 'You are clocked out.'} Today: {hours(state.data.seconds_today)} hours.</p>
        {punch.isError && <p role="alert">{punch.error.message}</p>}
        <Button disabled={punch.isPending} onClick={() => punch.mutate(clockedIn ? 'out' : 'in')}>{clockedIn ? 'Clock out' : 'Clock in'}</Button>
      </section>
      {canReport && <Reports root={root} />}
    </div>
  )
}

function Reports({ root }: { root: string }) {
  const [view, setView] = useState<'users' | 'status' | 'detail'>('users')
  const [from, setFrom] = useState(day(-6))
  const [to, setTo] = useState(day())
  const [userId, setUserId] = useState('')
  const query = useQuery({
    queryKey: ['timeclock-report', root, view, from, to, userId],
    enabled: view !== 'detail' || userId !== '',
    queryFn: ({ signal }) => apiRequest<{ rows?: Array<UserRow & StatusRow>; events?: DetailRow[]; total_seconds?: number }>(
      root + '/report?view=' + view + '&from=' + from + '&to=' + to + (view === 'detail' ? '&user_id=' + userId : '') + '&timezone=' + encodeURIComponent(Intl.DateTimeFormat().resolvedOptions().timeZone), { signal }).then((r) => r.data),
  })
  const rows = query.data?.rows ?? []
  return (
    <section className="sc-form">
      <h2>Timeclock reports</h2>
      <label><span>Report</span>
        <select value={view} onChange={(e) => setView(e.target.value as typeof view)}>
          <option value="users">User Timeclock Report (hours per user)</option>
          <option value="status">User Group Timeclock Status (who is clocked in)</option>
          <option value="detail">User Timeclock Detail (every event of one user)</option>
        </select></label>
      {view !== 'status' && <><label><span>From</span><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label><span>To</span><input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label></>}
      {view === 'detail' && <label><span>User ID</span><input inputMode="numeric" value={userId} onChange={(e) => setUserId(e.target.value.replace(/\D/g, ''))} /></label>}
      {query.isError && <p role="alert">{query.error.message}</p>}
      {view === 'users' && <table className="sc-table"><thead><tr><th>User</th><th>User group</th><th>Clock ins</th><th>Hours</th></tr></thead><tbody>
        {rows.map((r) => <tr key={r.user_id}><td>{r.name}</td><td>{r.user_group ?? ''}</td><td>{r.clock_ins}</td><td>{hours(r.seconds)}</td></tr>)}
        <tr><th colSpan={3}>Total</th><th>{hours(query.data?.total_seconds ?? 0)}</th></tr></tbody></table>}
      {view === 'status' && <table className="sc-table"><thead><tr><th>User</th><th>User group</th><th>Status</th><th>Since</th></tr></thead><tbody>
        {rows.map((r) => <tr key={r.user_id}><td>{r.name}</td><td>{r.user_group ?? ''}</td><td>{r.status === 'in' ? 'Clocked in' : 'Clocked out'}</td><td>{r.since ? new Date(r.since).toLocaleString() : ''}</td></tr>)}</tbody></table>}
      {view === 'detail' && <table className="sc-table"><thead><tr><th>Event</th><th>Time</th><th>IP</th></tr></thead><tbody>
        {(query.data?.events ?? []).map((e, i) => <tr key={i}><td>{e.event === 'login' ? 'Clock in' : 'Clock out'}</td><td>{new Date(e.at).toLocaleString()}</td><td>{e.ip ?? ''}</td></tr>)}</tbody></table>}
    </section>
  )
}
