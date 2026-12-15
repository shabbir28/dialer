import { useMemo, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Download, Play } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, EmptyState, ErrorState, Skeleton } from '../../ui'
import { readDirectory } from '../organizations/directory'
import { downloadInventory } from '../inventory-csv'
import { todayIn } from './ReportLayout'
import { usePaging } from '../../usePaging'
import './vicidial-reports.css'

type Column = { key: string; label: string; type: 'text' | 'number' | 'datetime' }
type Section = { title: string; columns: Column[]; rows: Record<string, string | number | null>[]; totals: Record<string, string | number | null> | null }
type Result = { report: string; title: string; notes: string[]; window: { from: string; to: string; timezone: string }; sections: Section[] }

// The Reports menu of VICIdial, in its own order. "live" entries open the screen of this app that does the same job.
const MENU: { group: string; items: { key: string; label: string; help: string; live?: string }[] }[] = [
  { group: 'Live', items: [
    { key: 'live-main', label: 'Real-Time Main Report', help: 'Agents on the phone, paused or waiting right now.', live: '/monitoring' },
  ] },
  { group: 'Call Reports', items: [
    { key: 'inbound-calling', label: 'Inbound Report', help: 'Inbound calls by status, length and hour.' },
    { key: 'outbound-calling', label: 'Outbound Calling Report', help: 'Outbound calls by status, length and hour.' },
  ] },
  { group: 'Agent Reports', items: [
    { key: 'agent-time', label: 'Agent Time Detail', help: 'Logins, time signed in, calls and talk time per agent.' },
    { key: 'agent-status', label: 'Agent Status Detail', help: 'Calls per agent split by the status they were saved with.' },
    { key: 'agent-performance', label: 'Agent Performance Detail', help: 'Calls, answered calls, talk time and transfers per agent.' },
    { key: 'agent-daily', label: 'Single Agent Daily', help: 'Day by day totals for each selected agent.' },
  ] },
  { group: 'User Reports', items: [
    { key: 'user-login', label: 'User Group Login Report', help: 'Every login and logout with the session length.' },
    { key: 'time-sheet', label: 'User Time Sheet', help: 'First sign-in, last sign-out and time signed in per agent and day.' },
  ] },
  { group: 'Exports', items: [
    { key: 'export-calls', label: 'Export Calls Report', help: 'Every call in the period, ready to download as CSV.' },
    { key: 'lists-overview', label: 'Lists Pass Report', help: 'Lead lists and how many leads each holds.' },
  ] },
]

function ReportSection({ section: s, onCsv }: { section: Section; onCsv: (s: Section) => void }) {
  const paged = usePaging(s.rows, 25, 'rows')
  return (
    <div className="vr-section">
      <div className="vr-section-head"><h3>{s.title}</h3>
        {s.rows.length > 0 && <Button onClick={() => onCsv(s)}><Download size={14} aria-hidden="true" /> CSV</Button>}</div>
      <div className="vr-scroll"><table>
        <thead><tr>{s.columns.map((c) => <th key={c.key} className={c.type === 'number' ? 'num' : ''}>{c.label}</th>)}</tr></thead>
        <tbody>
          {s.rows.length === 0 && <tr><td colSpan={s.columns.length} className="vr-empty">No records in this period</td></tr>}
          {paged.rows.map((r, i) => <tr key={i}>{s.columns.map((c) => <td key={c.key} className={c.type === 'number' ? 'num' : ''}>{String(r[c.key] ?? '')}</td>)}</tr>)}
        </tbody>
        {s.totals && s.rows.length > 0 && <tfoot><tr>{s.columns.map((c) => <td key={c.key} className={c.type === 'number' ? 'num' : ''}>{String(s.totals?.[c.key] ?? '')}</td>)}</tr></tfoot>}
      </table></div>
      {paged.pager}
    </div>
  )
}

const zone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'

export function VicidialReports() {
  const { orgId } = useWorkspace()
  const base = '/api/v1/organizations/' + orgId
  const tz = zone()
  const [report, setReport] = useState('outbound-calling')
  const [from, setFrom] = useState(todayIn(tz))
  const [to, setTo] = useState(todayIn(tz))
  const [campaigns, setCampaigns] = useState<string[]>([])
  const [agents, setAgents] = useState<string[]>([])
  const [groups, setGroups] = useState<string[]>([])
  // The reports the member's user group allows (null: all of them).
  const allowedQuery = useQuery({ queryKey: ['vr-allowed', orgId], queryFn: async ({ signal }) => (await apiRequest<{ allowed: string[] | null }>(base + '/reports/vicidial', { signal })).data.allowed })
  const allowed = allowedQuery.data ?? null
  const menu = useMemo(() => MENU.map((g) => ({ ...g, items: g.items.filter((i) => i.live || allowed === null || allowed.includes(i.key)) })).filter((g) => g.items.length > 0), [allowed])
  const visible = menu.flatMap((g) => g.items)
  const item = visible.find((i) => i.key === report) ?? visible.find((i) => !i.live)

  const campaignList = useQuery({ queryKey: ['vr-campaigns', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/campaigns', signal) })
  const agentList = useQuery({ queryKey: ['vr-members', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/memberships', signal) })
  const groupList = useQuery({ queryKey: ['vr-groups', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/teams', signal) })
  const run = useMutation({
    mutationFn: async () => (await apiRequest<Result>(base + '/reports/vicidial/' + item!.key, { method: 'POST', body: JSON.stringify({
      from, to, timezone: tz, ...(campaigns.length ? { campaign_ids: campaigns.map(Number) } : {}), ...(agents.length ? { user_ids: agents.map(Number) } : {}), ...(groups.length ? { team_ids: groups.map(Number) } : {}) }) })).data,
  })
  const pick = (set: (v: string[]) => void) => (e: React.ChangeEvent<HTMLSelectElement>) => set(Array.from(e.target.selectedOptions, (o) => o.value).filter(Boolean))
  const csv = (s: Section) => downloadInventory((run.data?.title ?? 'report') + ' - ' + s.title, [s.columns.map((c) => c.label), ...s.rows.map((r) => s.columns.map((c) => r[c.key] ?? '')), ...(s.totals ? [s.columns.map((c) => s.totals?.[c.key] ?? '')] : [])])

  if (!item) return <EmptyState title="No reports are allowed for your user group" />
  return (
    <div className="vr">
      <nav className="vr-menu" aria-label="Reports">
        {menu.map((g) => (
          <div key={g.group}>
            <h3>{g.group}</h3>
            {g.items.map((i) => i.live
              ? <a key={i.key} href={i.live}>{i.label}</a>
              : <button key={i.key} type="button" className={i.key === report ? 'on' : ''} onClick={() => { setReport(i.key); run.reset() }}>{i.label}</button>)}
          </div>
        ))}
      </nav>
      <section className="vr-main">
        <header className="vr-head"><h2>{item.label}</h2>
          <p className="vr-help">{item.help}</p></header>
        <form className="vr-form" onSubmit={(e) => { e.preventDefault(); run.mutate() }}>
          <label>From date<input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} required /></label>
          <label>To date<input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} required /></label>
          {!['lists-overview', 'list-statuses', 'called-counts', 'campaign-statuses', 'lead-source'].includes(report) && <>
            <label>Campaigns
              <select aria-label="Campaigns" value={campaigns[0] ?? ''} onChange={(e) => setCampaigns(e.target.value ? [e.target.value] : [])}>
                <option value="">All campaigns</option>
                {campaignList.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select></label>
            <label>User Groups
              <select aria-label="User Groups" value={groups[0] ?? ''} onChange={(e) => setGroups(e.target.value ? [e.target.value] : [])}>
                <option value="">All user groups</option>
                {groupList.data?.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
              </select></label>
            <label>Users
              <select aria-label="Users" value={agents[0] ?? ''} onChange={(e) => setAgents(e.target.value ? [e.target.value] : [])}>
                <option value="">All users</option>
                {agentList.data?.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select></label>
          </>}
          <div className="vr-submit"><Button type="submit" variant="primary" disabled={run.isPending}><Play size={14} aria-hidden="true" /> SUBMIT</Button></div>
        </form>
        {run.isPending && <Skeleton />}
        {run.isError && <ErrorState message={run.error.message} retry={() => run.mutate()} />}
        {run.data && <>
          <p className="vr-window">{run.data.title} · {from} to {to} · {run.data.window.timezone}</p>
          {run.data.notes.map((n) => <p key={n} className="vr-note">{n}</p>)}
          {run.data.sections.length === 0 && <EmptyState title="No data for these filters" />}
          {run.data.sections.map((s) => <ReportSection key={s.title} section={s} onCsv={csv} />)}
        </>}
      </section>
    </div>
  )
}
