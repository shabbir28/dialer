import type { UseQueryResult } from '@tanstack/react-query'
import { RefreshCw } from 'lucide-react'
import { Button, ErrorState, Status } from '../../ui'

export type TrunkHealthData = {
  trunks: { name: string; code: string | null; host: string | null; port: number | null; status: string | null; latency_ms: number | null; reachable: boolean | null }[]
  errors: { at: string; direction: 'inbound' | 'outbound'; trunk: string; result: string; seconds: number; number: string | null }[]
  checked_at: string
}

const when = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'medium' })

/** Latency of a trunk in milliseconds, as measured by one SIP OPTIONS probe. */
export function latencyLabel(health: TrunkHealthData | undefined, name: string) {
  const trunk = health?.trunks.find(item => item.name === name)
  if (!trunk || trunk.reachable === null) return '—'
  return trunk.reachable && trunk.latency_ms !== null ? trunk.latency_ms + ' ms' : 'No answer'
}

/** Trunk latency and the recent calls that did not connect, read-only. */
export function TrunkHealthPanel({ health }: { health: UseQueryResult<{ data: TrunkHealthData }> }) {
  const data = health.data?.data
  return (
    <section className="panel trunk-health" aria-label="Trunk health">
      <header className="panel-heading">
        <h2>Trunk health and call errors</h2>
        <Button disabled={health.isFetching} onClick={() => void health.refetch()}>{health.isFetching ? 'Checking…' : 'Check now'}</Button>
      </header>
      {health.isError && <ErrorState message="Could not read trunk health." retry={() => void health.refetch()} />}
      {data && <>
        <table className="data-table">
          <caption className="sr-only">Trunk latency</caption>
          <thead><tr><th>Trunk</th><th>Address</th><th>Latency</th><th>Status</th><th><span className="sr-only">Refresh</span></th></tr></thead>
          <tbody>
            {data.trunks.length === 0 && <tr><td colSpan={5}>No trunks configured.</td></tr>}
            {data.trunks.map(trunk => <tr key={trunk.name}>
              <td>{trunk.name}</td>
              <td>{trunk.host ? trunk.host + ':' + trunk.port : '—'}</td>
              <td>{trunk.reachable === null ? 'Not measured (UDP only)' : trunk.reachable && trunk.latency_ms !== null ? trunk.latency_ms + ' ms' : 'No answer'}</td>
              <td>{trunk.reachable === null ? '—' : <Status tone={trunk.reachable ? 'good' : 'warn'}>{trunk.reachable ? 'Reachable' : 'Not answering'}</Status>}</td>
              <td>
                <button type="button" className="btn btn-secondary" aria-label={'Refresh ' + trunk.name} title="Check this trunk again" disabled={health.isFetching} onClick={() => void health.refetch()}>
                  <RefreshCw size={14} className={health.isFetching ? 'refresh-spin' : ''} aria-hidden="true" />
                </button>
              </td>
            </tr>)}
          </tbody>
        </table>
        <h3>Recent call errors</h3>
        <table className="data-table">
          <caption className="sr-only">Calls on a trunk that did not connect</caption>
          <thead><tr><th>Time</th><th>Direction</th><th>Trunk</th><th>Number</th><th>Result</th><th>Seconds</th></tr></thead>
          <tbody>
            {data.errors.length === 0 && <tr><td colSpan={6}>No failed calls on a trunk were found in the call log.</td></tr>}
            {data.errors.map((error, index) => <tr key={error.at + index}>
              <td>{when.format(new Date(error.at))}</td><td>{error.direction === 'inbound' ? 'Inbound' : 'Outbound'}</td>
              <td>{error.trunk}</td><td>{error.number ?? '—'}</td><td>{error.result}</td><td>{error.seconds}</td>
            </tr>)}
          </tbody>
        </table>
        <p className="text-muted">Latency is one SIP OPTIONS probe to the trunk (no call is placed). Errors come from the call server's call log. Checked {when.format(new Date(data.checked_at))}.</p>
      </>}
    </section>
  )
}
