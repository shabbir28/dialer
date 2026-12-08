import { useCallback, useEffect, useRef, useState } from 'react'
import { Registerer, RegistererState, SessionState, UserAgent, type Invitation } from 'sip.js'
import { SessionDescriptionHandler } from 'sip.js/lib/platform/web'

export type BrowserPhoneDetails = { available: boolean; server: string | null; extension: string | null; username: string | null; password: string | null }
export type BrowserPhoneState = 'off' | 'connecting' | 'ready' | 'in-call' | 'failed'

/** How long after pressing Call a ring from the call server is accepted as our own call. */
const EXPECT_MS = 45_000

type Handlers = { onAnswered: () => void; onEnded: (answered: boolean) => void }

/**
 * Browser phone. It registers the signed-in member's extension with the call server over a secure WebSocket and picks
 * up only the call that the member has just asked for. Any other ring is declined.
 */
export function useBrowserPhone(details: BrowserPhoneDetails | undefined, handlers: Handlers, noiseReduction = true) {
  const [state, setState] = useState<BrowserPhoneState>('off')
  const [problem, setProblem] = useState('')
  // True once sound from the call server is actually arriving, so the page can stop its own ringing tone.
  const [heard, setHeard] = useState(false)
  const expectUntil = useRef(0)
  const session = useRef<Invitation | null>(null)
  const callbacks = useRef(handlers)
  const noise = useRef(noiseReduction)
  noise.current = noiseReduction
  callbacks.current = handlers

  const server = details?.available ? details.server : null
  const username = details?.username ?? null
  const password = details?.password ?? null

  useEffect(() => {
    if (!server || !username || !password) { setState('off'); return }
    const uri = UserAgent.makeURI('sip:' + username + '@' + window.location.hostname)
    if (!uri) { setState('failed'); setProblem('The browser phone address is not valid.'); return }
    const audio = new Audio()
    audio.autoplay = true
    let stopped = false
    setState('connecting'); setProblem('')

    const agent = new UserAgent({
      uri,
      transportOptions: { server },
      authorizationUsername: username,
      authorizationPassword: password,
      logLevel: 'error',
      // The call server's own STUN service lets the browser tell it the public address behind a home or office router;
      // without it the server would send sound to a private address and nothing would be heard.
      sessionDescriptionHandlerFactoryOptions: { peerConnectionConfiguration: { iceServers: [{ urls: 'stun:' + window.location.hostname + ':3478' }] } },
      delegate: {
        onInvite: (invitation) => {
          if (Date.now() > expectUntil.current || session.current) {
            void invitation.reject({ statusCode: 486 })
            return
          }
          expectUntil.current = 0
          session.current = invitation
          let answered = false
          let meter: number | undefined
          let meterContext: AudioContext | undefined
          setHeard(false)
          invitation.stateChange.addListener((next) => {
            if (next === SessionState.Established) {
              answered = true
              const handler = invitation.sessionDescriptionHandler
              if (handler instanceof SessionDescriptionHandler) {
                const stream = new MediaStream()
                handler.peerConnection?.getReceivers().forEach((receiver) => { if (receiver.track) stream.addTrack(receiver.track) })
                audio.srcObject = stream
                void audio.play().catch(() => undefined)
                try {
                  meterContext = new AudioContext()
                  const analyser = meterContext.createAnalyser()
                  analyser.fftSize = 512
                  meterContext.createMediaStreamSource(stream).connect(analyser)
                  const samples = new Uint8Array(analyser.fftSize)
                  meter = window.setInterval(() => {
                    analyser.getByteTimeDomainData(samples)
                    if (samples.some((sample) => Math.abs(sample - 128) > 6)) setHeard(true)
                  }, 300)
                } catch { /* the page then keeps its own tone going */ }
              }
              setState('in-call')
              callbacks.current.onAnswered()
            } else if (next === SessionState.Terminated) {
              audio.srcObject = null
              if (meter !== undefined) window.clearInterval(meter)
              void meterContext?.close().catch(() => undefined)
              session.current = null
              if (!stopped) setState('ready')
              callbacks.current.onEnded(answered)
            }
          })
          invitation.accept({ sessionDescriptionHandlerOptions: { constraints: { audio: { echoCancellation: true, autoGainControl: true, noiseSuppression: noise.current }, video: false } } }).catch(() => {
            setProblem('The microphone was blocked, so the call could not be answered. Allow it in the browser and try again.')
          })
        },
      },
    })
    const registerer = new Registerer(agent, { expires: 300 })
    registerer.stateChange.addListener((next) => {
      if (stopped) return
      if (next === RegistererState.Registered) { setState((current) => (current === 'in-call' ? current : 'ready')); setProblem('') }
      if (next === RegistererState.Unregistered) setState((current) => (current === 'in-call' ? current : 'connecting'))
    })
    // A brand-new extension needs a moment before the call server knows it, so registering is retried for a short while.
    const connect = async () => {
      await agent.start()
      for (let attempt = 1; !stopped; attempt++) {
        try { await registerer.register(); return } catch {
          if (attempt >= 8) throw new Error('register')
          await new Promise((resolve) => window.setTimeout(resolve, 3000))
        }
      }
    }
    connect().catch(() => { if (!stopped) { setState('failed'); setProblem('The browser phone could not reach the call server.') } })

    return () => {
      stopped = true
      session.current = null
      void agent.stop().catch(() => undefined)
    }
  }, [server, username, password])

  /** Call just before asking the server to place a call, so the ring that follows is accepted. */
  const expectCall = useCallback(() => { expectUntil.current = Date.now() + EXPECT_MS }, [])
  const hangup = useCallback(() => {
    expectUntil.current = 0
    const current = session.current
    if (current) void current.bye().catch(() => undefined)
  }, [])
  /** Switches background-noise suppression on the microphone of a call that is already running. */
  const applyNoiseReduction = useCallback((on: boolean) => {
    const handler = session.current?.sessionDescriptionHandler
    if (handler instanceof SessionDescriptionHandler) {
      handler.peerConnection?.getSenders().forEach((sender) => {
        void sender.track?.applyConstraints({ echoCancellation: true, autoGainControl: true, noiseSuppression: on }).catch(() => undefined)
      })
    }
  }, [])
  const mute = useCallback((muted: boolean) => {
    const handler = session.current?.sessionDescriptionHandler
    if (handler instanceof SessionDescriptionHandler) {
      handler.peerConnection?.getSenders().forEach((sender) => { if (sender.track) sender.track.enabled = !muted })
    }
  }, [])

  return { state, problem, heard, expectCall, hangup, mute, applyNoiseReduction }
}
