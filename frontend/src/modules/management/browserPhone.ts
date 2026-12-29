import { isOutboundCallback } from './outbound-callback'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Registerer, RegistererState, SessionState, UserAgent, UserAgentState, type Invitation } from 'sip.js'
import { SessionDescriptionHandler } from 'sip.js/lib/platform/web'

export type BrowserPhoneDetails = { available: boolean; server: string | null; extension: string | null; username: string | null; password: string | null }
export type BrowserPhoneState = 'off' | 'connecting' | 'ready' | 'in-call' | 'failed'

/** How long after pressing Call a ring from the call server is accepted as our own call. */
const EXPECT_MS = 45_000

/** How often the phone checks that it is still connected and registered, and how long a confirmed ring stays confirmed. */
const WATCHDOG_MS = 4_000
const CONFIRMED_MS = 5_000

type Handlers = { acceptsInvites: () => boolean; offersWaiting: () => boolean; canOffer: () => boolean; confirmOffer: (auto: boolean) => Promise<boolean>; onAnswered: () => void; onEnded: (answered: boolean) => void }

/**
 * Browser phone. It registers the signed-in member's extension with the call server over a secure WebSocket and picks
 * up the call that the member has just asked for. Any other ring is offered to the member to answer or decline.
 *
 * It is meant to be always on: the connection is kept alive, and when it drops (network change, sleep, a restart of the call
 * server) it reconnects and registers again by itself, for as long as the page is open, so a call finds the phone ready.
 */
export function useBrowserPhone(details: BrowserPhoneDetails | undefined, handlers: Handlers, noiseReduction = true) {
  const [state, setState] = useState<BrowserPhoneState>('off')
  const [problem, setProblem] = useState('')
  // Round trip time (ms) between this browser and the call server while a call rings or is up; null when it cannot be measured.
  const [pingMs, setPingMs] = useState<number | null>(null)
  // A call that is ringing this extension and waits for the member to answer or decline.
  // auto: a call the server's auto dialer (or a Take call) hands over; the member does not press Answer for it.
  const [incoming, setIncoming] = useState<{ from: string; auto: boolean } | null>(null)
  // The other party of the call that is up now (so the screen can show a call it missed the start of).
  const [peer, setPeer] = useState('')
  // A second call that rings while this one is up: the member can accept it (ending the current call) or reject it.
  const [waiting, setWaiting] = useState<{ from: string } | null>(null)
  const waitingInv = useRef<Invitation | null>(null)
  const promote = useRef(false)
  const adoptRef = useRef<(invitation: Invitation, expected: boolean, auto: boolean) => void>(() => undefined)
  const audioEl = useRef<HTMLAudioElement | null>(null)
  const expectedNumber = useRef<string | null>(null)
  const expectUntil = useRef(0)
  const session = useRef<Invitation | null>(null)
  // When the server last allowed a ring: answering it a moment later does not ask again.
  const confirmedAt = useRef(0)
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

    const constraints = () => ({ audio: { echoCancellation: true, autoGainControl: true, noiseSuppression: noise.current }, video: false })
    const blocked = () => { setProblem('The microphone was blocked, so the call could not be answered.'+' Click the lock icon next to the address, set Microphone to Allow, then try again.') }
    audioEl.current = audio
    // The customer's voice: every incoming audio track goes to the speaker, also one that arrives after the call is established (a
    // transfer, a queue or a re-negotiation adds it later). If the browser refuses to play without a click, the next click or key press starts it.
    const attachCallAudio = (pc: RTCPeerConnection, element: HTMLAudioElement) => {
      const stream = new MediaStream()
      const sync = () => pc.getReceivers().forEach((receiver) => { if (receiver.track && !stream.getTracks().includes(receiver.track)) stream.addTrack(receiver.track) })
      const play = () => {
        element.muted = false; element.volume = 1
        void element.play().catch(() => {
          const retry = () => { void element.play().catch(() => undefined) }
          document.addEventListener('pointerdown', retry, { once: true }); document.addEventListener('keydown', retry, { once: true })
        })
      }
      sync(); element.srcObject = stream; play()
      pc.addEventListener('track', () => { sync(); play() })
    }
    const adopt = (invitation: Invitation, expected: boolean, forceAuto: boolean) => {
            session.current = invitation
            let offered = false
            let answered = false
            invitation.stateChange.addListener((next) => {
              if (stopped || session.current !== invitation) return
              if (next === SessionState.Established) {
                answered = true
                const handler = invitation.sessionDescriptionHandler
                if (handler instanceof SessionDescriptionHandler) {
                  if (handler.peerConnection) attachCallAudio(handler.peerConnection, audio)
                }
                setIncoming(null)
                setPeer(invitation.remoteIdentity.uri.user ?? '')
                setState('in-call')
                callbacks.current.onAnswered()
              } else if (next === SessionState.Terminated) {
                audio.srcObject = null
                mutedRef.current = false; heldRef.current = false
                if (session.current === invitation) session.current = null
              const next = waitingInv.current
              if (next && !stopped && next.state === SessionState.Initial) {
                waitingInv.current = null; setWaiting(null)
                const wanted = promote.current; promote.current = false
                window.setTimeout(() => adoptRef.current(next, false, wanted), 0)
              }
                setIncoming(null)
                if (!stopped) setState('ready')
                if (expected || offered) callbacks.current.onEnded(answered)
              }
            })
            if (expected) {
              // The ring that follows our own Call press: pick it up at once, but stay silent until the customer answers.
              expectUntil.current = 0
              audio.muted = true
              void invitation.accept({ sessionDescriptionHandlerOptions: { constraints: constraints() } }).catch(blocked)
            } else {
              // Any other ring (a call to this extension, or a transfer): let the member choose.
              audio.muted = false
              const autoCall = invitation.request.getHeader('X-Auto-Dial') === '1' || invitation.remoteIdentity.displayName === 'AutoDial'
              void callbacks.current.confirmOffer(autoCall || forceAuto).catch(() => false).then(allowed => {
                if (stopped || session.current !== invitation || invitation.state !== SessionState.Initial) return
                if (allowed) confirmedAt.current = Date.now()
                // A waiting call the member accepted (forceAuto) is kept while the call that just ended is being saved: it is answered as soon as the phone is free.
                if (!allowed || (!forceAuto && !callbacks.current.canOffer()) || !callbacks.current.acceptsInvites()) {
                  void invitation.reject({ statusCode: 486 }).catch(() => undefined)
                  return
                }
                offered = true
                setIncoming({ from: invitation.remoteIdentity.uri.user ?? 'Unknown', auto: forceAuto || invitation.request.getHeader('X-Auto-Dial') === '1' || invitation.remoteIdentity.displayName === 'AutoDial' })
              })
            }
    }
    adoptRef.current = adopt
    const agent = new UserAgent({
      uri,
      // Pings keep the connection open through routers and let a silent drop be noticed within seconds.
      transportOptions: { server, keepAliveInterval: 10, connectionTimeout: 8 },
      authorizationUsername: username,
      authorizationPassword: password,
      logLevel: 'error',
      // The call server's own STUN service lets the browser tell it the public address behind a home or office router;
      // without it the server would send sound to a private address and nothing would be heard.
      // Candidates are gathered ahead of time (the pool) and gathering never holds an answer for long, so a call connects at once.
      sessionDescriptionHandlerFactoryOptions: { iceGatheringTimeout: 2000, peerConnectionConfiguration: { iceServers: [{ urls: 'stun:' + window.location.hostname + ':3478' }], iceCandidatePoolSize: 2 } },
      delegate: {
        onDisconnect: () => { if (!stopped) { setState((current) => (current === 'in-call' ? current : 'connecting')); window.setTimeout(() => void keepOn(), 500) } },
        onConnect: () => { if (!stopped) void keepOn() },
        onInvite: (invitation) => {
          const expected = isOutboundCallback(expectedNumber.current, expectUntil.current, invitation.remoteIdentity.uri.user, invitation.remoteIdentity.displayName, Date.now())
          if (!stopped && session.current && !expected && !waitingInv.current && session.current.state === SessionState.Established && callbacks.current.acceptsInvites() && callbacks.current.offersWaiting()) {
            // Call waiting: the member is on a call and another one rings. It is offered, not answered.
            waitingInv.current = invitation
            setWaiting({ from: invitation.remoteIdentity.uri.user ?? 'Unknown' })
            invitation.stateChange.addListener((next) => {
              if (next === SessionState.Terminated && waitingInv.current === invitation) { waitingInv.current = null; setWaiting(null) }
            })
            return
          }
          if (stopped || session.current || !callbacks.current.acceptsInvites() || (!expected && !callbacks.current.canOffer())) {
            void invitation.reject({ statusCode: 486 })
            return
          }
          adopt(invitation, expected, false)
        },
      },
    })
    const registerer = new Registerer(agent, { expires: 120 })
    registerer.stateChange.addListener((next) => {
      if (stopped) return
      if (next === RegistererState.Registered) { setState((current) => (current === 'in-call' ? current : 'ready')); setProblem('') }
      if (next === RegistererState.Unregistered) setState((current) => (current === 'in-call' ? current : 'connecting'))
    })
    // Brings the phone back whenever it is not connected and registered: used at start and again on every drop, network change,
    // return to the tab and watchdog tick. A brand-new extension needs a moment before the call server knows it, so the first tries may fail.
    let busy = false
    let failures = 0
    const keepOn = async () => {
      if (stopped || busy) return
      busy = true
      try {
        if (agent.state !== UserAgentState.Started) await agent.start()
        else if (!agent.isConnected()) await agent.reconnect()
        if (registerer.state !== RegistererState.Registered) await registerer.register()
        failures = 0
      } catch {
        failures++
        if (!stopped && failures >= 4) { setState((current) => (current === 'in-call' ? current : 'failed')); setProblem('The browser phone could not reach the call server. It keeps trying.') }
      } finally { busy = false }
    }
    const watchdog = window.setInterval(() => {
      if (!stopped && (agent.state !== UserAgentState.Started || !agent.isConnected() || registerer.state !== RegistererState.Registered)) void keepOn()
    }, WATCHDOG_MS)
    const wake = () => { if (document.visibilityState !== 'hidden') void keepOn() }
    window.addEventListener('online', wake)
    document.addEventListener('visibilitychange', wake)
    void keepOn()
    // The first call should not wait for the browser's microphone set-up: ask for access now (nothing is recorded) when it is not refused.
    void (async () => {
      try {
        const permission = await navigator.permissions?.query({ name: 'microphone' as PermissionName })
        const lockText = 'The microphone is blocked, so calls cannot be answered.'+' Click the lock icon next to the address, set Microphone to Allow, then try again.'
        // The moment the agent allows the microphone in the browser, the warning goes away without reloading the page.
        if (permission) permission.onchange = () => {
          if (stopped) return
          if (permission.state === 'denied') setProblem(lockText)
          else setProblem(current => (current.startsWith('The microphone') ? '' : current))
        }
        if (permission?.state === 'denied') { setProblem(lockText); return }
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
        stream.getTracks().forEach((track) => track.stop())
      } catch { /* the browser asks again when a call is answered */ }
    })()

    return () => {
      stopped = true
      window.clearInterval(watchdog)
      window.removeEventListener('online', wake)
      document.removeEventListener('visibilitychange', wake)
      expectUntil.current = 0
      waitingInv.current = null; setWaiting(null)
      setIncoming(null)
      session.current = null
      void agent.stop().catch(() => undefined)
    }
  }, [server, username, password])

  /** Hears the other side (true) or keeps the call silent (false). A call we placed stays silent until the customer answers. */
  const listen = useCallback((on: boolean) => { if (audioEl.current) audioEl.current.muted = !on }, [])
  const answerIncoming = useCallback(() => {
    const current = session.current
    if (!current || current.state !== SessionState.Initial) return
    const recently = Date.now() - confirmedAt.current < CONFIRMED_MS
    void (recently ? Promise.resolve(true) : callbacks.current.confirmOffer(false).catch(() => false)).then(allowed => {
      if (session.current !== current || current.state !== SessionState.Initial) return
      if (!allowed || !callbacks.current.acceptsInvites()) {
        void current.reject({ statusCode: 486 }).catch(() => undefined)
        return
      }
      void current.accept({ sessionDescriptionHandlerOptions: { constraints: { audio: { echoCancellation: true, autoGainControl: true, noiseSuppression: noise.current }, video: false } } })
        .catch(() => setProblem('The microphone was blocked, so the call could not be answered.'+' Click the lock icon next to the address, set Microphone to Allow, then try again.'))
    })
  }, [])
  const declineIncoming = useCallback(() => {
    const current = session.current
    setIncoming(null)
    if (current) void current.reject({ statusCode: 603 }).catch(() => undefined)
  }, [])
  /** Accept the waiting call: the current call ends (the caller's hold is released) and the waiting one connects as soon as the phone is ready. */
  const acceptWaiting = useCallback(() => { if (waitingInv.current) promote.current = true }, [])
  /** Reject the waiting call: the call server sends that caller on to the queue. */
  const rejectWaiting = useCallback(() => {
    const inv = waitingInv.current
    waitingInv.current = null; setWaiting(null)
    if (inv) void inv.reject({ statusCode: 486 }).catch(() => undefined)
  }, [])
  /** Call just before asking the server to place a call, so the ring that follows is accepted. */
  const expectCall = useCallback((target: string) => {
    expectedNumber.current = target
    expectUntil.current = Date.now() + EXPECT_MS
  }, [])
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
  const mutedRef = useRef(false)
  const heldRef = useRef(false)
  const applyTracks = useCallback(() => {
    const handler = session.current?.sessionDescriptionHandler
    if (!(handler instanceof SessionDescriptionHandler)) return
    handler.peerConnection?.getSenders().forEach((sender) => { if (sender.track) sender.track.enabled = !mutedRef.current && !heldRef.current })
    handler.peerConnection?.getReceivers().forEach((receiver) => { receiver.track.enabled = !heldRef.current })
  }, [])
  /** Stops sending your voice (and keeps it stopped through a hold) until switched off. */
  const mute = useCallback((muted: boolean) => { mutedRef.current = muted; applyTracks() }, [applyTracks])
  /**
   * Puts the call on hold or takes it off hold with a re-INVITE. The call server then plays music to the customer.
   * Resolves true when the call server accepted the change.
   */
  const hold = useCallback((on: boolean) => new Promise<boolean>((resolve) => {
    const current = session.current
    if (!current || heldRef.current === on) { resolve(heldRef.current === on); return }
    const setHold = (value: boolean) => {
      const options: Record<string, unknown> = { ...(current.sessionDescriptionHandlerOptionsReInvite as Record<string, unknown>), hold: value }
      current.sessionDescriptionHandlerOptionsReInvite = options
    }
    let settled = false
    const finish = (accepted: boolean) => {
      if (settled) return
      settled = true
      window.clearTimeout(timer)
      if (!accepted) { heldRef.current = !on; setHold(!on) }
      applyTracks()
      resolve(accepted)
    }
    // The call server never answered the re-INVITE: go back to the state the call was in instead of leaving the buttons locked.
    const timer = window.setTimeout(() => finish(false), 8000)
    setHold(on)
    heldRef.current = on
    current.invite({
      requestDelegate: {
        onAccept: () => finish(true),
        onReject: () => finish(false),
      },
    }).catch(() => finish(false))
  }), [applyTracks])

  useEffect(() => {
    const sample = async () => {
      const pc = (session.current?.sessionDescriptionHandler as { peerConnection?: RTCPeerConnection } | undefined)?.peerConnection
      if (!pc) { setPingMs(null); return }
      try {
        let rtt: number | null = null
        ;(await pc.getStats()).forEach((report) => {
          const pair = report as RTCIceCandidatePairStats
          if (report.type === 'candidate-pair' && (pair.nominated || pair.state === 'succeeded') && typeof pair.currentRoundTripTime === 'number') rtt = Math.round(pair.currentRoundTripTime * 1000)
        })
        setPingMs(rtt)
      } catch { setPingMs(null) }
    }
    void sample()
    const timer = window.setInterval(() => void sample(), 2000)
    return () => window.clearInterval(timer)
  }, [state, incoming])

  /** Sends one keypad tone into the live call (for a menu the other side plays): in the audio as RFC 4733, and as a SIP INFO when the audio path cannot. */
  const sendDtmf = useCallback((tone: string): boolean => {
    if (!/^[0-9*#A-D]$/.test(tone)) return false
    const current = session.current
    if (!current || current.state !== SessionState.Established) return false
    const handler = current.sessionDescriptionHandler as { sendDtmf?: (tones: string, options?: unknown) => boolean } | undefined
    if (handler?.sendDtmf?.(tone)) return true
    void current.info({ requestOptions: { body: { contentDisposition: 'render', contentType: 'application/dtmf-relay', content: 'Signal=' + tone + '\r\nDuration=160' } } }).catch(() => undefined)
    return true
  }, [])

  return { state, problem, pingMs, sendDtmf, peer, incoming, waiting, acceptWaiting, rejectWaiting, listen, answerIncoming, declineIncoming, expectCall, hangup, mute, hold, applyNoiseReduction }
}
