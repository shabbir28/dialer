import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { EmptyState, ErrorState, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import './realtime.css'
import './summary.css'

type Mode = 'all' | 'auto' | 'manual' | 'inbound'
interface Row {
  id: number; name: string; code: string; kind: Mode; settings: Record<string, string>; dialable_leads: number; leads_in_hopper: number; calls_today: number
  dropped_answered: string; dropped_percent: number; agents: { logged_in: number; in_calls: number; paused: number }
}
interface Summary { as_of: string; campaigns: Row[] }
const MODES: [Mode, string][] = [['all', 'SHOW ALL CAMPAIGNS'], ['auto', 'AUTO-DIAL ONLY'], ['manual', 'MANUAL ONLY'], ['inbound', 'INBOUND ONLY']]
const SPEEDS: [string, string, number][] = [['STOP', 'stop', 0], ['SLOW', 'slow', 40000], ['GO', 'go', 4000]]

/** VICIdial's Real-Time Campaign Summary: every campaign's dial settings and live numbers, refreshed on STOP / SLOW / GO. */
export function CampaignSummary() {
  const { orgId } = useWorkspace()
  const [mode, setMode] = useState<Mode>('all')
  const [speed, setSpeed] = useState('go')
  const interval = SPEEDS.find((s) => s[1] === speed)![2]
  const query = useQuery({
    queryKey: ['campaign-summary', orgId, mode], enabled: !!orgId, refetchInterval: interval || false,
    queryFn: async ({ signal }) => (await apiRequest<Summary>('/api/v1/organizations/' + orgId + '/monitoring/campaign-summary?mode=' + mode, { signal })).data,
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="rt-page" aria-label="Real-time campaign summary">
      <section className="rt-bar">
        <Link className="rt-back" to="/monitoring">← Real-Time Main Report</Link>
        <h1 className="rt-title">Real-Time Campaign Summary</h1>
        <span className="rt-spacer" />
        {SPEEDS.map(([label, key]) => <button key={key} type="button" className={'rt-reload' + (speed === key ? ' is-on' : '')} onClick={() => setSpeed(key)}>{label}</button>)}
        <button type="button" className="rt-reload" onClick={() => void query.refetch()} disabled={query.isFetching}>RELOAD NOW</button>
      </section>
      <section className="rt-options">
        <nav className="rt-quick" aria-label="Campaign types">
          {MODES.map(([key, label]) => <button key={key} type="button" className={mode === key ? 'is-on' : ''} onClick={() => setMode(key)}>{label}</button>)}
        </nav>
      </section>
      {query.isPending ? <Skeleton /> : query.isError ? <ErrorState message={query.error.message} retry={() => void query.refetch()} />
        : query.data.campaigns.length === 0 ? <EmptyState title="No campaigns of this type" />
        : query.data.campaigns.map((c) => <CampaignBlock key={c.id} c={c} at={query.data.as_of} />)}
    </div>
  )
}

function CampaignBlock({ c, at }: { c: Row; at: string }) {
  const s = c.settings
  const cell = (label: string, value: string | number) => <div key={label}><dt>{label}:</dt><dd>{value === '' ? '—' : value}</dd></div>
  return (
    <section className="cs-block" aria-label={'Campaign ' + c.code}>
      <h2 className="cs-title"><Link to={'/campaigns'}>{c.code}</Link> - {c.name}</h2>
      <dl className="cs-grid">
        {cell('DIAL LEVEL', s.dial_level!)}{cell('TRUNK SHORT/FILL', '/ 0')}{cell('FILTER', s.filter!)}{cell('TIME', new Date(at).toLocaleString())}
        {cell('MAX LEVEL', s.max_level!)}{cell('DROPPED MAX', s.dropped_max!)}{cell('TARGET DIFF', s.target_diff!)}{cell('INTENSITY', s.intensity!)}
        {cell('DIAL TIMEOUT', s.dial_timeout!)}{cell('TAPER TIME', s.taper_time!)}{cell('LOCAL TIME', s.local_time!)}{cell('AVAIL ONLY', s.avail_only!)}
        {cell('DIALABLE LEADS', c.dialable_leads)}{cell('CALLS TODAY', c.calls_today)}{cell('AVG AGENTS', c.agents.logged_in)}{cell('DIAL METHOD', s.dial_method!)}
        {cell('HOPPER LEVEL', s.hopper_level!)}{cell('DROPPED / ANSWERED', c.dropped_answered)}{cell('DL DIFF', 0)}{cell('STATUSES', s.statuses!)}
        {cell('LEADS IN HOPPER', c.leads_in_hopper)}{cell('DROPPED PERCENT', c.dropped_percent + '%')}{cell('DIFF', '0.00%')}{cell('ORDER', s.order!)}
      </dl>
      <p className="cs-live">
        {c.agents.logged_in === 0 ? 'NO AGENTS LOGGED IN' : c.agents.logged_in + ' AGENTS LOGGED IN · ' + c.agents.in_calls + ' IN CALLS · ' + c.agents.paused + ' PAUSED'}
        {' · '}{c.agents.in_calls === 0 ? 'NO AGENTS ON CALLS' : ''}
      </p>
    </section>
  )
}
