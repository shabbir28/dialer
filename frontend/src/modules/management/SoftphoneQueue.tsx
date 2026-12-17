import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PhoneIncoming } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

type QueueCall = { id: number; queue: string; number: string | null; waiting_seconds: number }
type QueueState = { receives: boolean; total: number; calls: QueueCall[] }
const clock = (seconds: number) => Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')

/** Calls waiting in a queue, oldest first, beside the phone. Refreshes every few seconds; the wait ticks every second between refreshes. */
export function SoftphoneQueue({ org, busy = false, onEndCurrent, takeNow = null, onTaken, onTake }: {
  org: number
  /** The agent pressed Answer: the call that rings next is that call. */
  onTake?: () => void
  /** The agent is on a call right now: a waiting call can then only be taken by ending the current one. */
  busy?: boolean
  onEndCurrent?: (id: number) => void
  /** A waiting call the agent chose to connect after ending the current call; the phone is ready for it now. */
  takeNow?: number | null
  onTaken?: () => void
}) {
  const { session } = useWorkspace()
  const queue = useQuery({
    queryKey: ['softphone-queue', org, session?.id], refetchInterval: 2000,
    queryFn: ({ signal }) => apiRequest<QueueState>('/api/v1/organizations/' + org + '/softphone/queue', { signal }).then(result => result.data),
  })
  const client = useQueryClient()
  // Taking a call moves the customer out of the queue and rings this agent's own extension.
  const take = useMutation({
    mutationFn: (id: number) => { onTake?.(); return apiRequest('/api/v1/organizations/' + org + '/softphone/queue/' + id + '/take', { method: 'POST' }) },
    onSettled: () => { void client.invalidateQueries({ queryKey: ['softphone-queue', org] }) },
  })
  const hangUp = useMutation({
    mutationFn: (id: number) => apiRequest('/api/v1/organizations/' + org + '/softphone/queue/' + id + '/hangup', { method: 'POST' }),
    onSettled: () => { void client.invalidateQueries({ queryKey: ['softphone-queue', org] }) },
  })
  useEffect(() => {
    if (takeNow === null) return
    take.mutate(takeNow, { onSettled: () => onTaken?.() })
  }, [takeNow]) // eslint-disable-line react-hooks/exhaustive-deps
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [])
  const fetchedAt = queue.dataUpdatedAt || now
  const waited = (call: QueueCall) => call.waiting_seconds + Math.max(0, Math.floor((now - fetchedAt) / 1000))
  const data = queue.data
  return (
    <aside className="phone-queue" aria-label="Call queue">
      <header>
        <PhoneIncoming aria-hidden="true" size={18} />
        <h2>Queue</h2>
        <span className="phone-queue-count" aria-label={(data?.total ?? 0) + ' waiting'}>{data?.total ?? 0}</span>
      </header>
      {queue.isPending ? <p className="phone-queue-note">Loading the queue…</p>
        : queue.isError ? <p className="phone-queue-note" role="alert">Could not load the queue.</p>
        : !data?.receives ? <p className="phone-queue-note">Queue calls are switched off for you.</p>
        : data.calls.length === 0 ? <p className="phone-queue-note">No calls are waiting.</p>
        : <ol className="phone-queue-list">
          {data.calls.map(call => <li key={call.id}>
            <span><strong>{call.queue}</strong><small>{call.number ?? 'Number hidden'}</small></span>
            <time aria-label={'Waiting ' + waited(call) + ' seconds'}>{clock(waited(call))}</time>
            <div className="phone-queue-actions">
              {busy
                ? <button type="button" className="phone-queue-swap" disabled={take.isPending || hangUp.isPending} onClick={() => onEndCurrent?.(call.id)}>End current call and connect</button>
                : <button type="button" className="phone-queue-take" disabled={take.isPending || hangUp.isPending} onClick={() => take.mutate(call.id)}>Answer</button>}
              <button type="button" className="phone-queue-drop" disabled={take.isPending || hangUp.isPending} onClick={() => hangUp.mutate(call.id)}>Hang up</button>
            </div>
          </li>)}
        </ol>}
      {hangUp.isError && <small className="phone-queue-note" role="alert">{hangUp.error instanceof Error ? hangUp.error.message : 'The call could not be hung up.'}</small>}
      {take.isError && <small className="phone-queue-note" role="alert">{take.error instanceof Error ? take.error.message : 'The call could not be taken.'}</small>}
      {data?.receives && data.total > data.calls.length && <small className="phone-queue-note">Showing the first {data.calls.length} of {data.total}.</small>}
    </aside>
  )
}
