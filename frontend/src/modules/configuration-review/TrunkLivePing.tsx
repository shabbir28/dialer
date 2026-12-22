import { useEffect, useRef, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import './trunk-ping.css'

interface TrunkPing { name: string; status: 'up' | 'down' | 'unsupported'; ms: number | null; sip_ms: number | null }
interface PingData { pings: TrunkPing[]; checked_at: string }
const HISTORY = 20

/** A live ping of every trunk's server, every 2 seconds while the trunk list is open. Returns a renderer for the Ping column. */
export function useTrunkPing(base: string, enabled: boolean) {
  const query = useQuery<PingData>({
    queryKey: ['trunk-ping', base],
    enabled,
    refetchInterval: 2000,
    retry: false,
    queryFn: ({ signal }) => apiRequest<PingData>(base + '/carrier-assets/ping', { signal }).then((r) => r.data),
  })
  const history = useRef(new Map<string, (number | null)[]>())
  useEffect(() => {
    for (const p of query.data?.pings ?? []) {
      if (p.status !== 'unsupported') history.current.set(p.name, [...(history.current.get(p.name) ?? []), p.ms].slice(-HISTORY))
    }
  }, [query.data])
  return (name: string): ReactNode => {
    const now = query.data?.pings.find((p) => p.name === name)
    if (!now) return <span className="tp-wait">{query.isError ? 'Not available' : 'Checking…'}</span>
    if (now.status === 'unsupported') return <span className="tp-wait">Needs a public IPv4</span>
    const last = history.current.get(name) ?? [],
      answered = last.filter((v): v is number => v !== null)
    return (
      <span className={'tp-ping ' + (now.status === 'up' ? 'up' : 'down')} title="Ping (ICMP) of the trunk's server; the SIP line is a SIP OPTIONS ping to its port">
        <i aria-hidden="true" />
        <b>{now.status === 'up' ? now.ms?.toFixed(1) + ' ms' : 'No answer'}</b>
        <small>{answered.length > 0 ? 'avg ' + (answered.reduce((a, v) => a + v, 0) / answered.length).toFixed(1) + ' ms · ' : ''}lost {last.length - answered.length}/{last.length}</small>
        {now.status === 'up' && <small className={now.sip_ms === null ? 'off' : ''}>{now.sip_ms === null ? 'SIP: no reply to OPTIONS' : 'SIP ' + now.sip_ms.toFixed(1) + ' ms'}</small>}
      </span>
    )
  }
}
