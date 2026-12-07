import { useState, type ReactNode } from 'react'
import { Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Activity, ChartNoAxesCombined, ChevronRight, LockKeyhole, Phone, PhoneIncoming, ReceiptText, Search, type LucideIcon } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { DataTable } from '../../DataTable'
import { Button, EmptyState, ErrorState, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import { readDirectory } from '../organizations/directory'
import { downloadInventory } from '../inventory-csv'
import { isOperationalReport, OperationalReportView } from './OperationalReportView'
import { ReportHeader, ReportRangeControl, type ReportHeading, type ReportPeriod } from './ReportLayout'

// Each reference title has its own coverage description. Link only to an authorized local source.
type Report = readonly [name: string, coverage: string, path?: string, permission?: string]
const groups: Record<string, { icon: LucideIcon; reports: readonly Report[] }> = {
  'Real-Time': { icon: Activity, reports: [
    ['Realtime Report', 'Calls waiting, agent activity, campaigns and carrier observations.', '/monitoring', 'monitoring.read'],
    ['Activity Feed', 'Recent call and agent events.', '/monitoring?view=activity', 'monitoring.read'],
    ['Concurrency History', 'Active channel samples over time.', '/monitoring?view=concurrency', 'monitoring.read'],
    ['Live Calls', 'Active calls by direction, state, queue and age.', '/monitoring?view=calls', 'monitoring.read'],
    ['System Status', 'Infrastructure observations and provider freshness.', '/monitoring?view=system', 'monitoring.read'],
  ] },
  Performance: { icon: ChartNoAxesCombined, reports: [
    ['Campaign Performance', 'Attempts, connect rate, talk time, abandons and sales by campaign.'],
    ['Agent Performance', 'Measured time in talk, wait, pause and wrap-up.', 'agent-time', 'agents.read'],
    [
      'Agent Report',
      'Search individual agents in the daily observation breakdown.',
      'agent-time',
      'agents.read',
    ],
    ['Agent Timesheet', 'Measured time per agent, split at local midnight.', 'agent-time', 'agents.read'],
    ['Agent Time Detail', 'Daily wait, talk, pause and wrap-up intervals.', 'agent-time', 'agents.read'],
    ['Remote Agent Performance', 'Offers, connections and talk time by remote agent.'],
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
    ['Transfers', 'Transfer counts by outcome.'],
    ['Fronting & Closing', 'Agent handoffs, receiving agents and resulting sales.'],
    ['Transfer Performance', 'Transfer attempts and successful connections by list and trunk.'],
    ['AMD Report', 'Human, machine and unknown verdicts by campaign.'],
    [
      'Caller ID Sources',
      'Sample call attempts and carrier outcomes by caller ID source.',
    ],
    ['Schedule Adherence', 'Scheduled minutes, attendance and adherence by agent.'],
    ['Callbacks', 'Scheduled and cancelled callback requests.', 'callbacks', 'callbacks.read'],
    ['Skipped Leads', 'Skipped lead counts by agent and campaign.'],
  ] },
  Inbound: { icon: PhoneIncoming, reports: [
    ['Inbound SLA', 'Queue-level offered calls, answers and configurable observed service levels.', 'inbound-sla', 'inbound.read'],
    ['Inbound Calls', 'Observed inbound calls by date, queue and state.', 'inbound-calls', 'inbound.read'],
    ['IVR Analytics', 'Digit selection and invalid entries by menu.'],
  ] },
  'Calls & Audio': { icon: Phone, reports: [
    ['Call History', 'Search observed calls within a date range and open their timelines.', 'call-history', 'calls.read'],
    [
      'Call Recordings',
      'Authorized recording metadata and quality reviews.',
      'recordings',
      'recordings.read',
    ],
    ['Call-Control Audit', 'Control requests, originating clients and outcomes.'],
    ['API Audit', 'Caller ID API requests, outcomes and latency.'],
    ['Lead Journey', 'Follow status and field changes for each lead.'],
    [
      'Admin Activity',
      'Organization-scoped administrative actions by date and actor.',
      'admin-activity',
      'identity.audit.read',
    ],
    ['SIP Report', 'Attempts, answer rate, setup delay and SIP results by trunk.'],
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
function AgentTimes({ orgId, range, editRange, ...heading }: ReportHeading & {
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

const replayViews:Record<string,{filters:string[];totals:string[];charts?:string[]}> = {
  'Campaign Performance':{filters:['Campaign'],totals:['Attempts','Sales','Talk seconds'],charts:['Attempts','Connect %','Sales']},
  'Remote Agent Performance':{filters:['Remote agent'],totals:['Offers','Accepted','Not connected'],charts:['Offers','Connected %','Talk seconds']},
  Transfers:{filters:['Result'],totals:['Transfers']},
  'Fronting & Closing':{filters:['Fronter','Closer','Outcome'],totals:['Sales']},
  'Transfer Performance':{filters:['List','Trunk','Caller ID source','AMD result'],totals:['Attempts'],charts:['Attempts','Successful %']},
  'AMD Report':{filters:['Campaign','Verdict'],totals:['Calls'],charts:['Calls']},
  'Caller ID Sources':{filters:['Source','Carrier'],totals:['Calls','Answered'],charts:['Calls','Answer rate %','Average talk seconds']},
  'Schedule Adherence':{filters:['Agent'],totals:['Scheduled min','Attended min'],charts:['Scheduled min','Attended min','Adherence %']},
  'Skipped Leads':{filters:['Campaign','Agent'],totals:['Skipped leads']},
  'IVR Analytics':{filters:['Menu','Digit'],totals:['Selections','Invalid'],charts:['Selections','Invalid']},
  'Call-Control Audit':{filters:['Client','Action','Outcome'],totals:[]},
  'API Audit':{filters:['Client','Operation','Result'],totals:[]},
  'Lead Journey':{filters:['Field','Actor'],totals:[]},
  'SIP Report':{filters:['Trunk','Last SIP code'],totals:['Attempts','Answered'],charts:['Attempts','ASR %','Mean PDD ms','ACD seconds']},
}

function ReportReplay({ orgId, ...heading }: ReportHeading & { orgId: number }) {
  const { name } = heading
  const [scenario, setScenario] = useState('service-desk')
  const [filters,setFilters]=useState<Record<string,string>>({})
  const [search,setSearch]=useState('')
  const [tab,setTab]=useState<'table'|'chart'>('table')
  const [metric,setMetric]=useState('')
  const [group,setGroup]=useState('list-trunk')
  const transfer=name==='Transfer Performance'
  const view=replayViews[name]??{filters:[],totals:[]}
  const result = useQuery({
    queryKey: ['report-rehearsal', orgId, name, scenario, group],
    enabled: !!scenario,
    queryFn: ({ signal }) =>
      apiRequest<{ columns: string[]; rows: (string | number | null)[][] }>(
        '/api/v1/organizations/' + orgId + '/reports/rehearsal',
        {
          method: 'POST',
          signal,
          body: JSON.stringify({ report: name, scenario, ...(transfer?{group}:{}) }),
        },
      ),
  })
  const data=result.data?.data
  const columns=data?.columns??[]
  const rows=(data?.rows??[]).filter(row=>
    view.filters.every(label=>!filters[label]||String(row[columns.indexOf(label)]??'')===filters[label])&&
    (!search.trim()||row.some(value=>String(value??'').toLowerCase().includes(search.trim().toLowerCase()))))
  const charts=view.charts?.filter(label=>columns.includes(label))??[]
  const metricName=charts.includes(metric)?metric:charts[0]
  const valueIndex=metricName?columns.indexOf(metricName):-1
  const chartRows=rows.slice(0,12).filter(row=>typeof row[valueIndex]==='number')
  const ceiling=metricName?.includes('%')?100:Math.max(1,...chartRows.map(row=>Number(row[valueIndex])))
  return (
    <section className="report-detail">
      <ReportHeader {...heading}>
        <Status tone="warn">Sample data</Status>
        <Button disabled={result.isFetching} onClick={()=>void result.refetch()}>Refresh</Button>
        <Button variant="primary" disabled={!rows.length} onClick={()=>downloadInventory(name.toLowerCase().replace(/[^a-z0-9]+/g,'-')+'-sample.csv',[
          columns,...rows,
        ])}>Export sample CSV</Button>
      </ReportHeader>
      {data && <RegisterSummary metrics={[{label:'Matching rows',value:rows.length},...view.totals.filter(label=>columns.includes(label)).map(label=>({
        label,value:rows.reduce((sum,row)=>sum+Number(row[columns.indexOf(label)]??0),0),
      }))]}/>}
      <div className="report-toolbar">
        <label className="field">
          Scenario
          <select value={scenario} onChange={(e) => {
            setScenario(e.target.value);setFilters({});setSearch('')
          }}>
            <option value="service-desk">Service desk shift</option>
            <option value="after-hours">After hours</option>
            <option value="empty">No observations</option>
          </select>
        </label>
        {transfer&&<label className="field"><span>Group by</span><select aria-label="Group by" value={group} onChange={event=>{
          setGroup(event.target.value);setFilters({})
        }}>
          <option value="list-trunk">Lead list and trunk</option><option value="trunk-cid">Trunk and caller ID source</option>
          <option value="trunk">Trunk</option><option value="cid">Caller ID source</option><option value="amd">AMD result</option>
        </select></label>}
        {view.filters.filter(label=>columns.includes(label)).map(label=>{
          const index=columns.indexOf(label)
          const values=[...new Set((data?.rows??[]).map(row=>String(row[index]??'')).filter(Boolean))].sort()
          return <label className="field" key={label}><span>{label}</span>
            <select aria-label={label} value={filters[label]??''} onChange={event=>{
              setFilters(previous=>({...previous,[label]:event.target.value}))
            }}><option value="">All</option>{values.map(value=><option key={value}>{value}</option>)}</select>
          </label>
        })}
        <label className="field"><span>Search sample rows</span><input value={search} onChange={event=>setSearch(event.target.value)}/></label>
        {(search||Object.values(filters).some(Boolean))&&<Button onClick={()=>{setFilters({});setSearch('')}}>Clear filters</Button>}
      </div>
      {result.isPending ? <Skeleton label="Loading sample report" /> : result.isError ?
        <ErrorState message={result.error.message} retry={() => void result.refetch()} /> : <>
          {!!charts.length&&<div className="report-view-controls">
            <Tabs label="Report presentation" tabs={[{id:'table',label:'Table'},{id:'chart',label:'Charts'}]} value={tab} onChange={setTab}/>
            {tab==='chart'&&metricName&&<label className="field report-chart-metric"><span>Chart metric</span>
              <select aria-label="Chart metric" value={metricName}
                onChange={event=>setMetric(event.target.value)}>{charts.map(label=><option key={label}>{label}</option>)}</select></label>}
          </div>}
          {tab==='chart'&&metricName?<section className="panel grid gap-2 p-3">
            <h2 className="text-sm">{metricName} by {columns[0]?.toLowerCase()}</h2>
            {!chartRows.length&&<p>No sample values for these filters.</p>}
            <ol className="grid gap-2" aria-label={metricName}>
              {chartRows.map((row,index)=><li key={index} className="grid grid-cols-[minmax(4rem,10rem)_minmax(0,1fr)_4ch] items-center gap-2 text-sm">
                <span className="break-words">{row[0]}</span><span className="h-2 overflow-hidden rounded bg-[var(--subtle)]" aria-hidden="true">
                  <span className="block h-full bg-[var(--accent)]" style={{width:(Number(row[valueIndex])/ceiling*100)+'%'}}/>
                </span><span className="tabular-nums">{row[valueIndex]}</span>
              </li>)}
            </ol>
          </section>:<DataTable<{ id: number; values: (string | number | null)[] }>
            key={scenario}
            className="report-result-table"
            title="Simulation results"
            rows={rows.map((values, id) => ({ values, id }))}
            rowId={(r) => r.id}
            empty="No observations in this scenario"
            searchable={false} register={{recordName:'row',emptyDescription:'Choose a different sample or clear the report filters.'}}
            columns={columns.map((label, index) => ({
              id: String(index),
              label,
              value: (r) => r.values[index] ?? '—',
            }))}
          />}
        </>}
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
    return <ReportReplay key={name} orgId={orgId} {...heading} />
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
                const source = path === 'agent-time' ? 'Observed time' : isOperationalReport(path) ? 'Workspace' : path ? 'Monitoring' : 'Sample data'
                return (
                  <button type="button" className="panel report-card" key={name} onClick={() => {
                    if (path?.startsWith('/') && allowed) navigate(prefix + path)
                    else select(name)
                  }}>
                    <strong>{name}</strong>
                    {allowed ? <ChevronRight size={16} aria-hidden="true" /> : <LockKeyhole size={14} aria-hidden="true" />}
                    <span className="report-card-description">{description}</span>
                    <Status tone={path || !allowed ? 'neutral' : 'warn'}>{allowed ? source : 'Restricted'}</Status>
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
