import { useCallback, useEffect, useRef, useState } from 'react'
import { Registerer, RegistererState, SessionState, UserAgent, type Invitation } from 'sip.js'
import { SessionDescriptionHandler } from 'sip.js/lib/platform/web'
import type { BrowserPhoneDetails } from '../management/browserPhone'

export type ListenPhoneState = 'off' | 'connecting' | 'ready' | 'listening' | 'failed'

/**
 * The supervisor's listening phone. It registers the supervisor's own softphone extension and answers, by itself, only the
 * call that the Listen button asked the call server for (its caller name starts with "Listening"). The call is receive-only:
 * the microphone is switched off at once, so nobody on the agent's call can hear the supervisor. Any other ring is declined.
 */
export function useListenPhone(details: BrowserPhoneDetails | undefined, enabled: boolean) {
  const [state, setState] = useState<ListenPhoneState>('off')
  const [problem, setProblem] = useState('')
  const [agent, setAgent] = useState<string | null>(null)
  const session = useRef<Invitation | null>(null)
  const server = enabled && details?.available ? details.server : null
  const username = details?.username ?? null
  const password = details?.password ?? null

  useEffect(() => {
    if (!server || !username || !password) { setState('off'); return }
    const uri = UserAgent.makeURI('sip:' + username + '@' + window.location.hostname)
    if (!uri) { setState('failed'); setProblem('The listening phone address is not valid.'); return }
    const audio = new Audio()
    audio.autoplay = true
    let stopped = false
    setState('connecting'); setProblem('')

    const ua = new UserAgent({
      uri, transportOptions: { server }, authorizationUsername: username, authorizationPassword: password, logLevel: 'error',
      sessionDescriptionHandlerFactoryOptions: { peerConnectionConfiguration: { iceServers: [{ urls: 'stun:' + window.location.hostname + ':3478' }] } },
      delegate: {
        onInvite: (invitation) => {
          const name = invitation.remoteIdentity.displayName ?? ''
          if (stopped || session.current || !name.startsWith('Listening')) { void invitation.reject({ statusCode: 486 }).catch(() => undefined); return }
          session.current = invitation
          invitation.stateChange.addListener((next) => {
            if (stopped || session.current !== invitation) return
            if (next === SessionState.Established) {
              const handler = invitation.sessionDescriptionHandler
              if (handler instanceof SessionDescriptionHandler) {
                const stream = new MediaStream()
                handler.peerConnection?.getReceivers().forEach((receiver) => { if (receiver.track) stream.addTrack(receiver.track) })
                // Listen only: the supervisor's microphone never carries sound.
                handler.peerConnection?.getSenders().forEach((sender) => { if (sender.track) sender.track.enabled = false })
                audio.srcObject = stream
                void audio.play().catch(() => undefined)
              }
              setAgent(name.replace(/^Listening:\s*/, '') || 'the agent')
              setState('listening')
            } else if (next === SessionState.Terminated) {
              audio.srcObject = null
              session.current = null
              setAgent(null)
              if (!stopped) setState('ready')
            }
          })
          void invitation.accept({ sessionDescriptionHandlerOptions: { constraints: { audio: true, video: false } } })
            .catch(() => { setProblem('The microphone was blocked, so the call could not be joined. Allow it in the browser and try again.') })
        },
      },
    })
    const registerer = new Registerer(ua, { expires: 300 })
    registerer.stateChange.addListener((next) => {
      if (stopped) return
      if (next === RegistererState.Registered) { setState((current) => (current === 'listening' ? current : 'ready')); setProblem('') }
      if (next === RegistererState.Unregistered) setState((current) => (current === 'listening' ? current : 'connecting'))
    })
    const connect = async () => {
      await ua.start()
      for (let attempt = 1; !stopped; attempt++) {
        try { await registerer.register(); return } catch {
          if (attempt >= 8) throw new Error('register')
          await new Promise((resolve) => window.setTimeout(resolve, 3000))
        }
      }
    }
    connect().catch(() => { if (!stopped) { setState('failed'); setProblem('The listening phone could not reach the call server.') } })
    return () => {
      stopped = true
      session.current = null
      audio.srcObject = null
      setAgent(null)
      void ua.stop().catch(() => undefined)
    }
  }, [server, username, password])

  const stop = useCallback(() => {
    const current = session.current
    if (current && current.state === SessionState.Established) void current.bye().catch(() => undefined)
  }, [])

  return { state, problem, agent, stop }
}
