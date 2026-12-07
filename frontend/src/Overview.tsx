import { useId, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiRequest } from './workspace-api'
import { loadLocalProbes, type ProbeResult } from './local-api'
import { Link } from 'react-router-dom'
import {
  Activity,
  ArrowRight,
  ArrowUpRight,
  RadioTower,
  CalendarDays,
  Check,
  Clock3,
  RefreshCw,
  FlaskConical,
  Layers3,
  ShieldCheck,
  Signal,
  SlidersHorizontal,
  Users,
} from 'lucide-react'
import {
  fixtureAgents,
  fixtureCampaigns,
  fixtureDates,
  summarizeCalls,
  type FixtureDate,
} from './operations-fixture'
import { readDirectory } from './modules/organizations/directory'
import { useWorkspace } from './workspace-context'
import { CallTraffic } from './CallTraffic'
import { AgentDistribution } from './AgentDistribution'
import type { Snapshot } from './modules/monitoring/Monitor'
import { DataTable } from './DataTable'
import { Pagination, usePaged } from './Pagination'
import { EmptyState, ErrorState, PageHeader, Select, Skeleton, Status, Tabs } from './ui'

function dateLabel(date: string) {
  return new Intl.DateTimeFormat('en', {
    timeZone: 'UTC',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(new Date(date + 'T00:00:00Z'))
}
interface OrganizationOverview {
  organization: { id: number; name: string }
  retention_reviews_due: number | null
  observed_at: string
  metrics: {
    extensions: number | null
    sip_trunks: number | null
    numbers: number | null
    dial_patterns: number | null
    calls_today: number | null
    calls_this_month: number | null
    average_talk_seconds: number | null
    agents: number | null
    campaigns: number | null
    calls: number | null
    suppressions: number | null
  }
  agent_states: { state: string; count: number }[] | null
  call_history: { day: string; count: number }[] | null
  timezone: string
  recent_calls:
    | {
        id: number
        started_at: string
        direction: string
        state: string
        leg_count: number
        talk_seconds: number | null
      }[]
    | null
  recent_activity: { id: number; action: string; created_at: string }[] | null
  recent_changes: { id: number; action: string; created_at: string }[] | null
}
function ServiceStatus() {
  const { orgId, session } = useWorkspace()
  const canMonitor = !!orgId && !!session?.permissions.includes('monitoring.read')
  const sample = useQuery({
    queryKey: ['monitoring', session?.id, orgId],
    enabled: canMonitor,
    queryFn: ({ signal }) =>
      apiRequest<Snapshot>('/api/v1/organizations/' + orgId + '/monitoring/snapshot', { signal }),
    refetchInterval: 30000,
  })
  const probes = useQuery({
    queryKey: ['foundation', 'dashboard-probes'],
    queryFn: ({ signal }) => loadLocalProbes(signal),
    refetchInterval: 60000,
  })
  function label(probe?: ProbeResult) {
    if (!probe) return probes.isPending ? 'Checking…' : 'Unavailable'
    if ('problem' in probe) return 'Unavailable'
    return probe.status === 200 ? 'Healthy' : 'Degraded'
  }
  return (
    <section className="panel">
      <div className="panel-heading">
        <h2>Service health</h2>
        <Link to="/admin/foundation">
          Inspect probes
          <ArrowUpRight aria-hidden="true" />
        </Link>
      </div>
      <div className="access-strip">
        <div>
          <span>Laravel API</span>
          <Status tone={label(probes.data?.health) === 'Healthy' ? 'good' : 'warn'}>
            {label(probes.data?.health)}
          </Status>
        </div>
        <div>
          <span>Dependency readiness</span>
          <Status tone={label(probes.data?.readiness) === 'Healthy' ? 'good' : 'warn'}>
            {label(probes.data?.readiness)}
          </Status>
        </div>
        {canMonitor && <div className="telemetry-label">Synthetic telephony</div>}
        {canMonitor &&
          (sample.data?.data.provider.infrastructure.length ? (
            sample.data.data.provider.infrastructure.map((item) => (
              <div key={item.name}>
                <span>{item.name}</span>
                <span className="sample-state" title={item.observed_at}>
                  {item.state} · {item.freshness}
                </span>
              </div>
            ))
          ) : (
            <div>
              <span>Provider sample</span>
              <span>{sample.isLoading ? 'Checking…' : 'Unavailable'}</span>
            </div>
          ))}
      </div>
    </section>
  )
}

function LiveOverview() {
  const { orgId, directoryState, refreshOrganizations, session } = useWorkspace()
  const [history, setHistory] = useState<'activity' | 'configuration'>('activity')
  const query = useQuery({
    queryKey: ['org', orgId, 'overview'],
    refetchInterval: 60000,
    enabled: orgId !== null,
    queryFn: ({ signal }) =>
      apiRequest<OrganizationOverview>('/api/v1/organizations/' + orgId + '/overview', { signal }),
  })
  const prefix = '/api/v1/organizations/' + orgId
  const inbound = useQuery({
    queryKey: ['org', orgId, 'inbound-count'],
    enabled: !!orgId && !!session?.permissions.includes('inbound.read'),
    queryFn: ({ signal }) => apiRequest<unknown[]>(prefix + '/inbound/history?per_page=1', { signal }),
  })
  const outbound = useQuery({
    queryKey: ['org', orgId, 'dialing-count'],
    enabled: !!orgId && !!session?.permissions.includes('dialing.read'),
    queryFn: ({ signal }) => apiRequest<unknown[]>(prefix + '/dialing/simulations?per_page=1', { signal }),
  })
  const campaigns = useQuery({
    queryKey: ['registry', prefix + '/campaigns'],
    enabled: !!orgId && !!session?.permissions.includes('campaigns.read'),
    queryFn: ({ signal }) =>
      readDirectory<{ archived_at: string | null; current_version: number }>(prefix + '/campaigns', signal),
  })
  const entry = query.data?.data
  const days = entry?.call_history ?? []
  return (
    <div className="command-center">
      <PageHeader
        title="Dashboard"
        description={
          entry
            ? 'Operations overview · ' + entry.timezone
            : 'Operations overview'
        }
      >
        {session?.permissions.includes('reports.read') && (
          <Link className="btn btn-secondary" to="/admin/reports">
            Reports
            <ArrowUpRight aria-hidden="true" />
          </Link>
        )}
        {session?.permissions.includes('monitoring.read') && (
          <Link className="btn btn-primary" to="/admin/monitoring">
            <RadioTower aria-hidden="true" />
            Live monitoring
          </Link>
        )}
        {orgId && (
          <button
            className="btn btn-secondary"
            disabled={query.isFetching}
            onClick={() => void query.refetch()}
          >
            <RefreshCw size={14} />
            Refresh
          </button>
        )}
        {entry && (
          <span className="last-seen">
            Updated{' '}
            <time dateTime={entry.observed_at}>
              {new Date(entry.observed_at).toLocaleTimeString(undefined, {
                hour: '2-digit',
                minute: '2-digit',
                timeZone: entry.timezone,
              })}
            </time>
          </span>
        )}
      </PageHeader>
      {directoryState === 'error' ? (
        <ErrorState
          message="Organization memberships could not be loaded."
          retry={() => void refreshOrganizations()}
        />
      ) : !orgId && directoryState === 'loading' ? (
        <Skeleton label="Loading memberships" />
      ) : !orgId ? (
        <section className="panel">
          <EmptyState title="Select an organization">
            Your workspace overview uses the active organization membership.
          </EmptyState>
        </section>
      ) : query.isLoading ? (
        <Skeleton />
      ) : query.isError || !entry ? (
        <ErrorState
          message="The local organization overview is unavailable."
          retry={() => void query.refetch()}
        />
      ) : (
        <div className="desk-content">
          <section className="inventory-line" aria-label="Configured telephony inventory">
            <h2 className="inventory-title">Telephony inventory</h2>
            <dl>
              {[
                ['Extensions', entry.metrics.extensions],
                ['SIP trunks', entry.metrics.sip_trunks],
                ['Numbers', entry.metrics.numbers],
                ['Dial patterns', entry.metrics.dial_patterns],
              ].map(([label, value]) => (
                <div key={label}>
                  <dt>{label}</dt>
                  <dd>{value ?? '—'}</dd>
                </div>
              ))}
            </dl>
          </section>
          <dl className="desk-metrics" aria-label="Call metrics">
            {[
              {
                label: 'Calls today',
                value: entry.metrics.calls_today,
                hint: 'Organization day · ' + entry.timezone,
              },
              { label: 'Live channels', value: null, hint: 'Native telemetry unavailable' },
              {
                label: 'Avg talk time',
                value:
                  entry.metrics.average_talk_seconds === null
                    ? null
                    : entry.metrics.average_talk_seconds + 's',
                hint: 'Answered single-leg calls today',
              },
              {
                label: 'Calls this month',
                value: entry.metrics.calls_this_month,
                hint: 'Month to date · ' + entry.timezone,
              },
            ].map(({ label, value, hint }) => (
              <div key={label}>
                <dt>{label}</dt>
                <dd>{value ?? '—'}</dd>
                <small>{hint}</small>
              </div>
            ))}
          </dl>
              {entry.recent_calls && (
                <div className="recent-call-list">
                  <DataTable
                    title="Recent calls"
                    date={(r) => r.started_at}
                    empty="No calls observed for this organization"
                    pageSize={10}
                    initialSort={{ id: 'when', direction: 'desc' }}
                    rows={entry.recent_calls}
                    rowId={(r) => r.id}
                    columns={[
                      {
                        id: 'when',
                        label: 'When (' + entry.timezone + ')',
                        value: (r) => r.started_at,
                        render: (r) =>
                          new Date(r.started_at).toLocaleString(undefined, { timeZone: entry.timezone }),
                      },
                      { id: 'call', label: 'Call', value: (r) => r.id },
                      {
                        id: 'direction',
                        label: 'Direction',
                        value: (r) => r.direction,
                        render: (r) => <span className="call-direction">{r.direction}</span>,
                      },
                      {
                        id: 'state',
                        label: 'State',
                        value: (r) => r.state,
                        render: (r) => (
                          <span className="call-state" data-state={r.state}>
                            {r.state}
                          </span>
                        ),
                      },
                      { id: 'legs', label: 'Legs', value: (r) => r.leg_count },
                      {
                        id: 'talk',
                        label: 'Talk time',
                        value: (r) => (r.talk_seconds === null ? '—' : r.talk_seconds + 's'),
                      },
                    ]}
                  />
                </div>
              )}
          <div className="overview-lead">
            <div className="trend-cell">
              {days.length ? (
                <CallTraffic days={days} />
              ) : (
                <section className="panel">
                  <div className="board-heading">
                    <h2>Call traffic</h2>
                  </div>
                  <EmptyState
                    title={
                      entry.call_history === null
                        ? 'Call history unavailable'
                        : 'No call observations recorded'
                    }
                  />
                </section>
              )}
            </div>
            <ServiceStatus />
          </div>
          <div className="overview-detail">
              <section className="panel staffing-panel">
                <div className="panel-heading">
                  <h2>Agent states</h2>
                  {session?.permissions.includes('agents.read') && (
                    <Link to="/admin/agents">
                      Manage agents
                      <ArrowUpRight aria-hidden="true" />
                    </Link>
                  )}
                </div>
                <AgentDistribution states={entry.agent_states} registered={entry.metrics.agents} />
              </section>
              {entry.recent_changes === null ? (
                <section className="panel activity-ledger">
                  <EmptyState title="Activity history unavailable" />
                </section>
              ) : (
                <section className="activity-ledger panel">
                  <Tabs
                    label="Audit history"
                    value={history}
                    onChange={setHistory}
                    tabs={[
                      { id: 'activity', label: 'Recent activity' },
                      { id: 'configuration', label: 'Configuration changes' },
                    ]}
                  />
                  <DataTable
                    key={history}
                    title={history === 'activity' ? 'Recent activity' : 'Recent configuration changes'}
                    date={(r) => r.created_at}
                    empty={
                      history === 'activity'
                        ? 'No activity recorded yet'
                        : 'No configuration changes recorded yet'
                    }
                    rows={(history === 'activity' ? entry.recent_activity : entry.recent_changes) ?? []}
                    rowId={(r) => r.id}
                    columns={[
                      {
                        id: 'action',
                        label: 'Action',
                        value: (r) => r.action,
                        render: (r) => (
                          <span className="audit-event" title={r.action}>
                            {r.action.replaceAll('.', ' / ').replaceAll('_', ' ')}
                          </span>
                        ),
                      },
                      {
                        id: 'time',
                        label: 'Recorded at',
                        value: (r) => r.created_at,
                        render: (r) => new Date(r.created_at).toLocaleString(),
                      },
                    ]}
                  />
                </section>
              )}
          </div>
          <div className="overview-support">
              {session?.permissions.includes('campaigns.read') && (
                <section className="panel">
                  <div className="panel-heading">
                    <h2>Campaign overview</h2>
                    <Link to="/admin/campaigns">
                      Campaigns
                      <ArrowUpRight aria-hidden="true" />
                    </Link>
                  </div>
                  {campaigns.isError ? (
                    <ErrorState
                      message="Campaign totals unavailable."
                      retry={() => void campaigns.refetch()}
                    />
                  ) : campaigns.isLoading ? (
                    <Skeleton />
                  ) : (
                    <div className="access-strip">
                      <div>
                        <span>With a published version</span>
                        <strong>
                          {campaigns.data?.filter((c) => !c.archived_at && c.current_version > 0).length ??
                            '—'}
                        </strong>
                      </div>
                      <div>
                        <span>Awaiting first publication</span>
                        <strong>
                          {campaigns.data?.filter((c) => !c.archived_at && !c.current_version).length ?? '—'}
                        </strong>
                      </div>
                    </div>
                  )}
                </section>
              )}
              <section className="panel">
                <div className="panel-heading">
                  <h2>Inbound and outbound</h2>
                  {session?.permissions.includes('calls.read') && (
                    <Link to="/admin/call-history">
                      History
                      <ArrowUpRight aria-hidden="true" />
                    </Link>
                  )}
                </div>
                <div className="access-strip">
                  <div>
                    <span>Inbound observations</span>
                    <strong>{inbound.data?.meta.total ?? (inbound.isLoading ? '…' : '—')}</strong>
                  </div>
                  <div>
                    <span>Outbound simulations</span>
                    <strong>{outbound.data?.meta.total ?? (outbound.isLoading ? '…' : '—')}</strong>
                  </div>
                </div>
                <p className="scope-note">Organization totals. Outbound simulations count rehearsal runs.</p>
                {inbound.isError && (
                  <ErrorState message="Inbound history unavailable." retry={() => void inbound.refetch()} />
                )}
                {outbound.isError && (
                  <ErrorState
                    message="Simulation history unavailable."
                    retry={() => void outbound.refetch()}
                  />
                )}
              </section>
              {entry.retention_reviews_due !== null && (
                <section className="panel">
                  <div className="panel-heading">
                    <h2>Compliance alerts</h2>
                    <Link to="/admin/compliance">
                      Review
                      <ArrowUpRight aria-hidden="true" />
                    </Link>
                  </div>
                  <div className="access-strip">
                    <div>
                      <span>Consent records due for retention review</span>
                      <strong>{entry.retention_reviews_due}</strong>
                    </div>
                  </div>
                </section>
              )}
          </div>
        </div>
      )}
    </div>
  )
}
export default function Overview() {
  const { session } = useWorkspace()
  const [date, setDate] = useState<FixtureDate>(fixtureDates[0])
  const [series, setSeries] = useState<'volume' | 'answered'>('volume')
  const [chartData, setChartData] = useState(false)
  const data = summarizeCalls(date)
  const hourly = usePaged(data.hours, 8)
  const areaId = useId()
  const metrics = series === 'volume' ? (['answered','unanswered'] as const) : (['answered'] as const)
  const max = Math.max(1, ...data.hours.flatMap(hour => metrics.map(metric => hour[metric])))
  if (session) return <LiveOverview />
  return (
    <div className="overview lab-desk">
      <PageHeader
        title="Operations overview"
        description="Call activity and service signals from the synthetic workspace."
      >
        <div className="date-control">
          <CalendarDays />
          <Select
            label="Fixture date"
            value={date}
            onChange={(v) => setDate(v as FixtureDate)}
            items={fixtureDates.map((value) => ({ value, label: dateLabel(value) }))}
          />
        </div>
      </PageHeader>
      <div className="fixture-metrics">
        {[
          {
            name: 'Call observations',
            value: data.rows.length,
            caption: 'Recorded in the fixture',
          },
          {
            name: 'Answer rate',
            value: data.rate + '%',
            caption: `${data.answered} answered observations`,
          },
          {
            name: 'Observed agents',
            value: data.agents,
            caption: 'Distinct agents in the ledger',
          },
          { name: 'Campaigns', value: data.campaigns, caption: 'With recorded observations' },
        ].map(({ name, value, caption }) => (
          <article className="fixture-metric" key={name}>
            <div>
              <span>{name}</span>
            </div>
            <strong>{value}</strong>
            <small>{caption}</small>
          </article>
        ))}
      </div>
      <div className="overview-grid">
        <section className="traffic" aria-label="Hourly call activity">
          <div className="traffic-header">
            <div>
              <span className="chart-label">
                <Activity />
                Traffic monitor
              </span>
              <h2>Call activity</h2>
            </div>
            <Tabs
              label="Chart metric"
              value={series}
              onChange={setSeries}
              tabs={[
                { id: 'volume', label: 'Volume' },
                { id: 'answered', label: 'Answered' },
              ]}
            />
          </div>
          <div className="chart-legend">
            <span>
              <i />
              Answered
            </span>
            {series === 'volume' && (
              <span>
                <i />
                Unanswered
              </span>
            )}
          </div>
          <div
            className="plot"
            role="img"
            aria-label={`Hourly fixture call counts. ${data.hours.map((h) => `${h.hour}:00, ${h.answered} answered${series === 'volume' ? `, ${h.unanswered} unanswered` : ''}`).join('. ')}`}
          >
            <div className="y-labels">
              <span>{max}</span>
              <span>{Math.round(max / 2)}</span>
              <span>0</span>
            </div>
            <div className="fixture-lines">
              <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                <defs><linearGradient id={areaId} x2="0" y2="1"><stop stopColor="var(--chart-a)" stopOpacity=".32"/><stop offset="1" stopColor="var(--chart-a)" stopOpacity=".025"/></linearGradient></defs>
                {metrics.map(metric => {
                  const points = data.hours.map((h,i) => (100*i/Math.max(1,data.hours.length-1))+','+(100-100*h[metric]/max)).join(' ')
                  return <g key={metric}>
                    {metric === 'answered' && <polygon points={'0,100 '+points+' 100,100'} fill={'url(#'+areaId+')'}/>}
                    <polyline points={points} stroke={metric === 'answered' ? 'var(--chart-a)' : 'var(--chart-b)'} strokeWidth="2" vectorEffect="non-scaling-stroke" fill="none"/>
                  </g>
                })}
                {data.hours.map((hour, i) => {
                  const interval = 100 / Math.max(1, data.hours.length - 1)
                  const left = Math.max(0, (i - 0.5) * interval)
                  return <rect key={hour.hour} x={left} width={Math.min(100, (i + 0.5) * interval) - left}
                    y="0" height="100" fill="transparent">
                    <title>{hour.hour}:00 · {hour.answered} answered{series === 'volume' ? ' · '+hour.unanswered+' unanswered' : ''}</title>
                  </rect>
                })}
              </svg>
              <div className="fixture-times">{data.hours.map(h => <span key={h.hour}>{String(h.hour).padStart(2,'0')}</span>)}</div>
            </div>
          </div>
          <footer>
            <span>
              <Clock3 />
              Hourly observations · UTC
            </span>
            <button onClick={() => setChartData(!chartData)} aria-expanded={chartData}>
              {chartData ? 'Hide data' : 'View data'}
            </button>
          </footer>
          {chartData && (
            <div className="chart-table">
              <table>
                <caption className="sr-only">Hourly call totals</caption>
                <thead>
                  <tr>
                    <th>Hour (UTC)</th>
                    <th>Answered</th>
                    <th>Unanswered</th>
                  </tr>
                </thead>
                <tbody>
                  {hourly.rows.map((h) => (
                    <tr key={h.hour}>
                      <td>{h.hour}:00</td>
                      <td>{h.answered}</td>
                      <td>{h.unanswered}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <Pagination {...hourly.pager} records="hours" step="hours" />
            </div>
          )}
        </section>
        <section className="panel campaign-list">
          <div className="panel-heading">
            <h2>Campaign activity</h2>
            <Layers3 />
          </div>
          <div className="campaign-content">
            {fixtureCampaigns.map((name, i) => {
              const count = data.rows.filter((r) => r.campaign === name).length
              return (
                <div className="campaign-item" key={name}>
                  <div className={'campaign-mark mark-' + i}>
                    <Signal />
                  </div>
                  <div>
                    <strong>{name}</strong>
                    <small>{count} call observations</small>
                    <div className="mini-track">
                      <i style={{ width: `${(100 * count) / data.rows.length}%` }} />
                    </div>
                  </div>
                </div>
              )
            })}
          </div>
          <footer className="card-caption">
            <FlaskConical />
            Synthetic observations
          </footer>
        </section>
      </div>
      <section className="panel agents">
        <div className="panel-heading">
          <h2>Agent activity</h2>
          <span className="meta-number">{data.agents} agents</span>
        </div>
        <div className="agent-list">
          {fixtureAgents.map((a, i) => (
            <div key={a}>
              <span className={'avatar mark-' + (i % 3)}>
                {a
                  .split(' ')
                  .map((w) => w[0])
                  .join('')}
              </span>
              <span>
                <strong>{a}</strong>
                <small>{data.rows.filter((r) => r.agent === a).length} observations</small>
              </span>
            </div>
          ))}
        </div>
      </section>
      <DataTable
        title="Call history"
        rows={data.rows}
        rowId={(r) => r.id}
        pageSize={5}
        initialSort={{ id: 'time', direction: 'desc' }}
        filter={{
          label: 'All campaigns',
          options: fixtureCampaigns.map((value) => ({ value, label: value })),
          match: (r, v) => r.campaign === v,
        }}
        columns={[
          { id: 'time', label: 'Time (UTC)', value: (r) => r.time },
          { id: 'campaign', label: 'Campaign', value: (r) => r.campaign },
          { id: 'agent', label: 'Agent', value: (r) => r.agent },
          {
            id: 'result',
            label: 'Outcome',
            value: (r) => (r.answered ? 'Answered' : 'Unanswered'),
            render: (r) => (
              <Status tone={r.answered ? 'good' : 'warn'}>{r.answered ? 'Answered' : 'Unanswered'}</Status>
            ),
          },
          {
            id: 'duration',
            label: 'Duration',
            value: (r) => r.seconds,
            render: (r) => (r.seconds ? `${Math.floor(r.seconds / 60)}m ${r.seconds % 60}s` : '—'),
          },
        ]}
      />
      <div className="overview-aux">
        <section className="panel">
          <div className="section-title">
            <ShieldCheck />
            <h2>Compliance</h2>
          </div>
          <p>Consent decisions are unavailable for this call fixture.</p>
        </section>
        <section className="panel">
          <div className="section-title">
            <SlidersHorizontal />
            <h2>Configuration changes</h2>
          </div>
          <p>Sign in with audit permission to inspect recorded changes.</p>
        </section>
        <section className="panel">
          <div className="section-title">
            <Check />
            <h2>System health</h2>
          </div>
          <Link className="text-link" to="/foundation">
            Inspect foundation probes
            <ArrowRight />
          </Link>
        </section>
      </div>
    </div>
  )
}
