import { useEffect, useState } from 'react'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import {
  AlertTriangle, ArrowDown, ArrowDownLeft, ArrowUp, ArrowUpRight, BarChart3, CheckCheck, Clock3, Headphones,
  Info, Phone, PhoneIncoming, PhoneOff, Users,
} from 'lucide-react'
import { apiRequest } from './workspace-api'
import { loadLocalProbes } from './local-api'
import { useWorkspace } from './workspace-context'
import { EmptyState, ErrorState, PageHeader, Skeleton } from './ui'
import { useMonitoringStream, type StreamState } from './modules/monitoring/useMonitoringStream'
import type { LiveReport } from './modules/monitoring/types'
import './dashboard-live.css'

export interface OrganizationOverview {
  organization: { id: number; name: string }
  retention_reviews_due: number | null
  observed_at: string
  metrics: {
    calls_today: number | null
    calls_this_month: number | null
    average_talk_seconds: number | null
    agents: number | null
  }
  call_history: { day: string; count: number }[] | null
  timezone: string
}

export type DashboardRange = 'today' | 'yesterday' | '7d' | '30d' | 'month' | 'custom'

export interface DashboardKpis {
  observed_at: string
  timezone: string
  scope: { campaign_id: number | null; label: string }
  window: { range: DashboardRange; from: string; to: string; label: string }
  campaigns: { id: number; name: string; parent_id: number | null }[]
  live: null | {
    active_calls: number; ringing: number; waiting: number; connected: number
    agents: { total: number; ready: number; on_call: number; wrap_up: number; paused: number }
  }
  totals: null | {
    calls: number; answered: number; previous_calls: number; change_percent: number | null; answer_rate: number | null
    dialer_calls: number; manual_calls: number; inbound_calls: number; inbound_missed: number; drop_rate: number | null
    talk_calls: number; avg_talk_seconds: number | null
  }
}

const rangeChoices: { value: DashboardRange; label: string }[] = [
  { value: 'today', label: 'Today' }, { value: 'yesterday', label: 'Yesterday' }, { value: '7d', label: 'Last 7 days' },
  { value: '30d', label: 'Last 30 days' }, { value: 'month', label: 'This month' }, { value: 'custom', label: 'Custom range' },
]
const isoDay = (d: Date) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
const shortDay = (iso: string) => new Date(iso + 'T00:00:00').toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' })
const FILTER_KEY = 'dashboard-filters'

interface Filters { campaign: string; range: DashboardRange; from: string; to: string }

function loadFilters(): Filters {
  const today = isoDay(new Date())
  const fallback: Filters = { campaign: '', range: 'today', from: today, to: today }
  try {
    const saved = JSON.parse(localStorage.getItem(FILTER_KEY) ?? 'null') as Partial<Filters> | null
    if (!saved) return fallback
    return {
      campaign: /^\d+$/.test(saved.campaign ?? '') ? saved.campaign! : '',
      range: rangeChoices.some((c) => c.value === saved.range) ? saved.range! : 'today',
      from: /^\d{4}-\d{2}-\d{2}$/.test(saved.from ?? '') ? saved.from! : today,
      to: /^\d{4}-\d{2}-\d{2}$/.test(saved.to ?? '') ? saved.to! : today,
    }
  } catch { return fallback }
}

/** Used while the WebSocket is down and the timed refresh is off. */
const FALLBACK_MS = 30000
/** How often the dashboard reloads by itself, whatever the live stream does (the stream does not report every change). */
const REFRESH_KEY = 'dashboard.refresh'
const refreshChoices = [
  { value: 0, label: 'Off' },
  { value: 10000, label: 'Every 10 sec' },
  { value: 15000, label: 'Every 15 sec' },
  { value: 30000, label: 'Every 30 sec' },
  { value: 60000, label: 'Every 1 min' },
  { value: 300000, label: 'Every 5 min' },
] as const
const DEFAULT_REFRESH = 15000
function loadRefresh(): number {
  try {
    const saved = Number(localStorage.getItem(REFRESH_KEY))
    return refreshChoices.some((c) => c.value === saved) && localStorage.getItem(REFRESH_KEY) !== null ? saved : DEFAULT_REFRESH
  } catch { return DEFAULT_REFRESH }
}
const refreshText = (ms: number) => (ms >= 60000 ? ms / 60000 + ' min' : ms / 1000 + ' sec')
const pct = (n: number, d: number) => (d > 0 ? Math.round((n / d) * 1000) / 10 : null)
const fmtPct = (v: number | null) => (v === null ? '—' : v.toFixed(1) + '%')
const clock = (s: number) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0')
const hhmm = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false })
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]!.toUpperCase()).join('')

/* ---------- KPI cards ---------- */

type Tone = 'blue' | 'sky' | 'yellow' | 'green' | 'red' | 'violet'

function StatCard(props: {
  label: string; value: string; icon: React.ReactNode; tone: Tone; note: string
  delta?: { text: string; dir: 'up' | 'down' | 'none'; good: boolean }; alert?: boolean
}) {
  return (
    <div className="stat-card" data-alert={props.alert || undefined}>
      <div className="stat-top">
        <div className="stat-text">
          <span className="stat-label">{props.label}</span>
          <strong className="stat-value">{props.value}</strong>
        </div>
        <span className="stat-icon" data-tone={props.alert ? 'red' : props.tone} aria-hidden="true">{props.icon}</span>
      </div>
      <div className="stat-foot" title={props.note}>
        {props.delta && (
          <span className="delta" data-good={props.delta.good}>
            {props.delta.dir === 'down' ? <ArrowDown size={13} /> : props.delta.dir === 'up' ? <ArrowUp size={13} /> : null}
            {props.delta.text}
          </span>
        )}
        <span className="delta-note">{props.note}</span>
      </div>
    </div>
  )
}

/* ---------- Panels ---------- */

function Panel(props: { title: string; action?: React.ReactNode; legend?: React.ReactNode; className?: string; children: React.ReactNode }) {
  return (
    <section className={'rd-panel ' + (props.className ?? '')}>
      <header>
        <h2>{props.title}</h2>
        {props.legend}
        {props.action}
      </header>
      {props.children}
    </section>
  )
}

type Sample = LiveReport['samples'][number]

function ChartTip({ active, payload, label }: { active?: boolean; payload?: { dataKey: string; value: number; color: string; name: string }[]; label?: string }) {
  if (!active || !payload?.length) return null
  return (
    <div className="chart-tip">
      <strong>{label}</strong>
      {payload.map((p) => <div key={p.dataKey}><i style={{ background: p.color }} />{p.name}<b>{p.value}</b></div>)}
    </div>
  )
}

const series = [
  { key: 'channels', name: 'Lines in use', color: 'var(--chart-a)' },
  { key: 'attempts', name: 'Attempts', color: 'var(--chart-b)' },
  { key: 'answered', name: 'Answered', color: 'var(--chart-c)' },
] as const

function ChartLegend() {
  return <div className="chart-legend">{series.map((s) => <span key={s.key}><i style={{ background: s.color }} />{s.name}</span>)}</div>
}

function ActivityChart({ samples }: { samples: Sample[] }) {
  const data = samples.map((s) => ({ time: hhmm(s.at), channels: s.channels, attempts: s.attempts, answered: s.answered }))
  if (data.length < 2) return <EmptyState title="Waiting for live samples">The chart fills in as calls are observed.</EmptyState>
  const peak = Math.max(...samples.map((s) => s.channels))
  const attempts = samples.reduce((n, s) => n + s.attempts, 0)
  const answered = samples.reduce((n, s) => n + s.answered, 0)
  return (
    <div className="activity">
      <div className="activity-stats">
        <div><span><i style={{ background: 'var(--chart-a)' }} />Peak lines in use</span><strong>{peak}</strong></div>
        <div><span><i style={{ background: 'var(--chart-b)' }} />Attempts</span><strong>{attempts}</strong></div>
        <div><span><i style={{ background: 'var(--chart-c)' }} />Answered</span><strong>{answered}<small>{fmtPct(pct(answered, attempts))}</small></strong></div>
      </div>
      <div className="activity-chart" role="img" aria-label="Live call activity over time">
        <ResponsiveContainer width="100%" height={230}>
          <AreaChart data={data} margin={{ top: 8, right: 6, left: -18, bottom: 0 }}>
            <defs>
              {series.map((s) => (
                <linearGradient key={s.key} id={'grad-' + s.key} x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stopColor={s.color} stopOpacity={0.28} />
                  <stop offset="100%" stopColor={s.color} stopOpacity={0} />
                </linearGradient>
              ))}
            </defs>
            <CartesianGrid vertical={false} stroke="var(--line)" strokeDasharray="4 4" />
            <XAxis dataKey="time" tickLine={false} axisLine={false} tickMargin={10} minTickGap={24} tick={{ fill: 'var(--quiet)', fontSize: 12 }} />
            <YAxis allowDecimals={false} tickLine={false} axisLine={false} width={40} tick={{ fill: 'var(--quiet)', fontSize: 12 }} />
            <Tooltip content={<ChartTip />} cursor={{ stroke: 'var(--control-line)', strokeDasharray: '4 4' }} />
            {series.map((s) => (
              <Area key={s.key} type="monotone" dataKey={s.key} name={s.name} stroke={s.color} strokeWidth={2.2}
                fill={`url(#grad-${s.key})`} dot={false} activeDot={{ r: 4, strokeWidth: 2, stroke: 'var(--surface)' }} isAnimationActive={false} />
            ))}
          </AreaChart>
        </ResponsiveContainer>
      </div>
    </div>
  )
}

type AgentCounts = NonNullable<DashboardKpis['live']>['agents']

function AgentChart({ agents }: { agents: AgentCounts }) {
  const counts = [
    { state: 'Ready', color: 'var(--good)', value: agents.ready },
    { state: 'On call', color: 'var(--chart-a)', value: agents.on_call },
    { state: 'Wrap-up', color: 'var(--chart-b)', value: agents.wrap_up },
    { state: 'Paused', color: 'var(--chart-c)', value: agents.paused },
  ]
  if (!agents.total) return <EmptyState title="No agents signed in">Agents appear here once they sign in to a campaign.</EmptyState>
  const shown = counts.filter((c) => c.value)
  return (
    <div className="agent-chart">
      <div className="agent-donut" role="img" aria-label={shown.map((c) => `${c.value} ${c.state}`).join(', ')}>
        <ResponsiveContainer width="100%" height="100%">
          <PieChart>
            <Pie data={shown} dataKey="value" nameKey="state" innerRadius="70%" outerRadius="100%" paddingAngle={shown.length > 1 ? 3 : 0}
              cornerRadius={4} stroke="none" startAngle={90} endAngle={-270} isAnimationActive={false}>
              {shown.map((c) => <Cell key={c.state} fill={c.color} />)}
            </Pie>
          </PieChart>
        </ResponsiveContainer>
        <div className="agent-donut-label"><strong>{agents.total}</strong><small>signed in</small></div>
      </div>
      <ul className="agent-bars">
        {counts.map((c) => (
          <li key={c.state} data-empty={c.value === 0 || undefined}>
            <div><span><i style={{ background: c.color }} />{c.state}</span><b>{c.value}</b></div>
            <div className="agent-bar"><span style={{ width: (c.value / agents.total) * 100 + '%', background: c.color }} /></div>
          </li>
        ))}
      </ul>
    </div>
  )
}

const callPill: Record<string, string> = { Connected: 'good', Waiting: 'warn', Dialing: 'info', Ended: 'muted' }
const hangupLabel: Record<string, string> = { agent: 'Agent', customer: 'Customer', system: 'System' }
const hangupTone: Record<string, string> = { agent: 'info', customer: 'warn', system: 'muted' }

type Row = {
  key: string; direction: string; state: string; agent: string | null; campaign: string | null
  customer: string | null; hungUpBy: string | null; seconds: number; live: boolean
}

/** Calls in progress first, then calls that ended in the last 15 minutes with the party that hung up. */
function CallsTable({ calls, recent, snapshotAt }: { calls: LiveReport['calls']; recent: LiveReport['recent_calls']; snapshotAt: number }) {
  const [now, setNow] = useState(Date.now)
  useEffect(() => {
    if (!calls.length) return
    const timer = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(timer)
  }, [calls.length])
  const elapsed = Math.max(0, Math.floor((now - snapshotAt) / 1000))
  const rows: Row[] = [
    ...[...calls].sort((a, b) => b.seconds - a.seconds).map((c) => ({
      key: 'live-' + c.id, direction: c.direction, state: c.state, agent: c.agent, campaign: c.campaign,
      customer: c.customer_number, hungUpBy: null, seconds: c.seconds + elapsed, live: true,
    })),
    ...recent.map((c) => ({
      key: 'ended-' + c.id, direction: c.direction, state: 'Ended', agent: c.agent, campaign: c.campaign,
      customer: c.customer_number, hungUpBy: c.hung_up_by, seconds: c.seconds, live: false,
    })),
  ].slice(0, 10)
  if (!rows.length) return <div className="calls-empty"><EmptyState title="No calls in the last 15 minutes">Calls appear here while they ring, connect or wait, and stay for 15 minutes after they end.</EmptyState></div>
  return (
    <div className="calls-scroll">
      <table className="calls-table">
        <thead><tr><th>Customer number</th><th>Agent name</th><th>Campaign</th><th>Direction</th><th>Status</th><th>Duration</th><th>Hung up by</th></tr></thead>
        <tbody>
          {rows.map((c) => (
            <tr key={c.key} data-ended={!c.live || undefined}>
              <td className="strong mono-num">{c.customer ?? <span className="muted">—</span>}</td>
              <td>{c.agent ? <span className="who"><span className="who-avatar">{initials(c.agent)}</span>{c.agent}</span> : <span className="muted">Not reported</span>}</td>
              <td>{c.campaign ?? <span className="muted">—</span>}</td>
              <td><span className="dir" data-dir={c.direction}>{c.direction === 'inbound' ? <ArrowDownLeft size={14} /> : <ArrowUpRight size={14} />}{c.direction}</span></td>
              <td><span className="pill" data-state={callPill[c.state] ?? 'muted'}>{c.state}</span></td>
              <td className="strong">{clock(c.seconds)}</td>
              <td>{c.live ? <span className="muted">In progress</span>
                : c.hungUpBy ? <span className="pill" data-state={hangupTone[c.hungUpBy] ?? 'muted'}>{hangupLabel[c.hungUpBy] ?? c.hungUpBy}</span>
                : <span className="muted">Not reported</span>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

/* ---------- Page ---------- */

export function LiveDashboard() {
  const { orgId, directoryState, refreshOrganizations, session } = useWorkspace()
  const can = (p: string) => !!session?.permissions.includes(p)
  const canMonitor = !!orgId && can('monitoring.read')
  const base = '/api/v1/organizations/' + orgId
  const cache = useQueryClient()
  const overviewKey = ['org', orgId, 'overview'] as const
  const [filters, setFilters] = useState<Filters>(loadFilters)
  const setFilter = (patch: Partial<Filters>) => setFilters((current) => {
    const next = { ...current, ...patch }
    try { localStorage.setItem(FILTER_KEY, JSON.stringify(next)) } catch { /* private mode: the choice just is not remembered */ }
    return next
  })
  const customReady = filters.range !== 'custom' || (filters.from !== '' && filters.to !== '' && filters.from <= filters.to)
  const kpiParams = new URLSearchParams({ range: filters.range })
  if (filters.campaign) kpiParams.set('campaign_id', filters.campaign)
  if (filters.range === 'custom') { kpiParams.set('from', filters.from); kpiParams.set('to', filters.to) }
  const liveKey = ['dashboard-live', session?.id, orgId] as const
  // Server push: the socket says something changed, then only the affected data is fetched again.
  const stream: StreamState = useMonitoringStream(() => {
    void cache.invalidateQueries({ queryKey: liveKey, exact: true })
    void cache.invalidateQueries({ queryKey: overviewKey, exact: true })
    void cache.invalidateQueries({ queryKey: ['org', orgId, 'dashboard-kpis'] })
  }, { enabled: canMonitor })
  const socketLive = stream === 'live'
  const [refreshMs, setRefreshMs] = useState<number>(loadRefresh)
  const chooseRefresh = (ms: number) => {
    setRefreshMs(ms)
    try { localStorage.setItem(REFRESH_KEY, String(ms)) } catch { /* private mode: the choice just is not remembered */ }
  }
  // The chosen timed refresh always runs; with it Off, the live stream alone, or every 30 seconds while the stream is down.
  const every: number | false = refreshMs > 0 ? refreshMs : socketLive ? false : FALLBACK_MS
  const overview = useQuery({
    queryKey: overviewKey,
    enabled: orgId !== null,
    refetchInterval: canMonitor ? every : false,
    queryFn: ({ signal }) => apiRequest<OrganizationOverview>(base + '/overview', { signal }),
  })
  const kpiQuery = useQuery<DashboardKpis>({
    queryKey: ['org', orgId, 'dashboard-kpis', kpiParams.toString()],
    enabled: orgId !== null && customReady,
    placeholderData: keepPreviousData,
    refetchInterval: every,
    queryFn: ({ signal }) => apiRequest<DashboardKpis>(base + '/dashboard/kpis?' + kpiParams.toString(), { signal }).then((r) => r.data),
  })
  const live = useQuery({
    queryKey: liveKey,
    enabled: canMonitor,
    refetchInterval: every,
    queryFn: ({ signal }) => apiRequest<LiveReport>(base + '/monitoring/report?source=workspace', { signal }).then((r) => r.data),
  })
  const probes = useQuery({ queryKey: ['foundation', 'dashboard-probes'], queryFn: ({ signal }) => loadLocalProbes(signal), staleTime: 60000 })

  const o = overview.data?.data
  const r = live.data
  const healthy = (p?: { status?: number } | { problem: string }) => !!p && !('problem' in p) && p.status === 200
  const api = healthy(probes.data?.health), deps = healthy(probes.data?.readiness)

  const k = kpiQuery.data
  const t = k?.totals ?? null
  const lv = k?.live ?? null
  const kpiNote = kpiQuery.isError ? 'Numbers could not be loaded' : !customReady ? 'Pick a valid date range' : 'Loading…'
  const samples = r?.samples ?? []
  const prevCh = samples.at(-2)?.channels, lastCh = samples.at(-1)?.channels
  const chDelta = prevCh !== undefined && lastCh !== undefined ? lastCh - prevCh : null
  const dropRate = t?.drop_rate ?? null
  const scopeText = k ? `${k.scope.label} · ${k.window.label}${k.window.range === 'today' ? '' : ' (' + (k.window.from === k.window.to ? shortDay(k.window.from) : shortDay(k.window.from) + ' – ' + shortDay(k.window.to)) + ')'}` : ''

  const showFilters = !!orgId && !!o && !overview.isError && !overview.isLoading && directoryState !== 'error'

  return (
    <div className="dash">
      <PageHeader title="Dashboard" description={o ? o.organization.name + ' · ' + o.timezone : undefined}>
        {showFilters && (
          <div className="dash-filters" aria-label="Dashboard filters">
            <label>
              <span>Campaign</span>
              <select value={filters.campaign} onChange={(e) => setFilter({ campaign: e.target.value })} aria-label="Campaign">
                <option value="">All campaigns</option>
                {(k?.campaigns ?? []).filter((c) => c.parent_id === null).map((c) => (
                  <optgroup key={c.id} label={c.name}>
                    <option value={c.id}>{c.name} (whole campaign)</option>
                    {k!.campaigns.filter((g) => g.parent_id === c.id).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
                  </optgroup>
                ))}
                {filters.campaign && !k?.campaigns.some((c) => String(c.id) === filters.campaign) && <option value={filters.campaign}>Campaign {filters.campaign}</option>}
              </select>
            </label>
            <label>
              <span>Date range</span>
              <select value={filters.range} onChange={(e) => setFilter({ range: e.target.value as DashboardRange })} aria-label="Date range">
                {rangeChoices.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
              </select>
            </label>
            <label className="dash-refresh">
              <span>Refresh</span>
              <select value={refreshMs} onChange={(e) => chooseRefresh(Number(e.target.value))} aria-label="Refresh the dashboard">
                {refreshChoices.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
              </select>
            </label>
            {filters.range === 'custom' && (
              <>
                <label><span>From</span><input type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => setFilter({ from: e.target.value })} aria-label="From date" /></label>
                <label><span>To</span><input type="date" value={filters.to} min={filters.from || undefined} onChange={(e) => setFilter({ to: e.target.value })} aria-label="To date" /></label>
              </>
            )}
            {scopeText && customReady && <span className="dash-filter-info" role="img" tabIndex={0} aria-label={`Showing ${scopeText}. Active calls and agents are live and follow the campaign only.`}
              title={`Showing ${scopeText}. Active calls and agents are live and follow the campaign only.`}><Info size={15} aria-hidden="true" /></span>}
            {!customReady && <p className="dash-filter-note" role="alert">Choose a start date that is on or before the end date.</p>}
          </div>
        )}
        {canMonitor && (
          <span className="live-status" data-state={socketLive ? 'live' : stream === 'connecting' ? 'connecting' : 'error'} aria-live="polite"
            title={(socketLive ? 'Connected to the live stream. ' : 'Live stream unavailable. ') + (every === false ? 'Changes appear as they happen.' : 'The dashboard also reloads every ' + refreshText(every) + '.')}>
            <i />{socketLive ? 'Live' : stream === 'connecting' ? 'Connecting…' : stream === 'denied' ? 'Stream access denied' : stream === 'unavailable' ? 'Snapshot' : 'Reconnecting'}{every === false ? '' : ' · ' + refreshText(every)}
          </span>
        )}
        {can('reports.read') && <Link className="dash-btn" to="/admin/reports"><BarChart3 size={15} aria-hidden="true" />Reports</Link>}
        {canMonitor && <Link className="dash-btn dash-btn-live" to="/admin/monitoring"><span className="rec-dot" aria-hidden="true" />Live monitoring</Link>}
      </PageHeader>

      {directoryState === 'error' ? (
        <ErrorState message="Organization memberships could not be loaded." retry={() => void refreshOrganizations()} />
      ) : !orgId && directoryState === 'loading' ? (
        <Skeleton label="Loading memberships" variant="dashboard" />
      ) : !orgId ? (
        <section className="rd-panel"><EmptyState title="Select an organization">The dashboard shows the organization you are a member of.</EmptyState></section>
      ) : overview.isLoading ? (
        <Skeleton variant="dashboard" />
      ) : overview.isError || !o ? (
        <ErrorState message="The organization overview could not be loaded." retry={() => void overview.refetch()} />
      ) : (
        <>
          <section className="stat-grid" aria-label="Key metrics" data-busy={kpiQuery.isFetching || undefined}>
            <StatCard icon={<Phone size={15} />} tone="blue" label="Active calls" value={lv ? String(lv.active_calls) : '—'}
              delta={chDelta === null || chDelta === 0 || filters.campaign ? undefined : { text: String(Math.abs(chDelta)), dir: chDelta < 0 ? 'down' : 'up', good: chDelta > 0 }}
              note={lv ? `${lv.ringing} ringing, ${lv.waiting} waiting, ${lv.connected} connected` : canMonitor ? kpiNote : 'Monitoring access needed'} />
            <StatCard icon={<Headphones size={15} />} tone="sky" label="Agents online" value={lv ? String(lv.agents.total) : '—'}
              note={lv ? `${lv.agents.ready} ready, ${lv.agents.on_call} on a call, ${lv.agents.paused} paused` : canMonitor ? kpiNote : 'Monitoring access needed'} />
            <StatCard icon={<PhoneIncoming size={15} />} tone="yellow" label="Calls" value={t ? t.calls.toLocaleString() : '—'}
              delta={t?.change_percent == null ? undefined : { text: Math.abs(t.change_percent) + '%', dir: t.change_percent < 0 ? 'down' : t.change_percent > 0 ? 'up' : 'none', good: t.change_percent >= 0 }}
              note={t ? `${t.dialer_calls} dialer · ${t.manual_calls} manual · ${t.inbound_calls} inbound` : kpiNote} />
            <StatCard icon={<CheckCheck size={15} />} tone="green" label="Answer rate" value={fmtPct(t?.answer_rate ?? null)}
              note={t ? `${t.answered.toLocaleString()} of ${t.calls.toLocaleString()} calls answered` : kpiNote} />
            <StatCard icon={<PhoneOff size={15} />} tone="violet" label="Drop rate" value={fmtPct(dropRate)} alert={dropRate !== null && dropRate > 5}
              delta={dropRate === null ? undefined : { text: dropRate > 5 ? 'Over 5%' : 'On target', dir: dropRate > 5 ? 'up' : 'none', good: dropRate <= 5 }}
              note={t ? (t.inbound_calls > 0 ? `${t.inbound_missed} of ${t.inbound_calls} inbound calls missed` : 'No inbound calls') : kpiNote} />
            <StatCard icon={<Clock3 size={15} />} tone="blue" label="Avg talk time" value={t?.avg_talk_seconds == null ? '—' : clock(t.avg_talk_seconds)}
              note={t ? (t.talk_calls > 0 ? `${t.talk_calls.toLocaleString()} answered calls` : 'No answered calls') : kpiNote} />
          </section>

          {live.isError && <ErrorState message={r ? "Live data could not be refreshed. Showing the last snapshot." : "Live data could not be loaded."} retry={() => void live.refetch()} />}
          {o.retention_reviews_due ? (
            <Link className="dash-alert" to="/admin/compliance"><AlertTriangle size={16} aria-hidden="true" />{o.retention_reviews_due} consent records are due for retention review</Link>
          ) : null}

          <Panel title="Live calls" className="rd-calls" legend={r ? <span className="panel-note">{r.calls.length} in progress, {r.recent_calls?.length ?? 0} ended in the last 15 minutes</span> : undefined}
            action={can('calls.read') ? <Link className="panel-chip panel-chip-link" to="/admin/call-history">Call history</Link> : undefined}>
            {r ? <CallsTable calls={r.calls} recent={r.recent_calls ?? []} snapshotAt={live.dataUpdatedAt} /> : canMonitor ? (live.isLoading ? <Skeleton label="Loading calls" variant="lines" /> : <EmptyState title="Call snapshot unavailable" />) : <EmptyState title="Monitoring access required">Ask an administrator for monitoring access to see live calls.</EmptyState>}
          </Panel>

          <div className="rd-bottom">
            <Panel title="Live activity" className="rd-activity" legend={<ChartLegend />}
              action={<span className="panel-chip">{samples.length ? `Last ${samples.length} samples` : 'Live samples'}</span>}>
              {canMonitor ? (live.isLoading ? <Skeleton variant="lines" /> : <ActivityChart samples={samples} />) : <EmptyState title="Monitoring access required" />}
            </Panel>
            <Panel title="Agent status" className="rd-agents"
              action={can('agents.read') ? <Link className="panel-icon" to="/admin/agents" aria-label="Manage agents" title="Manage agents"><Users size={15} /></Link> : undefined}>
              {lv ? <AgentChart agents={lv.agents} /> : <EmptyState title={canMonitor ? (kpiQuery.isError ? 'Agent snapshot unavailable' : 'Loading agents') : 'Monitoring access required'} />}
            </Panel>
          </div>

          <footer className="dash-foot">
            <span data-ok={api}><i />API {api ? 'healthy' : 'unavailable'}</span>
            <span data-ok={deps}><i />Dependencies {deps ? 'ready' : 'degraded'}</span>
            <Link to="/admin/foundation">System health</Link>
          </footer>
        </>
      )}
    </div>
  )
}
