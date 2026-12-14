import { useState, type ReactNode } from 'react'
import { Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Activity, ChartNoAxesCombined, ChevronRight, LockKeyhole, Phone, PhoneIncoming, ReceiptText, Search, type LucideIcon } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { DataTable } from '../../DataTable'
import { Button, EmptyState, ErrorState, Skeleton, Status } from '../../ui'
import { readDirectory } from '../organizations/directory'
import { downloadInventory } from '../inventory-csv'
import { isOperationalReport, OperationalReportView } from './OperationalReportView'
import { ReportHeader, ReportRangeControl, type ReportHeading, type ReportPeriod } from './ReportLayout'

// Each reference title has its own coverage description. Link only to an authorized local source.
type Report = readonly [name: string, coverage: string, path?: string, permission?: string]
const groups: Record<string, { icon: LucideIcon; reports: readonly Report[] }> = {
  'Real-Time': { icon: Activity, reports: [
    ['Realtime Report', 'Dialer settings, today\'s calls, live counts and agents time on calls.', '/monitoring', 'monitoring.read'],
  ] },
  Performance: { icon: ChartNoAxesCombined, reports: [
    ['Agent Performance', 'Measured time in talk, wait, pause and wrap-up.', 'agent-time', 'agents.read'],
    [
      'Agent Report',
      'Search individual agents in the daily observation breakdown.',
      'agent-time',
      'agents.read',
    ],
    ['Agent Timesheet', 'Measured time per agent, split at local midnight.', 'agent-time', 'agents.read'],
    ['Agent Time Detail', 'Daily wait, talk, pause and wrap-up intervals.', 'agent-time', 'agents.read'],
    [
      'Disposition Summary',
      'Disposition counts and share within the selected dates.',
      'disposition-summary',
      'callbacks.read',
    ],
    [
      'Disposition Report',
      'Search recorded dispositions by call, category and date.',
      'disposition-report',
      'callbacks.read',
    ],
    ['Transfers', 'Softphone calls that were transferred, per agent.', 'transfers', 'agents.read'],
    ['Schedule Adherence', 'Scheduled shift minutes against clocked minutes per agent and day.', 'schedule-adherence', 'agents.read'],
    ['Callbacks', 'Scheduled and cancelled callback requests.', 'callbacks', 'callbacks.read'],
  ] },
  Inbound: { icon: PhoneIncoming, reports: [
    ['Inbound SLA', 'Queue-level offered calls, answers and configurable observed service levels.', 'inbound-sla', 'inbound.read'],
    ['Inbound Calls', 'Observed inbound calls by date, queue and state.', 'inbound-calls', 'inbound.read'],
  ] },
  'Calls & Audio': { icon: Phone, reports: [
    ['Call History', 'Search observed calls within a date range and open their timelines.', 'call-history', 'calls.read'],
    [
      'Call Recordings',
      'Authorized recording metadata and quality reviews.',
      'recordings',
      'recordings.read',
    ],
    ['Call-Control Audit', 'Control requests and the client that made each one.', 'call-control-audit', 'calls.read'],
    [
      'Admin Activity',
      'Organization-scoped administrative actions by date and actor.',
      'admin-activity',
      'identity.audit.read',
    ],
  ] },
  Billing: { icon: ReceiptText, reports: [
    [
      'Billing & Usage',
      'Reconciled usage grouped by day, carrier or direction.',
      'billing-usage',
      'billing.read',
    ],
  ] },
}

type TimeRow = {
  day: string | null
  first_observed: string
  last_observed: string
  agent_id: number
  agent: string
  observed_seconds: number
  wait_seconds: number
  talk_seconds: number
  pause_seconds: number
  wrap_seconds: number
}
export function AgentTimes({ orgId, range, editRange, ...heading }: ReportHeading & {
  orgId: number; range: ReportPeriod; editRange: () => void
}) {
  const { name } = heading
  const [page, setPage] = useState(1)
  const [agent, setAgent] = useState('')
  const single = name === 'Agent Report',
    periodTotal = name === 'Agent Performance'
  const agents = useQuery({
    queryKey: ['report-agents', orgId],
    enabled: true,
    queryFn: ({ signal }) =>
      readDirectory<{ id: number; name: string }>('/api/v1/organizations/' + orgId + '/agents', signal),
  })
  const [size, setSize] = useState(25)
  const query = useQuery({
    queryKey: ['agent-time', orgId, range, page, size, agent, periodTotal],
    enabled: !single || !!agent,
    queryFn: ({ signal }) =>
      apiRequest<{ rows: TimeRow[]; total: number }>(
        '/api/v1/organizations/' + orgId + '/reports/agent-time',
        {
          method: 'POST',
          signal,
          body: JSON.stringify({
            ...range,
            page,
            per_page: size,
            period_total: periodTotal,
            ...(agent ? { agent_id: Number(agent) } : {}),
          }),
        },
      ),
  })
  function duration(seconds: number) {
    return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
      .map((n) => String(n).padStart(2, '0'))
      .join(':')
  }
  const picker = (
    <label className="field">
      Agent
      <select aria-label="Agent"
        value={agent}
        onChange={(e) => {
          setAgent(e.target.value)
          setPage(1)
        }}
      >
        <option value="">{single?'Choose an agent':'All agents'}</option>
        {agents.data?.map((a) => (
          <option key={a.id} value={a.id}>
            {a.name}
          </option>
        ))}
      </select>
    </label>
  )
  const data = query.data?.data
  const measures = [
    ['observed_seconds', 'Observed'],
    ['wait_seconds', 'Wait'],
    ['talk_seconds', 'Talk'],
    ['pause_seconds', 'Pause'],
    ['wrap_seconds', 'Wrap-up'],
  ] as const
  return (
    <section className="report-detail">
      <ReportHeader {...heading}>
        <Status>Observed time</Status>
        <Button onClick={()=>void query.refetch()} disabled={query.isFetching || (single && !agent)}>Refresh</Button>
        <Button variant="primary" disabled={query.isFetching||!data?.rows.length} onClick={()=>data&&downloadInventory(
          'agent-time-page-'+page+'.csv',[
            ['Agent','Day',...measures.map(([,label])=>label+' (seconds)')],
            ...data.rows.map(row=>[row.agent,row.day??'',...measures.map(([key])=>row[key])]),
          ])}>Export page CSV</Button>
      </ReportHeader>
      <div className="report-toolbar">
        <ReportRangeControl range={range} onEdit={editRange} />
        {picker}
      </div>
      <p className="report-note">Only intervals bounded by two observations are counted.</p>
      {agents.isError ? <ErrorState message={agents.error.message} retry={() => void agents.refetch()} />
        : single && !agent ? <div className="panel"><EmptyState title="Choose an agent to view observations" /></div>
        : query.isPending ? <Skeleton label="Loading report" />
        : query.isError ? <ErrorState message={query.error.message} retry={() => void query.refetch()} />
        : data &&
      <DataTable<TimeRow>
        title="Agent observations"
        rows={data.rows}
        rowId={(r) => r.agent_id + '-' + r.day}
        serverPage={{ page, size, total: data.total, change: setPage, resize: (next) => { setSize(next); setPage(1) } }}
        empty="No closed agent intervals in this period"
        columns={[
          ...(!periodTotal ? [{ id: 'day', label: 'Day', value: (r: TimeRow) => r.day ?? '' }] : []),
          { id: 'agent', label: 'Agent', value: (r) => r.agent },
          ...(name === 'Agent Timesheet'
            ? ['first_observed', 'last_observed'].map((key) => ({
                id: key,
                label: key === 'first_observed' ? 'First observation' : 'Last observation',
                value: (r: TimeRow) => r[key as 'first_observed' | 'last_observed'],
                render: (r: TimeRow) =>
                  new Date(r[key as 'first_observed' | 'last_observed']).toLocaleTimeString(undefined, {
                    timeZone: range.timezone,
                  }),
              }))
            : []),
          ...measures.map(([key, label]) => ({
            id: key,
            label,
            value: (r: TimeRow) => r[key],
            render: (r: TimeRow) =>
              duration(r[key]) +
              ((name === 'Agent Time Detail' || periodTotal) &&
              key !== 'observed_seconds' &&
              r.observed_seconds
                ? ' · ' + Math.round((100 * r[key]) / r.observed_seconds) + '%'
                : ''),
          })),
        ]}
      />}
    </section>
  )
}

export function ReportDirectory({ range, editRange, directoryHeader }: {
  range: ReportPeriod; editRange: () => void; directoryHeader: ReactNode
}) {
  const { orgId, session } = useWorkspace()
  const navigate=useNavigate()
  const prefix=session?.permissions.includes('identity.users.read')?'/admin':'/tools'
  const [params, setParams] = useSearchParams()
  const [category, setCategory] = useState('All'),
    [search, setSearch] = useState('')
  const selected = Object.values(groups)
    .flatMap((group) => group.reports)
    .find(([name]) => name === params.get('report'))
  const select = (name?: string) => {
    const next = new URLSearchParams(params)
    if (name) next.set('report', name)
    else next.delete('report')
    setParams(next)
  }
  if (selected) {
    const [name, coverage, path, permission] = selected
    const allowed = !permission || session?.permissions.includes(permission)
    if(path?.startsWith('/')&&allowed)return <Navigate to={prefix+path} replace/>
    const heading = { name, description: coverage, goBack: () => select() }
    if (!allowed || !orgId) return <section className="report-detail">
      <ReportHeader {...heading} />
      {!allowed && <ErrorState message="Permission required for this data source." />}
    </section>
    if (path === 'agent-time') return <AgentTimes key={JSON.stringify([orgId, range, name])}
      orgId={orgId} range={range} editRange={editRange} {...heading} />
    if (isOperationalReport(path)) return <OperationalReportView key={JSON.stringify([orgId, range, path])}
      id={path} orgId={orgId} range={range} editRange={editRange} {...heading} />
    return <section className="report-detail"><ReportHeader {...heading} /><ErrorState message="This report has no data source in this application." /></section>
  }
  const visible = Object.entries(groups)
    .filter(([key]) => category === 'All' || key === category)
    .map(([key, { icon, reports }]) => ({
      key,
      icon,
      reports: reports.filter(([name]) => name.toLowerCase().includes(search.trim().toLowerCase())),
    }))
    .filter((group) => group.reports.length)
  const total = visible.reduce((n, g) => n + g.reports.length, 0)
  return (
    <section className="report-directory">
      {directoryHeader}
      <div className="report-filters">
        <label className="search-input">
          <Search size={15} />
          <input
            type="search"
            aria-label="Search reports"
            placeholder="Search reports"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </label>
        <div role="group" aria-label="Report category">
          {['All', ...Object.keys(groups)].map((key) => (
            <button
              key={key}
              aria-pressed={category === key}
              className="btn btn-secondary"
              onClick={() => setCategory(key)}
            >
              {key}
            </button>
          ))}
        </div>
        <small aria-live="polite">
          {total} {total === 1 ? 'report' : 'reports'}
        </small>
      </div>
      {visible.map(({ key, icon: Icon, reports }) => {
        const heading = `report-category-${key.replace(/\W+/g, '-').toLowerCase()}`
        return (
          <section className="report-category" key={key} aria-labelledby={heading}>
            <h2 id={heading}><Icon size={16} aria-hidden="true" />{key}<span aria-hidden="true">{reports.length}</span></h2>
            <div className="report-list">
              {reports.map(([name, description, path, permission]) => {
                const allowed = !permission || session?.permissions.includes(permission)
                const source = path === 'agent-time' ? 'Observed time' : isOperationalReport(path) ? 'Workspace' : 'Monitoring'
                return (
                  <button type="button" className="panel report-card" key={name} onClick={() => {
                    if (path?.startsWith('/') && allowed) navigate(prefix + path)
                    else select(name)
                  }}>
                    <strong>{name}</strong>
                    {allowed ? <ChevronRight size={16} aria-hidden="true" /> : <LockKeyhole size={14} aria-hidden="true" />}
                    <span className="report-card-description">{description}</span>
                    <Status tone="neutral">{allowed ? source : 'Restricted'}</Status>
                  </button>
                )
              })}
            </div>
          </section>
        )
      })}
      {!total && <div className="panel"><EmptyState title="No matching reports">
        <Button onClick={() => { setSearch(''); setCategory('All') }}>Clear filters</Button>
      </EmptyState></div>}
    </section>
  )
}
