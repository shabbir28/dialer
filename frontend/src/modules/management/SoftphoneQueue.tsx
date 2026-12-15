import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PhoneIncoming } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

type QueueCall = { id: number; queue: string; number: string | null; waiting_seconds: number }
type QueueState = { receives: boolean; total: number; calls: QueueCall[] }
const clock = (seconds: number) => Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')

/** Calls waiting in a queue, oldest first, beside the phone. Refreshes every few seconds; the wait ticks every second between refreshes. */
export function SoftphoneQueue({ org }: { org: number }) {
  const { session } = useWorkspace()
  const queue = useQuery({
    queryKey: ['softphone-queue', org, session?.id], refetchInterval: 5000,
    queryFn: ({ signal }) => apiRequest<QueueState>('/api/v1/organizations/' + org + '/softphone/queue', { signal }).then(result => result.data),
  })
  const client = useQueryClient()
  // Taking a call moves the customer out of the queue and rings this agent's own extension.
  const take = useMutation({
    mutationFn: (id: number) => apiRequest('/api/v1/organizations/' + org + '/softphone/queue/' + id + '/take', { method: 'POST' }),
    onSettled: () => { void client.invalidateQueries({ queryKey: ['softphone-queue', org] }) },
  })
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
            <button type="button" className="phone-queue-take" disabled={take.isPending} onClick={() => take.mutate(call.id)}>Take call</button>
          </li>)}
        </ol>}
      {take.isError && <small className="phone-queue-note" role="alert">{take.error instanceof Error ? take.error.message : 'The call could not be taken.'}</small>}
      {data?.receives && data.total > data.calls.length && <small className="phone-queue-note">Showing the first {data.calls.length} of {data.total}.</small>}
    </aside>
  )
}
