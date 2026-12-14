import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { EmptyState, ErrorState, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { todayIn } from '../reports/ReportLayout'
import './realtime.css'
import './summary.css'

type Cell = string | number | null
interface Section { title: string; columns: { key: string; label: string }[]; rows: Record<string, Cell>[]; totals: Record<string, Cell> | null }
interface Result { sections: Section[] }
const TYPES = [
  { key: 'disposition', label: 'Disposition Totals', report: 'outbound-calling', section: 1 },
  { key: 'agent-totals', label: 'Agent Performance Totals', report: 'agent-performance', section: 0 },
  { key: 'agent-rates', label: 'Agent Performance Rates', report: 'agent-time', section: 0 },
  { key: 'team-totals', label: 'Team Performance Totals', report: 'team-performance', section: 0 },
] as const
const seconds = (hms: Cell | undefined) => { const [h = 0, m = 0, s = 0] = String(hms ?? '0:0:0').split(':').map(Number); return h * 3600 + m * 60 + s }

/** VICIdial's Real-Time Whiteboard Report: today's totals and rates, refreshed on its own. */
export function Whiteboard() {
  const { orgId } = useWorkspace()
  const [type, setType] = useState<(typeof TYPES)[number]['key']>('disposition')
  const [campaign, setCampaign] = useState('')
  const [refresh, setRefresh] = useState(30000)
  const kind = TYPES.find((t) => t.key === type)!
  const base = '/api/v1/organizations/' + orgId
  const campaigns = useQuery({ queryKey: ['wb-campaigns', orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base + '/campaigns', signal) })
  const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
  const query = useQuery({
    queryKey: ['whiteboard', orgId, type, campaign], enabled: !!orgId, refetchInterval: refresh || false,
    queryFn: async ({ signal }) => {
      const day = todayIn(tz)
      return (await apiRequest<Result>(base + '/reports/vicidial/' + kind.report, { method: 'POST', signal,
        body: JSON.stringify({ from: day, to: day, timezone: tz, ...(campaign ? { campaign_ids: [Number(campaign)] } : {}) }) })).data
    },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  let section = query.data?.sections[kind.section]
  if (section && type === 'agent-rates') {
    const rows = section.rows.map((r) => {
      const hours = seconds(r.logged) / 3600
      return { agent: r.agent ?? null, logged: r.logged ?? null, calls: r.calls ?? null, calls_hour: hours > 0 ? Number((Number(r.calls ?? 0) / hours).toFixed(1)) : 0,
        talk_percent: seconds(r.logged) > 0 ? Number((100 * seconds(r.talk) / seconds(r.logged)).toFixed(1)) : 0 }
    })
    section = { title: 'Agent rates today', columns: [{ key: 'agent', label: 'Agent' }, { key: 'logged', label: 'Signed in' }, { key: 'calls', label: 'Calls' }, { key: 'calls_hour', label: 'Calls / hour' }, { key: 'talk_percent', label: 'Talk %' }], rows, totals: null }
  }
  return (
    <div className="rt-page" aria-label="Real-time whiteboard">
      <section className="rt-bar">
        <Link className="rt-back" to="/monitoring">← Real-Time Main Report</Link>
        <h1 className="rt-title">Real-Time Whiteboard Report</h1>
      </section>
      <section className="rt-options wb-form">
        <label className="rt-inline">Report Type
          <select value={type} onChange={(e) => setType(e.target.value as typeof type)}>{TYPES.map((t) => <option key={t.key} value={t.key}>{t.label}</option>)}</select></label>
        <label className="rt-inline">Campaigns
          <select value={campaign} onChange={(e) => setCampaign(e.target.value)}>
            <option value="">-- ALL CAMPAIGNS --</option>{campaigns.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select></label>
        <label className="rt-inline">Refresh
          <select value={refresh} onChange={(e) => setRefresh(Number(e.target.value))}>
            <option value={0}>stopped</option><option value={10000}>10 s</option><option value={30000}>30 s</option><option value={60000}>60 s</option>
          </select></label>
        <button type="button" className="rt-reload" onClick={() => void query.refetch()} disabled={query.isFetching}>RELOAD NOW</button>
      </section>
      {query.isPending ? <Skeleton /> : query.isError ? <ErrorState message={query.error.message} retry={() => void query.refetch()} />
        : !section ? <EmptyState title="Nothing to show yet" /> : (
          <section className="rt-table">
            <table className="wb-table">
              <caption>{section.title}</caption>
              <thead><tr>{section.columns.map((c) => <th key={c.key}>{c.label}</th>)}</tr></thead>
              <tbody>
                {section.rows.length === 0 && <tr><td colSpan={section.columns.length}>No calls today</td></tr>}
                {section.rows.map((r, i) => <tr key={i}>{section.columns.map((c) => <td key={c.key}>{r[c.key] ?? ''}</td>)}</tr>)}
              </tbody>
              {section.totals && <tfoot><tr>{section.columns.map((c) => <td key={c.key}>{section.totals![c.key] ?? ''}</td>)}</tr></tfoot>}
            </table>
          </section>
        )}
    </div>
  )
}
