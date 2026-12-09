import { useId, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  Activity,
  ArrowRight,
  CalendarDays,
  Check,
  Clock3,
  FlaskConical,
  Layers3,
  ShieldCheck,
  Signal,
  SlidersHorizontal,
} from 'lucide-react'
import {
  fixtureAgents,
  fixtureCampaigns,
  fixtureDates,
  summarizeCalls,
  type FixtureDate,
} from './operations-fixture'
import { useWorkspace } from './workspace-context'
import { LiveDashboard } from './DashboardLive'
import { CallTraffic } from './CallTraffic'
import { AgentDistribution } from './AgentDistribution'
import { DataTable } from './DataTable'
import { Pagination, usePaged } from './Pagination'
import { PageHeader, Select, Status, Tabs } from './ui'

function dateLabel(date: string) {
  return new Intl.DateTimeFormat('en', {
    timeZone: 'UTC',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(new Date(date + 'T00:00:00Z'))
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
  if (session) return <LiveDashboard />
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
            name: 'Total calls',
            value: data.rows.length,
            caption: 'In the selected day',
          },
          {
            name: 'Answer rate',
            value: data.rate + '%',
            caption: `${data.answered} answered calls`,
          },
          {
            name: 'Active agents',
            value: data.agents,
            caption: 'Agents with calls this day',
          },
          { name: 'Campaigns', value: data.campaigns, caption: 'With calls this day' },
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
              Calls per hour · UTC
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
                    <small>{count} calls</small>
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
            Sample data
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
                <small>{data.rows.filter((r) => r.agent === a).length} calls</small>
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
