import { useEffect, useRef, useState } from 'react'
import { Check, ListOrdered, PhoneIncoming, X } from 'lucide-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

type QueueCall = { id: number; queue: string; number: string | null; waiting_seconds: number }
type QueueState = { receives: boolean; total: number; calls: QueueCall[] }

/**
 * Calls waiting in a queue, oldest first. The agent does not see the list: as soon as the phone is free (the last call is over and
 * its disposition saved) the oldest waiting call is connected by itself. Refreshes every few seconds.
 */
export function SoftphoneQueue({ org, auto = false, onTake, manual = false, ready = false, incoming, ringing }: {
  org: number
  /** The phone is free: not on a call, not in wrap-up, not paused, and able to receive. The oldest waiting call is taken. */
  auto?: boolean
  /** A call was just taken: the ring that follows is that call and is connected without an Answer press. */
  onTake?: () => void
  /** A validator: the waiting calls are listed on a card and each one is accepted or rejected by hand, never taken by itself. */
  manual?: boolean
  /** The phone can take a call now (the Accept button is enabled). */
  ready?: boolean
  /** Another call rings while the agent is on a call: it is shown here, and accepted (the current call ends) or rejected. */
  incoming?: { from: string; busy: boolean; onAccept: () => void; onReject: () => void }
  /** A call that is ringing this phone right now: its entry in the list answers or declines that ring instead of taking it from the queue. */
  ringing?: { from: string; onAccept: () => void; onReject: () => void }
}) {
  const { session } = useWorkspace()
  const queue = useQuery({
    // Keeps looking while the phone's tab is in the background, so a free agent working in another tab still gets the next call.
    queryKey: ['softphone-queue', org, session?.id], refetchInterval: 2000, refetchIntervalInBackground: true,
    queryFn: ({ signal }) => apiRequest<QueueState>('/api/v1/organizations/' + org + '/softphone/queue', { signal }).then(result => result.data),
  })
  const client = useQueryClient()
  // Taking a call moves the customer out of the queue and rings this agent's own extension.
  const take = useMutation({
    mutationFn: (id: number) => { onTake?.(); return apiRequest('/api/v1/organizations/' + org + '/softphone/queue/' + id + '/take', { method: 'POST' }) },
    onSettled: () => { void client.invalidateQueries({ queryKey: ['softphone-queue', org] }) },
  })
  // A call that could not be taken is not tried again for a while, so a refusal never turns into a request every two seconds.
  const tried = useRef(new Map<number, number>())
  const next = queue.data?.receives ? queue.data.calls.find(call => (tried.current.get(call.id) ?? 0) < Date.now() - 10_000) : undefined
  const nextId = next?.id
  const [rejected, setRejected] = useState<number[]>([])
  useEffect(() => {
    if (manual || !auto || nextId === undefined || take.isPending) return
    // A short, slightly random pause: the last call's wrap-up settles first, and agents who are free together do not all grab the same call.
    const timer = window.setTimeout(() => {
      tried.current.set(nextId, Date.now())
      take.mutate(nextId)
    }, 1200 + Math.floor(Math.random() * 800))
    return () => window.clearTimeout(timer)
  }, [manual, auto, nextId, take.isPending]) // eslint-disable-line react-hooks/exhaustive-deps
  if (!manual && !incoming) return null
  // The call that is already shown as "waiting" above is not listed a second time.
  const same = (value: string | null | undefined) => (value ?? '').replace(/\D/g, '')
  const waiting = (queue.data?.calls ?? []).filter(call => !rejected.includes(call.id) && !(incoming && same(call.number) !== '' && same(call.number) === same(incoming.from)))
  return (
    <aside className="phone-notes phone-queue" aria-label="Queue">
      <header>
        <ListOrdered aria-hidden="true" size={18} />
        <h2>Queue</h2>
        <small role="status">{waiting.length} waiting</small>
      </header>
      {incoming && (
        <div className="phone-waiting" role="alert">
          <p><PhoneIncoming size={15} /><span>Another call is waiting</span><strong>{incoming.from}</strong></p>
          <div className="phone-waiting-actions">
            <button type="button" className="phone-accept-waiting" title="Accepting ends the call you are on" disabled={incoming.busy} onClick={incoming.onAccept}><Check size={14} />Accept &amp; end current</button>
            <button type="button" className="phone-reject-waiting" onClick={incoming.onReject}><X size={14} />Reject</button>
          </div>
        </div>
      )}
      {!manual ? null : waiting.length === 0 ? <p>No calls are waiting. A call rings here first; you accept or reject it.</p> : (
        <ul className="phone-queue-list">
          {waiting.map(call => {
            const here = !!ringing && same(call.number) !== '' && same(call.number) === same(ringing.from)
            return (
              <li key={call.id}>
                <span><b>{call.number ?? 'Unknown number'}</b><small>{here ? 'ringing you now' : call.queue + ' · waiting ' + call.waiting_seconds + 's'}</small></span>
                <span className="phone-queue-actions">
                  <button type="button" className="phone-call" disabled={here ? false : !ready || take.isPending} onClick={() => (here ? ringing.onAccept() : take.mutate(call.id))}><Check size={14} />Accept</button>
                  <button type="button" className="phone-hangup" onClick={() => (here ? ringing.onReject() : setRejected(list => [...list, call.id]))}><X size={14} />Reject</button>
                </span>
              </li>
            )
          })}
        </ul>
      )}
    </aside>
  )
}
