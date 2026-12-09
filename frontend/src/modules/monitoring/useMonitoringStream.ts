import { useEffect, useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { Snapshot } from './Monitor'

export type StreamState = 'connecting' | 'live' | 'offline' | 'denied' | 'unavailable'

/**
 * Subscribes to the organization's private Reverb monitoring channel and calls `onChange`
 * whenever the server broadcasts `monitoring.changed`. Calls are throttled so a busy floor
 * produces at most one refresh per `minIntervalMs`, with a trailing call so the last change is never lost.
 */
export function useMonitoringStream(onChange: () => void, { enabled = true, minIntervalMs = 2000 } = {}): StreamState {
  const { orgId, session } = useWorkspace()
  const path = '/api/v1/organizations/' + orgId + '/monitoring'
  // The snapshot carries the stream address. It is read once; the socket tells us when anything changes.
  const snapshot = useQuery({
    queryKey: ['monitoring', session?.id, orgId],
    enabled: enabled && !!orgId && !!session,
    queryFn: ({ signal }) => apiRequest<Snapshot>(path + '/snapshot', { signal }),
    staleTime: Infinity,
  })
  const stream = snapshot.data?.data.stream ?? null
  const [state, setState] = useState<StreamState>('connecting')
  const latest = useRef(onChange)
  latest.current = onChange

  useEffect(() => {
    if (!enabled) return
    if (snapshot.isSuccess && !stream) setState('unavailable')
    if (snapshot.isError) setState('offline')
  }, [enabled, snapshot.isSuccess, snapshot.isError, stream])

  useEffect(() => {
    if (!enabled || !stream || !orgId || !session) return
    let disposed = false
    let last = 0
    let pending: ReturnType<typeof setTimeout> | undefined
    const fire = () => {
      if (disposed) return
      last = Date.now()
      pending = undefined
      latest.current()
    }
    const changed = () => {
      if (disposed || pending) return
      const wait = minIntervalMs - (Date.now() - last)
      if (wait <= 0) fire()
      else pending = setTimeout(fire, wait)
    }
    const authRequests = new AbortController()
    const secure = location.protocol === 'https:'
    setState('connecting')
    const client = new Pusher(stream.app_key, {
      cluster: 'local',
      wsHost: secure ? location.hostname : '127.0.0.1',
      wsPort: stream.port,
      wssPort: Number(location.port || '443'),
      forceTLS: secure,
      enabledTransports: ['ws'],
      disableStats: true,
      channelAuthorization: {
        customHandler: async (params, callback) => {
          try {
            const { data } = await apiRequest<{ auth: string }>(path + '/subscriptions', {
              method: 'POST',
              body: JSON.stringify({ socket_id: params.socketId, channel_name: params.channelName }),
              signal: authRequests.signal,
            })
            if (!disposed) callback(null, data)
          } catch {
            if (!disposed) callback(new Error('Subscription denied.'), null)
          }
        },
      },
    })
    const echo = new Echo({ broadcaster: 'reverb', key: stream.app_key, client, withoutInterceptors: true })
    client.connection.bind('state_change', ({ current }: { current: string }) => {
      if (disposed || current === 'connected') return
      setState(current === 'connecting' ? 'connecting' : 'offline')
    })
    echo
      .private(stream.channel)
      .subscribed(() => {
        if (disposed) return
        setState('live')
        fire() // catch up on anything missed while connecting
      })
      .listen('.monitoring.changed', changed)
      .error(() => { if (!disposed) setState('denied') })
    return () => {
      disposed = true
      if (pending) clearTimeout(pending)
      authRequests.abort()
      echo.disconnect()
    }
  }, [enabled, stream?.app_key, stream?.port, stream?.channel, orgId, session?.id, path, minIntervalMs])

  return enabled ? state : 'unavailable'
}
