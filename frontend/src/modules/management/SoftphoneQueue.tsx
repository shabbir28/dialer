import { useEffect, useRef } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

type QueueCall = { id: number; queue: string; number: string | null; waiting_seconds: number }
type QueueState = { receives: boolean; total: number; calls: QueueCall[] }

/**
 * Calls waiting in a queue, oldest first. The agent does not see the list: as soon as the phone is free (the last call is over and
 * its disposition saved) the oldest waiting call is connected by itself. Refreshes every few seconds.
 */
export function SoftphoneQueue({ org, auto = false, onTake }: {
  org: number
  /** The phone is free: not on a call, not in wrap-up, not paused, and able to receive. The oldest waiting call is taken. */
  auto?: boolean
  /** A call was just taken: the ring that follows is that call and is connected without an Answer press. */
  onTake?: () => void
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
  useEffect(() => {
    if (!auto || nextId === undefined || take.isPending) return
    // A short, slightly random pause: the last call's wrap-up settles first, and agents who are free together do not all grab the same call.
    const timer = window.setTimeout(() => {
      tried.current.set(nextId, Date.now())
      take.mutate(nextId)
    }, 1200 + Math.floor(Math.random() * 800))
    return () => window.clearTimeout(timer)
  }, [auto, nextId, take.isPending]) // eslint-disable-line react-hooks/exhaustive-deps
  return null
}
