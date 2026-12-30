import { FiltersPanel } from '../filters/FiltersModule'
import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { EmptyState, ErrorState, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import './dialer-settings.css'

interface HopperCall {
  id: number
  campaign: string
  number: string
  state: string | null
  status: 'ringing' | 'answered' | 'no_answer' | 'machine'
  disposition: string | null
  seconds: number
  placed_at: string
}
interface HopperQueue {
  campaign_id: number
  campaign: string
  lists: { id: number; name: string; active: boolean; order: string; leads: number; left: number }[]
  agents_active: number
  agents_signed_in: number
  lines: number
  next: { number: string; state: string | null; list: number }[]
  blockers: string[]
}
interface HopperResponse {
  summary: { ringing: number; target: number; answered_today: number; no_answer_today: number }
  calls: HopperCall[]
  queue: HopperQueue[]
}

const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')

function Hopper({ url }: { url: string }) {
  // The ring time of a ringing call ticks every second between the refreshes.
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [])
  const query = useQuery({
    queryKey: ['dialer-hopper', url],
    refetchInterval: 3000,
    queryFn: ({ signal }) => apiRequest<HopperResponse>(url + '/hopper', { signal }).then((r) => r.data),
  })
  if (query.isLoading) return <Skeleton />
  if (query.isError || !query.data) return <ErrorState message="Could not load the hopper." retry={() => void query.refetch()} />
  const { summary, calls, queue } = query.data
  const waiting = queue.reduce((sum, c) => sum + c.next.length, 0)
  const elapsed = Math.max(0, Math.floor((now - query.dataUpdatedAt) / 1000))
  const ringing = calls.filter((call) => call.status === 'ringing'),
    finished = calls.filter((call) => call.status !== 'ringing')
  return (
    <>
      <div className="dset-tiles">
        <div><b>{summary.ringing}</b><span>Ringing now</span></div>
        <div><b>{summary.target}</b><span>Lines now (agents × level)</span></div>
        <div><b>{waiting}</b><span>Next in line</span></div>
        <div><b>{summary.answered_today}</b><span>Answered today</span></div>
        <div><b>{summary.no_answer_today}</b><span>No answer today (NA)</span></div>
      </div>
      {queue.map((q) => (
        <section key={q.campaign_id} className="rt-hopper dset-queue" aria-label={'Leads waiting for ' + q.campaign}>
          <p className="rt-hopper-caption">
            Leads waiting · {q.campaign} · agents Active {q.agents_active} of {q.agents_signed_in} signed in · {q.lines} {q.lines === 1 ? 'line' : 'lines'}
          </p>
          {q.blockers.map((why) => <p key={why} className="dset-why" role="status">{why}</p>)}
          <table>
            <thead>
              <tr>{['LEAD LIST', 'SWITCH', 'ORDER', 'LEADS', 'NOT CALLED YET'].map((h) => <th key={h}>{h}</th>)}</tr>
            </thead>
            <tbody>
              {q.lists.length === 0 && <tr><td className="rt-hopper-empty" colSpan={5}>No lead list is attached to this campaign.</td></tr>}
              {q.lists.map((l) => (
                <tr key={l.id} className={l.active ? 'rt-answered' : ''}>
                  <td>{l.name}</td><td><span className={'dset-switch ' + (l.active ? 'on' : 'off')}>{l.active ? 'ON' : 'OFF'}</span></td><td>{l.order === 'random' ? 'Random' : 'From the top'}</td><td>{l.leads.toLocaleString()}</td><td>{l.left.toLocaleString()}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {q.next.length > 0 && (
            <table>
              <thead>
                <tr>{['NEXT IN LINE', 'CUSTOMER', 'STATE'].map((h) => <th key={h}>{h}</th>)}</tr>
              </thead>
              <tbody>
                {q.next.map((n, i) => (
                  <tr key={i}><td>#{i + 1}</td><td>{n.number}</td><td>{n.state ?? '—'}</td></tr>
                ))}
              </tbody>
            </table>
          )}
        </section>
      ))}
      <section className="rt-hopper" aria-label="Calls ringing now">
        <p className="rt-hopper-caption">Calls ringing now · dialer · {ringing.length}</p>
        <table>
          <thead>
            <tr>{['STATUS', 'CAMPAIGN', 'CUSTOMER', 'RINGING'].map((h) => <th key={h}>{h}</th>)}</tr>
          </thead>
          <tbody>
            {ringing.length === 0 && (
              <tr><td className="rt-hopper-empty" colSpan={4}>No calls are ringing.</td></tr>
            )}
            {ringing.map((call) => (
              <tr key={call.id} className="rt-ringing">
                <td>RINGING</td>
                <td>{call.campaign}</td>
                <td>{call.number}</td>
                <td>{clock(call.seconds + elapsed)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
      <section className="rt-hopper rt-hopper-done" aria-label="Recent calls">
        <p className="rt-hopper-caption">Recent calls · last hour · answered and not answered (NA)</p>
        <table>
          <thead>
            <tr>{['STATUS', 'CAMPAIGN', 'CUSTOMER', 'PLACED', 'DISPOSITION'].map((h) => <th key={h}>{h}</th>)}</tr>
          </thead>
          <tbody>
            {finished.length === 0 && (
              <tr><td className="rt-hopper-empty" colSpan={5}>No finished calls yet.</td></tr>
            )}
            {finished.map((call) => (
              <tr key={call.id} className={'rt-' + call.status}>
                <td>{call.status === 'answered' ? 'ANSWERED' : call.status === 'machine' ? 'MACHINE' : 'NO ANSWER'}</td>
                <td>{call.campaign}</td>
                <td>{call.number}</td>
                <td>{new Date(call.placed_at).toLocaleTimeString()}</td>
                <td>{call.disposition ?? '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  )
}

/** The campaign-wise dialer settings page and the live hopper. */
export function DialerSettings() {
  const { orgId } = useWorkspace(),
    [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'hopper' ? 'hopper' : 'filters'
  const url = '/api/v1/organizations/' + orgId + '/dialer-settings'
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc dset-page">
      <PageHeader title="Filters" description="Lead filters (VICIdial Filter SQL) a campaign uses as its Lead Filter, and the live hopper." />
      <nav className="sc-tabs" aria-label="Filters screens">
        <button type="button" className={tab === 'filters' ? 'on' : ''} onClick={() => setParams({})}>Filters</button>
        <button type="button" className={tab === 'hopper' ? 'on' : ''} onClick={() => setParams({ tab: 'hopper' })}>Hopper (live)</button>
      </nav>
      {tab === 'hopper' ? <Hopper url={url} /> : <FiltersPanel />}
    </div>
  )
}
