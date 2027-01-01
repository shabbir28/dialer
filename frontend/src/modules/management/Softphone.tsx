import { setCallActive } from '../../call-guard'
import { useEffect, useRef, useState, type FormEvent } from 'react'
import { createPortal } from 'react-dom'
import { CallbackScheduler, callbackError, toUtc, useCallbacks, type CallbackDraft, type CallbackItem } from './Callbacks'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AudioLines, BellRing, Delete, Grid3x3, Mic, MicOff, Pause, Phone, PhoneForwarded, PhoneIncoming, PhoneOff, CircleDot, Users, Play, RefreshCw, Volume2, VolumeX } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Button, DirtyFormGuard, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { dialable } from './dialNumber'
import { useBrowserPhone, type BrowserPhoneDetails } from './browserPhone'
import { extensionProfilesUrl, useExtensionInventory } from './UserExtension'
import { agentPortalPath, type AgentAction, type AgentState, type DialerPermission } from '../agents/agent-permissions'
import { AutoDialMode, useAutoLead, type DialMode } from './AutoDialMode'
import { SoftphoneNotes } from './SoftphoneNotes'
import { ScriptFrame } from '../scripts/ScriptsModule'
import { SoftphoneQueue } from './SoftphoneQueue'
import './softphone.css'

type Outcome = 'completed' | 'missed' | 'declined' | 'cancelled' | 'busy' | 'no_answer'
type Direction = 'inbound' | 'outbound'
type Phase = 'idle' | 'dialing' | 'ringing' | 'incoming' | 'connected' | 'wrapup'
type PhoneNumber = { number: string; display: string; label: string; kind: 'inbound' | 'extension'; routes_to: string }
type PhoneLine = { id: number; name: string; number: string }
type ActiveCall = {
  ref: string; direction: Direction; number: string; startedAt: string; answeredAt: number | null
  outcome: Outcome | null; duration: number; transferredTo: string | null; hangupParty?: 'agent' | 'customer'
}
const NUMBER = /^(\+?[0-9*#]{1,24}|ext_[A-Za-z0-9_]{1,32})$/
const keys: [string, string][] = [['1', ''], ['2', 'ABC'], ['3', 'DEF'], ['4', 'GHI'], ['5', 'JKL'], ['6', 'MNO'], ['7', 'PQRS'], ['8', 'TUV'], ['9', 'WXYZ'], ['*', ''], ['0', '+'], ['#', '']]
const tones: Record<string, [number, number]> = {
  '1': [697, 1209], '2': [697, 1336], '3': [697, 1477], '4': [770, 1209], '5': [770, 1336], '6': [770, 1477],
  '7': [852, 1209], '8': [852, 1336], '9': [852, 1477], '*': [941, 1209], '0': [941, 1336], '#': [941, 1477],
}
function maskNumber(value: string) {
  const digits = value.replace(/\D/g, '')
  return digits.length >= 10 ? digits.slice(0, digits.length - 7) + ' ••• ' + digits.slice(-4) : value
}
const outcomes: Record<Outcome, string> = { completed: 'Completed', missed: 'Missed', declined: 'Declined', cancelled: 'Cancelled', busy: 'Busy', no_answer: 'No answer' }
const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')
const stamp = () => new Date().toISOString().slice(0, 19) + 'Z'

// Local tones only: generated in this browser and never sent anywhere.
function useTones(enabled: boolean) {
  const context = useRef<AudioContext | null>(null)
  const scheduled = useRef(new Set<OscillatorNode>())
  useEffect(() => () => { void context.current?.close() }, [])
  const audio = () => {
    if (!enabled || typeof AudioContext === 'undefined') return null
    const made = (context.current ??= new AudioContext())
    void made.resume()
    return made
  }
  const play = (frequencies: number[], milliseconds: number) => {
    const ctx = audio()
    if (!ctx) return
    const gain = ctx.createGain()
    gain.gain.value = 0.04
    gain.connect(ctx.destination)
    for (const frequency of frequencies) {
      const oscillator = ctx.createOscillator()
      oscillator.frequency.value = frequency
      oscillator.connect(gain)
      oscillator.start()
      oscillator.stop(ctx.currentTime + milliseconds / 1000)
    }
  }
  /** One soft note with a smooth start and a long fade, like a marimba or a gentle chime. */
  const note = (frequency: number, delayMs: number, milliseconds: number, volume: number) => {
    const ctx = audio()
    if (!ctx) return
    const start = ctx.currentTime + delayMs / 1000
    const gain = ctx.createGain()
    gain.gain.setValueAtTime(0.0001, start)
    gain.gain.exponentialRampToValueAtTime(volume, start + 0.012)
    gain.gain.exponentialRampToValueAtTime(0.0001, start + milliseconds / 1000)
    gain.connect(ctx.destination)
    for (const [ratio, level] of [[1, 1], [2, 0.25]] as const) {
      const oscillator = ctx.createOscillator()
      const part = ctx.createGain()
      part.gain.value = level
      oscillator.type = 'sine'
      oscillator.frequency.value = frequency * ratio
      oscillator.connect(part); part.connect(gain)
      oscillator.start(start)
      oscillator.stop(start + milliseconds / 1000 + 0.05)
      scheduled.current.add(oscillator)
      oscillator.onended = () => { scheduled.current.delete(oscillator) }
    }
  }
  /** Cuts every note that is still sounding or waiting to sound (the ringtone stops at once when the call is answered or ends). */
  const silence = () => {
    for (const oscillator of scheduled.current) { try { oscillator.stop() } catch { /* already stopped */ } }
    scheduled.current.clear()
  }
  return Object.assign(play, { note, silence })
}

/** A small dial pad for the transfer panel (shown on outbound calls only): the digits narrow the extension list (or fill the number box), so no keyboard is needed. */
function TransferPad({ onDigit, onBack, onClear }: { onDigit: (digit: string) => void; onBack: () => void; onClear: () => void }) {
  return (
    <div className="xfer-pad" role="group" aria-label="Dial pad for the transfer">
      {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((digit) => <button key={digit} type="button" onClick={() => onDigit(digit)}>{digit}</button>)}
      <button type="button" className="xfer-pad-aux" aria-label="Clear the number" onClick={onClear}>Clear</button>
      <button type="button" onClick={() => onDigit('0')}>0</button>
      <button type="button" className="xfer-pad-aux" aria-label="Erase the last digit" onClick={onBack}><Delete size={16} /></button>
    </div>
  )
}

/** A searchable list of extensions: type a number or a name to narrow it down, then pick one. */
type TransferTarget = { number: string; name: string; status?: 'available' | 'on_call' | 'paused' | 'offline'; available?: boolean }
// The campaign or user group the Transfer page set for this agent, and its agent who has been Ready the longest (the one a campaign transfer rings).
type TransferCampaign = { name: string; free: number; next: { number: string; name: string; waiting_seconds: number } | null }
const targetStatus = { available: 'Available', on_call: 'On a call', paused: 'Paused', offline: 'Offline' } as const

function ExtensionPicker({ options, value, onChange, query: typed, onQuery }: { options: TransferTarget[]; value: string; onChange: (number: string) => void; query?: string; onQuery?: (query: string) => void }) {
  const [own, setOwn] = useState('')
  const query = typed ?? own
  const setQuery = (next: string) => { setOwn(next); onQuery?.(next) }
  const needle = query.trim().toLowerCase()
  const shown = options.filter((option) => (option.number + ' ' + option.name).toLowerCase().includes(needle))
  return (
    <div className="phone-picker">
      <ul role="listbox" aria-label="Extensions">
        {shown.map((option) => (
          <li key={option.number} role="option" aria-selected={value === option.number}>
            <button type="button" aria-pressed={value === option.number} disabled={option.available === false} className={'phone-target is-' + (option.status ?? 'available')} onClick={() => onChange(option.number)}>
              <span className="phone-target-dot" aria-hidden="true" />
              <span><b>{option.number}</b> · {option.name}</span>
              <em>{targetStatus[option.status ?? 'available']}</em>
            </button>
          </li>
        ))}
        {shown.length === 0 && needle && <li className="text-muted">{'No user matches ' + needle + '.'}</li>}
      </ul>
    </div>
  )
}

function MicrophoneCheck({ muted, live = false }: { muted: boolean; live?: boolean }) {
  const [stream, setStream] = useState<MediaStream | null>(null)
  const [level, setLevel] = useState(0)
  const [problem, setProblem] = useState('')
  useEffect(() => {
    if (!stream) return
    const audio = new AudioContext()
    const analyser = audio.createAnalyser()
    audio.createMediaStreamSource(stream).connect(analyser)
    const data = new Uint8Array(analyser.fftSize)
    const timer = window.setInterval(() => {
      analyser.getByteTimeDomainData(data)
      setLevel(Math.min(100, Math.max(...data.map((value) => Math.abs(value - 128))) * 2))
    }, 100)
    return () => {
      window.clearInterval(timer)
      stream.getTracks().forEach((track) => track.stop())
      void audio.close()
    }
  }, [stream])
  async function toggle() {
    setProblem('')
    if (stream) return setStream(null)
    try {
      setStream(await navigator.mediaDevices.getUserMedia({ audio: true }))
    } catch {
      setProblem('The microphone is unavailable or permission was denied.')
    }
  }
  return (
    <div className="phone-mic">
      <Button onClick={() => void toggle()}><Mic />{stream ? 'Stop microphone test' : 'Test microphone'}</Button>
      {stream && <meter aria-label="Microphone level" min={0} max={100} value={muted ? 0 : level} />}
      <small className={problem ? "phone-mic-problem" : undefined}>{problem || (live ? 'The level is measured on this computer. This is a live call: your voice is sent to the other person unless you mute.' : 'The level is measured on this computer. Audio is not recorded or transmitted.')}</small>
    </div>
  )
}

export function Softphone({ agent, presencePending = false }: { agent?: AgentState; presencePending?: boolean } = {}) {
  const { orgId, session } = useWorkspace()
  return orgId ? <Phoneset key={orgId + ':' + session?.id} org={orgId} agent={agent} presencePending={presencePending} /> : <Skeleton />
}

function Phoneset({ org, agent, presencePending }: { org: number; agent?: AgentState; presencePending: boolean }) {
  const { session, notify, signOut } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + org + '/softphone'
  const allows = (permission: DialerPermission) => !agent || agent.permissions.includes(permission)
  const canReadHistory = allows('call_history')
  const phoneOnly = !agent && session?.role.startsWith('custom:') === true && session.permissions.every(item => item === 'softphone.read')
  const canDispatch = !!agent || session?.role === 'agent' || session?.permissions.includes('agents.read') === true || session?.role.startsWith('custom:') === true
  // The agent's choice between Active and Manual survives a refresh of the page (kept in this browser, per person and workspace).
  const modeKey = 'softphone.mode.' + org + '.' + (session?.id ?? '')
  const [wanted, setMode] = useState<'active' | 'manual'>(() => { try { return localStorage.getItem(modeKey) === 'manual' ? 'manual' : 'active' } catch { return 'active' } })
  const [autoCall, setAutoCall] = useState(false)
  const [autoNotice, setAutoNotice] = useState('')
  const assignment = useQuery({
    queryKey: ['softphone', org, session?.id],
    queryFn: ({ signal }) => apiRequest<{ extension: PhoneLine | null; paused: boolean; can_pause: boolean; can_receive: boolean; rehearsal: boolean; dids: PhoneNumber[]; caller_id: string }>(base + '/extension', { signal }),
  })
  const extension = assignment.data?.data.extension
  const workspaceWide = !agent && session?.role === 'super_admin'
  const inventory = useExtensionInventory(workspaceWide ? null : org, !agent)
  const choices = useQuery({
    queryKey: ['softphone-lines', org, session?.id], enabled: workspaceWide,
    queryFn: ({ signal }) => readDirectory<PhoneLine>(base + '/extensions', signal),
  })
  const currentId = workspaceWide ? extension?.id : inventory.ownAssignmentId
  const lines = workspaceWide ? (choices.data ?? []).map(line => ({ ...line, reason: '' })) : inventory.profiles.map(line => ({
    id: line.id, name: line.name, number: String(line.fields.number ?? line.fields.asset_code),
    reason: line.fields.softphone !== 'Yes' || line.fields.status !== 'Active' || !line.fields.number ? 'Unavailable'
      : line.fields.assigned_user_id != null && line.id !== currentId ? 'Assigned' : '',
  }))
  lines.sort((a,b) => a.number.localeCompare(b.number, undefined, { numeric: true }))
  const choicesReady = workspaceWide ? choices.isSuccess : inventory.allowed && !inventory.pending && !inventory.failed
  const [selection, setSelection] = useState<{ extension_id: number; previous_id: number | null } | null>(null)
  const selected = lines.find(line => line.id === selection?.extension_id)
  const paused = agent?.paused ?? assignment.data?.data.paused
  const autoUnavailable = !extension ? 'Link an extension to use Active.' :
    !(agent || session?.role === 'agent' || session?.role.startsWith('custom:') || session?.permissions.includes('leads.read')) ? 'Active requires access to lead lists.' :
    !allows('manual_dial') ? 'Dialing is disabled for your group.' : ''
  // Active is the default; it falls back to Manual while Active is unavailable or the member is paused.
  const mode: 'active' | 'manual' = autoUnavailable || paused ? 'manual' : wanted
  // Agents keep the browser phone registered in Active mode too, so customer calls can ring it; others register in Manual only.
  const isAgentRole = !!agent || session?.role === 'agent'
  const canUseBrowserPhone = (mode === 'manual' || isAgentRole) && !autoCall
  const pauseCodes = useQuery({
    queryKey: ['softphone-pause-codes', org, session?.id],
    enabled: assignment.isSuccess,
    queryFn: async ({ signal }) => (await apiRequest<{ codes: { code: string; name: string }[]; required: boolean }>(base + '/pause-codes', { signal })).data,
  })
  // The VICIdial settings of the agent's campaign (null when the campaign was not set up on the VICIdial screens).
  const campaignRules = useQuery({
    queryKey: ['softphone-campaign-settings', org, session?.id],
    enabled: assignment.isSuccess,
    // A change on the campaign screen (Manual Dial Override, ...) reaches an open softphone within a minute.
    refetchInterval: 60_000,
    queryFn: async ({ signal }) => (await apiRequest<{ settings: Record<string, string> | null; group: Record<string, string> | null; validator?: boolean; inbound_answer?: 'direct' | 'ring' }>(base + '/campaign-settings', { signal })).data,
  })
  const campaignRulesRef = useRef(campaignRules.data)
  campaignRulesRef.current = campaignRules.data
  const rules = campaignRules.data?.settings ?? null
  // The user group's transfer options (null: the group was not set up on the VICIdial screens, so nothing is hidden).
  const blindAllowed = campaignRules.data?.group?.agent_xfer_blind_transfer !== 'N'
  const warmAllowed = campaignRules.data?.group?.agent_xfer_consultative !== 'N'
  // Every agent has the notes card. A validator also sees the queue and accepts or rejects each call.
  const notesOn = true
  const validator = campaignRules.data?.validator === true
  const dispoMode = rules?.disable_dispo_screen ?? 'DISPO_ENABLED'
  const [wrapUntil, setWrapUntil] = useState(0)
  const [clockNow, setClockNow] = useState(() => Date.now())
  const wrapLeft = Math.max(0, Math.ceil((wrapUntil - clockNow) / 1000))
  useEffect(() => {
    if (!wrapUntil) return
    const timer = window.setInterval(() => { setClockNow(Date.now()); if (Date.now() >= wrapUntil) setWrapUntil(0) }, 500)
    return () => window.clearInterval(timer)
  }, [wrapUntil])
  const dispoMax = Number(rules?.dispo_max ?? 0)
  // Agent screen counters the campaign shows: today's calls and talk, calls in queue, leads in the campaign lists.
  const showsStats = !!rules && (rules.agent_screen_time_display !== 'DISABLED' || rules.display_queue_count === 'Y' || rules.agent_display_dialable_leads === 'Y')
  const agentStats = useQuery({
    queryKey: ['softphone-agent-stats', org, session?.id],
    enabled: showsStats,
    refetchInterval: 15000,
    queryFn: async ({ signal }) => (await apiRequest<{ calls_today: number | null; talk_seconds_today: number | null; average_talk_seconds: number | null; queue_count: number | null; dialable_leads: number | null }>(base + '/agent-stats', { signal })).data,
  })
  // Agent Pause Max Seconds / Agent Ready Max Seconds Logout: an agent paused, or ready and idle, for too long is signed out.
  const pauseMax = Number(rules?.pause_max ?? 0)
  const readyMax = Number(rules?.ready_max_logout ?? 0)
  const [idleSince, setIdleSince] = useState(() => Date.now())
  const [idleNow, setIdleNow] = useState(() => Date.now())
  const [inWrap, setInWrap] = useState(0)
  const autoSaved = useRef('')
  const switching = useRef(false)
  const [pausePicking, setPausePicking] = useState(false)
  const [pauseCode, setPauseCode] = useState('')
  const [activePauseCode, setActivePauseCode] = useState('')   // the reason of the current pause (Agent Pause Max Exceptions)
  const endedByAgent = useRef(false)                            // the agent pressed End: the report shows who hung up
  const pauseAfterThis = useRef(false)                          // Agent Pause After Next Call Link
  const [pauseNext, setPauseNext] = useState(false)
  const controls = useMutation({
    mutationFn: async (change: { paused: boolean; pause_code?: string | null } | { extension_id: number; previous_id: number | null }) => {
      await apiRequest(base + ('paused' in change ? '/presence' : '/extension'), { method: 'PUT', body: JSON.stringify(change) })
    },
    onSuccess: (_, change) => {
      if ('extension_id' in change) { setSelection(null); notify('Softphone extension updated') }
    },
    onSettled: async (_, __, change) => {
      await Promise.all([
        cache.invalidateQueries({queryKey: ['softphone', org]}),
        cache.invalidateQueries({queryKey: ['agent-portal', org]}),
        ...('extension_id' in change ? [cache.invalidateQueries({queryKey: ['register', extensionProfilesUrl(org)]})] : []),
      ])
    },
  })
  // The numbers shown on the phone: an agent sees what is assigned to their extension, a super admin every inbound number.
  const numbers = assignment.data?.data.dids ?? []
  const outbound = assignment.data?.data.caller_id ?? ''
  // A super admin sees every inbound number and can change which one rings this extension and which one calls show;
  // an agent sees only what is assigned to their extension and cannot change it.
  const canChangeNumbers = session?.role === 'super_admin'
  // One inbound number is shown, even when several are assigned.
  const ringsHere = (item: { kind: string; routes_to: string }) => item.kind === 'inbound' && item.routes_to === 'Extension ' + extension?.number
  const inboundNumbers = canChangeNumbers ? numbers.filter(ringsHere).slice(0, 1) : numbers.filter(item => item.kind === 'inbound').slice(0, 1)
  const changeNumbers = useMutation({
    mutationFn: (change: { inbound?: string; outbound?: string }) => apiRequest(base + '/numbers', { method: 'PUT', body: JSON.stringify(change) }),
    onSuccess: () => notify('Number updated'),
    onSettled: () => cache.invalidateQueries({ queryKey: ['softphone', org] }),
  })
  const pickNumber = useMutation({
    mutationFn: (number: string) => apiRequest(base + '/caller-id', { method: 'PUT', body: JSON.stringify({ number }) }),
    onSuccess: () => notify('Outbound number updated'),
    onSettled: () => cache.invalidateQueries({ queryKey: ['softphone', org] }),
  })
  const pauseRequested = useRef(false)
  const changingPresence = presencePending || (controls.isPending && controls.variables && 'paused' in controls.variables)
  const ready = assignment.isSuccess && paused === false && !changingPresence
  const changingControls = controls.isPending || selection !== null
  // The member's VICIdial user screen can turn manual dialing, transfers, recording control and hot keys off.
  const canDial = allows('manual_dial') && ready && rules?.manual_dial_allowed !== 'N'
  const canTransfer = allows('transfer') && rules?.transfers_allowed !== 'N'
  const hotkeysOn = rules?.hotkeys_active !== 'N'
  const inboundAllowed = allows('inbound_calls') && assignment.data?.data.can_receive === true
  const canReceive = inboundAllowed && ready
  const [phase, setPhase] = useState<Phase>('idle')
  useEffect(() => { setCallActive(phase !== 'idle'); return () => setCallActive(false) }, [phase])
  const [number, setNumber] = useState('')
  const presets = useQuery({ queryKey: ['softphone-presets', org], enabled: !!org, retry: false, queryFn: ({ signal }) => apiRequest<{ id: number; name: string; number: string }[]>(base + '/presets', { signal }) })
  const [call, setCall] = useState<ActiveCall | null>(null)
  // The script of the call's list, user group or campaign, with the lead's values filled in.
  const script = useQuery({
    queryKey: ['softphone-script', org, call?.number],
    enabled: assignment.isSuccess && (phase === 'connected' || phase === 'dialing' || (phase === 'wrapup' && rules?.script_top_dispo === 'Y')) && !!call?.number,
    queryFn: async ({ signal }) => (await apiRequest<{ script: { code: string; name: string; color: string; html: string } | null }>(base + '/script?number=' + encodeURIComponent(call!.number), { signal })).data.script,
    staleTime: 60_000,
  })
  // The customer information of the call: the lead behind the number, named with the campaign's Screen Labels.
  const lead = useQuery({
    queryKey: ['softphone-lead', org, call?.number],
    enabled: assignment.isSuccess && (phase === 'connected' || phase === 'dialing' || phase === 'wrapup') && !!call?.number,
    queryFn: async ({ signal }) => (await apiRequest<{ lead: { id: number; list_id?: number; list_name: string; fields: { key: string; label: string; value: string }[] } | null }>(base + '/lead?number=' + encodeURIComponent(call!.number), { signal })).data.lead,
    staleTime: 60_000,
  })
  const [muted, setMuted] = useState(false)
  const [held, setHeld] = useState(false)
  const [panel, setPanel] = useState<'none' | 'keypad' | 'transfer'>('none')
  const [sent, setSent] = useState('')
  const [transfer, setTransfer] = useState('')
  const [transferQuery, setTransferQuery] = useState('')
  // A named transfer number chosen from the list, by id: the agent's screen only ever has its name.
  const [contactId, setContactId] = useState<number | null>(null)
  const [transferMode, setTransferMode] = useState<'blind' | 'warm' | 'queue' | 'bot'>('blind')
  // Warm transfer: consult another extension while the customer waits, then join all three and leave.
  const [warm, setWarm] = useState<'none' | 'consulting' | 'conference'>('none')
  const [warmWith, setWarmWith] = useState('')
  const [recording, setRecording] = useState<'recording' | 'paused'>('recording')
  const [recordingOn, setRecordingOn] = useState(false)
  const customerAnswered = useRef(false)
  const directionRef = useRef<Direction>('outbound')
  const transferRef = useRef<string | null>(null)
  // Server time of the dial request: only call state recorded after it belongs to this call.
  const [dialedAt, setDialedAt] = useState('')
  const [sound, setSound] = useState(true)
  // Background-noise suppression on the microphone. On unless the agent turned it off on this computer.
  const [noise, setNoise] = useState(() => { try { return localStorage.getItem('softphone.noise') !== 'off' } catch { return true } })
  const [seconds, setSeconds] = useState(0)
  const [disposition, setDisposition] = useState('')
  const wrapupChoices = useQuery({
    queryKey: ['softphone-dispositions', org, session?.id, session?.role, allows('callback_disposition')],
    queryFn: ({ signal }) => readDirectory<{id: number; label: string; campaign_name: string | null; shortcut?: string | null; callback?: boolean}>(base + '/dispositions', signal),
    enabled: phase === 'wrapup',
    staleTime: 0,
  })
  // Campaign hot keys: during wrap-up, 1-9 picks the disposition with that key (not while typing in a field).
  useEffect(() => {
    if (phase !== 'wrapup') return
    const onKey = (event: KeyboardEvent) => {
      if (event.ctrlKey || event.metaKey || event.altKey || !/^[1-9]$/.test(event.key)) return
      const target = event.target as HTMLElement | null
      if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA'].includes(target.tagName))) return
      const choice = hotkeysOn ? wrapupChoices.data?.find((c) => c.shortcut === event.key) : undefined
      if (choice) { event.preventDefault(); setDisposition(String(choice.id)); setError('') }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [phase, wrapupChoices.data])
  const [notes, setNotes] = useState('')
  // VICIdial scheduled callbacks: the agent's list, and the scheduler offered at wrap-up for a callback outcome.
  const callbacks = useCallbacks(base, assignment.isSuccess && !agent)
  const [draft, setDraft] = useState<CallbackDraft>({ at: '', comments: '', userOnly: false, zone: '' })
  // The callback the agent is dialing: its notes show beside the call (Show Previous Callback).
  const [activeCallback, setActiveCallback] = useState<CallbackItem | null>(null)
  // Scheduled Callbacks Force Dial: a due callback of the agent's own blocks the screen until they dial it.
  const forcedCallback = callbacks.data?.settings.force_dial && phase === 'idle' && !activeCallback
    ? callbacks.data.items.find((item) => item.due && item.mine && item.user_only && item.can_dial) ?? null : null
  const startCallback = async (item: CallbackItem) => {
    await apiRequest(base + '/callbacks/' + item.id, { method: 'PUT', body: JSON.stringify({ status: 'LIVE' }) }).catch(() => undefined)
    if (paused) controls.mutate({ paused: false })
    setMode('manual'); setNumber(item.number.replace(/\s/g, '')); setActiveCallback(item)
    void callbacks.refetch()
  }
  const [callbackProblem, setCallbackProblem] = useState('')
  const [saving, setSaving] = useState(false)
  const [requestingAction, setRequestingAction] = useState(false)
  const [error, setError] = useState('')
  const [liveNote, setLiveNote] = useState('')
  // Live mode: the screen follows the real call through the browser phone instead of the rehearsal timers.
  const [liveMode, setLiveMode] = useState(false)
  const liveRef = useRef(false)
  // The server says the ring that is being confirmed is a call from the workspace queue.
  const queueCallRef = useRef(false)
  // When the agent pressed Answer in the Queue list. The call that rings right after is that call: it is answered without asking the server again.
  const takeAt = useRef(0)
  // The number of a queue call that is being connected. The screen stays as it was: nothing about ringing or answering is shown.
  const pendingAuto = useRef<string | null>(null)
  const webrtc = useQuery({
    queryKey: ['softphone-webrtc', org, session?.id, extension?.number],
    queryFn: ({ signal }) => apiRequest<BrowserPhoneDetails>(base + '/webrtc', { signal }),
    // The phone stays connected while the member is paused too (a paused member only stops receiving calls).
    enabled: canUseBrowserPhone && !!extension,
    gcTime: 0,
    staleTime: 10 * 60_000,
    refetchOnWindowFocus: false,
  })
  const rehearsalSequence = useRef(0)
  const [waiting, setWaiting] = useState<{ line: number; caller: string }[]>([])
  const lineId = extension?.id
  useEffect(() => { setWaiting(items => items.filter(item => item.line === lineId)) }, [lineId])
  const nextInbound = waiting[0]
  const offerReady = !!lineId && canReceive && !changingControls && phase === 'idle' && !saving && !requestingAction
  const phoneDetails = webrtc.data?.data
  const browser = useBrowserPhone(canUseBrowserPhone && phoneDetails?.extension === extension?.number ? phoneDetails : undefined, {
    acceptsInvites: () => ready && !pauseRequested.current && !changingControls,
    // A person whose calls connect directly is never offered a second call: it goes on to the queue or another agent at once.
    offersWaiting: () => campaignRulesRef.current?.inbound_answer !== 'direct',
    canOffer: () => offerReady && !pauseRequested.current,
    confirmOffer: async (auto) => {
      // A call the auto dialer hands over is answered at once when this screen already knows the member is ready: no round trip first.
      if (auto && ready && canReceive && !!lineId && !pauseRequested.current) { queueCallRef.current = false; return true }
      if (Date.now() - takeAt.current < 20_000) { queueCallRef.current = true; return true }
      const { data } = await apiRequest<{ paused: boolean; can_receive: boolean; extension: PhoneLine | null; queue_call?: boolean }>(base + '/extension')
      queueCallRef.current = data.queue_call === true
      return !data.paused && data.can_receive && data.extension?.id === lineId
    },
    onAnswered: () => {
      if (!liveRef.current) return
      if (pendingAuto.current !== null) {
        // The queue call is up: show it now, already connected and timing.
        const from = pendingAuto.current
        pendingAuto.current = null
        reset()
        directionRef.current = 'inbound'; customerAnswered.current = true
        endedByAgent.current = false
        setCall({ ref: crypto.randomUUID(), direction: 'inbound', number: from, startedAt: stamp(), answeredAt: Date.now(), outcome: null, duration: 0, transferredTo: null })
        setSeconds(0); setPhase('connected'); setLiveNote('')
        return
      }
      if (directionRef.current === 'inbound') {
        customerAnswered.current = true
        setCall((current) => current && { ...current, answeredAt: Date.now() })
        setSeconds(0); setPhase('connected'); setLiveNote('')
        return
      }
      // Our own leg is up. The customer is only being called: no timer until they pick up.
      setPhase('ringing')
      setLiveNote('Calling the customer. The timer starts when they pick up.')
    },
    onEnded: () => {
      if (!liveRef.current) return
      pendingAuto.current = null
      liveRef.current = false; setLiveMode(false)
      const answered = customerAnswered.current
      // A call from the queue that nobody answered leaves no wrap-up: the phone is Ready at once, so the queue can ring it again.
      if (!answered && directionRef.current === 'inbound') { reset(); return }
      finish(answered ? 'completed' : directionRef.current === 'inbound' ? 'missed' : 'cancelled', transferRef.current)
    },
  }, noise)
  // The call server tells us when the customer really answers. It keeps asking while the agent has another tab or window
  // in front: otherwise the answer is missed, the screen stays on Ringing and the customer's voice stays muted.
  const progress = useQuery({
    queryKey: ['softphone-live', org, dialedAt],
    queryFn: ({ signal }) => apiRequest<{ state: string; connected_seconds: number | null; recording?: boolean }>(base + '/live?since=' + encodeURIComponent(dialedAt), { signal }),
    enabled: liveMode && directionRef.current === 'outbound' && (phase === 'ringing' || phase === 'connected') && dialedAt !== '',
    refetchInterval: phase === 'ringing' ? 1000 : 4000, refetchIntervalInBackground: true, gcTime: 0, retry: false,
  })
  const recordingFlag = progress.data?.data.recording
  useEffect(() => { if (recordingFlag !== undefined && phase === 'connected') setRecordingOn(recordingFlag) }, [recordingFlag, phase])
  const consult = useQuery({
    queryKey: ['softphone-warm', org, warmWith],
    queryFn: ({ signal }) => apiRequest<{ state: string; consult_joined: boolean }>(base + '/warm-transfer', { signal }),
    enabled: warm === 'consulting', refetchInterval: 1000, refetchIntervalInBackground: true, gcTime: 0, retry: false,
  })
  const consultJoined = consult.data?.data.consult_joined === true
  // The consulted extension never picked up (busy, no answer): bring the agent back to the customer instead of waiting forever.
  useEffect(() => {
    if (warm !== 'consulting' || consultJoined) return
    const giveUp = window.setTimeout(() => {
      void warmStep('cancel').then(() => setLiveNote(warmWith + ' did not answer. You are back with the customer.'))
    }, 35000)
    return () => window.clearTimeout(giveUp)
  }, [warm, consultJoined, warmWith]) // eslint-disable-line react-hooks/exhaustive-deps
  const silentSince = useRef(0)
  useEffect(() => {
    if (!liveMode || phase !== 'ringing') { silentSince.current = 0; return }
    const live = progress.data?.data
    if (live?.state === 'connected') {
      const elapsed = live.connected_seconds ?? 0
      customerAnswered.current = true
      browser.listen(true)
      setCall((current) => current && { ...current, answeredAt: Date.now() - elapsed * 1000 })
      setSeconds(elapsed); setPhase('connected'); setLiveNote('')
    } else if (live?.state === 'none' || progress.isError) {
      // The call server reports nothing at all (its call tracker is off): fall back to treating the call as answered.
      silentSince.current ||= Date.now()
      if (Date.now() - silentSince.current > 15_000) {
        customerAnswered.current = true
        browser.listen(true)
        setCall((current) => current && { ...current, answeredAt: Date.now() })
        setSeconds(0); setPhase('connected'); setLiveNote('Call progress is not being reported, so the timer started when the line connected.')
      }
    } else silentSince.current = 0
  }, [progress.data, progress.dataUpdatedAt, progress.isError, liveMode, phase]) // eslint-disable-line react-hooks/exhaustive-deps
  // A validator's outbound call rings the customer for 37 seconds at most; unanswered by then, it is cancelled as No answer.
  useEffect(() => {
    if (!validator || !liveMode || phase !== 'ringing' || directionRef.current !== 'outbound') return
    const limit = window.setTimeout(() => {
      endedByAgent.current = true; liveRef.current = false; setLiveMode(false); browser.hangup()
      finish('no_answer'); setLiveNote('The customer did not answer within 37 seconds, so the call was cancelled.')
    }, 37_000)
    return () => window.clearTimeout(limit)
  }, [validator, liveMode, phase]) // eslint-disable-line react-hooks/exhaustive-deps
  // Safety net: if the phone is in a call but this screen still shows idle (the start of the call was missed), show the call now.
  const phaseRef = useRef(phase); phaseRef.current = phase
  useEffect(() => {
    if (browser.state !== 'in-call' || phase !== 'idle') return
    const timer = window.setTimeout(() => {
      if (phaseRef.current !== 'idle') return
      const from = browser.peer || 'Unknown'
      liveRef.current = true; setLiveMode(true)
      pendingAuto.current = null
      directionRef.current = 'inbound'; customerAnswered.current = true; endedByAgent.current = false
      setCall({ ref: crypto.randomUUID(), direction: 'inbound', number: from, startedAt: stamp(), answeredAt: Date.now(), outcome: null, duration: 0, transferredTo: null })
      setSeconds(0); setPhase('connected'); setLiveNote('')
    }, 1500)
    return () => window.clearTimeout(timer)
  }, [browser.state, browser.peer, phase]) // eslint-disable-line react-hooks/exhaustive-deps
  // A call that rings this extension (a customer on our number, or a transfer) is offered for answer or decline.
  const incomingFrom = browser.incoming?.from
  // Set per person on the Users page: a call that rings this extension connects at once (no Accept or Reject) or rings first.
  const directAnswer = campaignRules.data?.inbound_answer === 'direct'
  const incomingAuto = browser.incoming?.auto ?? false
  useEffect(() => {
    if (!incomingFrom || !offerReady || pauseRequested.current) return
    liveRef.current = true; setLiveMode(true)
    if (incomingAuto || queueCallRef.current || directAnswer) {
      // A call the auto dialer hands to a ready agent connects by itself. No ring screen, no sound, no Answer button:
      // the call appears, with its timer, only once it is connected.
      pendingAuto.current = incomingFrom; directionRef.current = 'inbound'; customerAnswered.current = false; transferRef.current = null
      browser.answerIncoming()
      return
    }
    start('inbound', incomingFrom, true)
  }, [incomingFrom, offerReady]) // eslint-disable-line react-hooks/exhaustive-deps
  const targets = useQuery({
    queryKey: ['softphone-targets', org],
    queryFn: ({ signal }) => apiRequest<{ campaign?: TransferCampaign | null; contacts?: { id: number; name: string; number?: string }[]; extensions: TransferTarget[]; queues: { id: string; name: string }[]; bot?: { name: string } | null }>(base + '/transfer-targets', { signal }),
    enabled: phase === 'connected' && panel === 'transfer' && (canDispatch || canUseBrowserPhone),
    refetchInterval: 4000,
  })
  // With a transfer campaign set, the call goes to that campaign's agent who has been Ready the longest; no Users list is offered.
  const xferCampaign = targets.data?.data.campaign ?? null
  // Named numbers from the Transfer page's "Add transfer": the agent picks a name and the call goes to that number.
  const xferContacts = targets.data?.data.contacts ?? []
  // A validator transfers by typing a number or to the queue; the Users list is not shown to them.
  const extensionOptions = validator || xferCampaign ? [] : (targets.data?.data.extensions ?? [])
  // Opening Transfer starts on a warm transfer (consult first), or on a blind one when warm is not allowed here.
  useEffect(() => {
    if (panel !== 'transfer') return
    if (warmAllowed && allows('threeway')) setTransferMode('warm')
    else if (blindAllowed) setTransferMode('blind')
  }, [panel]) // eslint-disable-line react-hooks/exhaustive-deps
  const pickedTarget = extensionOptions.find((row) => row.number === transfer)
  // The workspace queue (a busy extension's fallback) and the in-groups the campaign allows (Allowed Transfer Groups, LOCAL CLOSER).
  const supportQueue = targets.data?.data.queues.find((q) => /^org\d+support$/.test(q.id))
  const inGroups = (targets.data?.data.queues ?? []).filter((q) => /^org\d+i\d+$/.test(q.id))
  const [inGroupPick, setInGroupPick] = useState('')
  const chosenInGroup = inGroups.find((q) => q.id === inGroupPick) ?? inGroups[0]
  const pickedBusy = liveMode && transferMode !== 'queue' && transferMode !== 'bot' && pickedTarget?.status === 'on_call' && !!supportQueue
  const pickedReady = !extensionOptions.length || pickedTarget?.available !== false
  // A number that is no extension here (dialed on the pad, typed, or a preset) goes out through the carrier trunk.
  const typedTarget = (transfer || (extensionOptions.length ? transferQuery : '')).replace(/[\s()-]/g, '')
  const outsideTarget = !pickedTarget && /^\+?[0-9]{7,20}$/.test(typedTarget) ? typedTarget : ''
  const transferTarget = outsideTarget || transfer
  const pickedContact = contactId === null || transferMode === 'queue' || transferMode === 'bot' ? undefined : xferContacts.find((row) => row.id === contactId)
  // Dialing or typing a number drops a chosen name.
  useEffect(() => { if (transfer || transferQuery) setContactId(null) }, [transfer, transferQuery])
  // The campaign is the target until a name is chosen or a number is dialed on the keypad.
  const campaignPicked = !!xferCampaign && transferMode !== 'queue' && transferMode !== 'bot' && !transfer && !pickedContact
  // Typing or dialing picks the extension with exactly that number, and drops an earlier pick that no longer matches.
  function typeTransfer(text: string) {
    setTransferQuery(text)
    const exact = extensionOptions.find((row) => row.number === text.trim())
    setTransfer(exact && exact.available !== false ? exact.number : '')
  }
  const play = useTones(sound)

  function reset() {
    setAutoCall(false)
    setPhase('idle'); setCall(null); setMuted(false); setHeld(false); setPanel('none'); setSent(''); setWarm('none'); setWarmWith(''); setTransferMode('blind'); setTransferQuery(''); setRecording('recording'); setRecordingOn(false)
    setTransfer(''); setContactId(null); setSeconds(0); setDisposition(''); setError('')
  }
  function start(direction: Direction, target: string, live = false) {
    reset()
    directionRef.current = direction; customerAnswered.current = false; transferRef.current = null
    if (!live) { liveRef.current = false; setLiveMode(false) }
    endedByAgent.current = false
    setCall({ ref: crypto.randomUUID(), direction, number: target, startedAt: stamp(), answeredAt: null, outcome: null, duration: 0, transferredTo: null })
    setPhase(direction === 'outbound' ? 'dialing' : 'incoming')
  }
  function finish(outcome: Outcome, transferredTo: string | null = null) {
    setCall((current) => current && {
      ...current, outcome, transferredTo,
      ...(outcome === 'completed' ? { hangupParty: (endedByAgent.current ? 'agent' : 'customer') as 'agent' | 'customer' } : {}),
      duration: outcome === 'completed' && current.answeredAt ? Math.round((Date.now() - current.answeredAt) / 1000) : 0,
    })
    setPhase('wrapup'); setPanel('none')
  }
  /** Accept the call that waits while this one is up: this call is saved at once (no disposition screen in between) and the waiting one connects. */
  function acceptWaitingCall() {
    return authorized('hangup', () => {
      browser.acceptWaiting(); endedByAgent.current = true; switching.current = true
      if (liveMode) { liveRef.current = false; setLiveMode(false); browser.hangup() }
      finish('completed')
    })
  }
  function declineRinging() {
    return authorized('hangup', () => { endedByAgent.current = true; if (liveRef.current) { liveRef.current = false; setLiveMode(false); browser.declineIncoming() } finish('declined') })
  }
  function answer() {
    if (liveRef.current) { browser.answerIncoming(); return }
    setCall((current) => current && { ...current, answeredAt: Date.now() })
    setSeconds(0); setPhase('connected')
  }
  async function authorized(action: AgentAction, perform: () => void) {
    if (!agent) {
      perform()
      return
    }
    if (requestingAction) return
    setRequestingAction(true)
    setError('')
    try {
      await apiRequest(agentPortalPath(org) + '/actions', { method: 'POST', body: JSON.stringify({ action }) })
      perform()
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The phone action could not be authorized.')
      void cache.invalidateQueries({ queryKey: ['agent-portal', org] })
    } finally {
      setRequestingAction(false)
    }
  }
  function submit(event: FormEvent) {
    event.preventDefault()
    if (mode !== 'manual' || !canDial || changingControls) return
    const target = dialable(number)
    if (!NUMBER.test(target)) return setError('Enter a number such as (205) 947-8503, 205-947-8503, 205.947.8503 or +1 205 947 8503 (digits, with optional +, * or #), or an ext_ reference.')
    void authorized('manual_dial', () => {
      start('outbound', target)
      const goLive = canDispatch && browser.state === 'ready' && /^\+?[0-9]{7,20}$/.test(target)
      liveRef.current = goLive
      setLiveMode(goLive)
      if (goLive) browser.expectCall(target)
      if (canDispatch && extension) void placeLiveCall(target)
    })
  }
  // Ask the server to place the real call. The rehearsal screen keeps running either way, and the note says what really happened.
  async function placeLiveCall(target: string) {
    if (!/^\+?[0-9]{7,20}$/.test(target)) return setLiveNote('Simulation only: live calls need a full phone number.')
    setLiveNote('Contacting the call server…')
    try {
      const result = await apiRequest<{ mode: string; dispatched: boolean; extension: string; recorded_at: string; eligibility: { reason: string } }>(base + '/dial', {
        method: 'POST', body: JSON.stringify({ destination: target, expected_extension: extension?.number }),
      })
      const data = result.data
      setDialedAt(new Date(new Date(data.recorded_at).getTime() - 2000).toISOString())
      if (!data.dispatched) { liveRef.current = false; setLiveMode(false) }
      setLiveNote(data.dispatched
        ? (liveRef.current
          ? 'Live call started. Your browser phone is connecting…'
          : 'Live call started: extension ' + data.extension + ' rings first. Answer it, then the customer is dialed.')
        : 'Simulation only: no real call was placed (' + data.eligibility.reason.replace(/_/g, ' ') + (data.mode === 'live' ? '' : '; live calling is off or this number is not on the lab list') + ').')
    } catch (e) {
      liveRef.current = false; setLiveMode(false)
      setLiveNote(e instanceof Error ? e.message : 'The live call could not be started.')
    }
  }
  async function submitTransfer() {
    if (pickedContact ? false : campaignPicked ? !xferCampaign?.next : (!NUMBER.test(transferTarget) || (!outsideTarget && !pickedReady))) return
    let target = pickedContact ? pickedContact.name : campaignPicked ? xferCampaign!.next!.number : transferTarget
    // A campaign transfer lets the server choose the agent who has been Ready the longest at this moment; a named number is sent by id only.
    const body = JSON.stringify(pickedContact ? { contact: pickedContact.id } : campaignPicked ? { campaign: true } : outsideTarget ? { number: target } : { extension: target })
    if (!liveRef.current) { void authorized('transfer', () => finish('completed', target)); return }
    setRequestingAction(true); setError('')
    try {
      if (transferMode === 'warm') {
        const started = await apiRequest<{ dispatched: boolean; extension?: string }>(base + '/warm-transfer', { method: 'POST', body })
        if (!pickedContact) target = started.data.extension ?? target
        if (started.data.dispatched) {
          setWarm('consulting'); setWarmWith(target); setPanel('none')
          setLiveNote('Calling ' + target + '. The customer stays on the line with you; when they answer, all three of you can talk.')
        } else setError('The call server did not start the consult, so the call stays with you.')
        return
      }
      const result = await apiRequest<{ dispatched: boolean; extension?: string }>(base + '/transfer', { method: 'POST', body })
      target = pickedContact ? pickedContact.name : result.data.extension ?? target
      if (result.data.dispatched) {
        transferRef.current = target; setPanel('none')
        setLiveNote('Transferring to ' + target + '. This call ends here once they are connected.')
      } else setError('The call server did not move the call, so it stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The call could not be transferred.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function toggleHold() {
    const next = !held
    if (!liveRef.current) { setHeld(next); return }
    setRequestingAction(true); setError('')
    const accepted = await browser.hold(next)
    setRequestingAction(false)
    if (accepted) setHeld(next)
    else setError('The call server did not accept the ' + (next ? 'hold' : 'resume') + ' request.')
  }
  async function toggleRecording() {
    const action = recording === 'paused' ? 'resume' : 'pause'
    setRequestingAction(true); setError('')
    try {
      const result = await apiRequest<{ recording: string }>(base + '/recording', { method: 'POST', body: JSON.stringify({ action }) })
      if (result.data.recording === 'paused' || result.data.recording === 'recording') setRecording(result.data.recording)
      else setError('The recording could not be changed because the call is not being recorded.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The recording could not be changed.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function warmStep(step: 'merge' | 'cancel') {
    setRequestingAction(true); setError('')
    try {
      await apiRequest(base + '/warm-transfer/' + step, { method: 'POST', body: '{}' })
      if (step === 'merge') {
        transferRef.current = warmWith
        // The 3-way press joins the customer and the consulted agent, and the agent who transferred leaves at once.
        setWarm('conference'); endedByAgent.current = true
        if (liveMode) { liveRef.current = false; setLiveMode(false); browser.hangup() }
        finish('completed', warmWith)
      } else {
        setWarm('none'); setWarmWith(''); setLiveNote('The consult was cancelled. You are back with the customer.')
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The warm transfer step failed.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function submitQueue() {
    const queue = transferMode === 'queue' ? chosenInGroup : supportQueue
    if (!queue) return
    setRequestingAction(true); setError('')
    try {
      const result = await apiRequest<{ dispatched: boolean }>(base + '/queue-transfer', { method: 'POST', body: JSON.stringify({ queue: queue.id }) })
      if (result.data.dispatched) {
        transferRef.current = queue.name; setPanel('none')
        setLiveNote(transferMode === 'queue'
          ? 'The customer is sent to the in-group ' + queue.name + '. They wait there with music until one of its agents takes the call.'
          : 'The customer is moved to the ' + queue.name + '. They wait there until an agent who is not on another call is free.')
      } else setError('The call server did not move the call, so it stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The call could not be moved to the queue.')
    } finally {
      setRequestingAction(false)
    }
  }
  // In-group consult (VICIdial LOCAL CLOSER, Consultative): the agent and the customer keep talking while the in-group rings its agents;
  // the first one who answers joins the call, and the agent then leaves the 3-way (or cancels it).
  async function submitInGroupConsult() {
    const queue = chosenInGroup
    if (!queue) return
    setRequestingAction(true); setError('')
    try {
      const started = await apiRequest<{ dispatched: boolean; extension?: string }>(base + '/warm-transfer', { method: 'POST', body: JSON.stringify({ queue: queue.id }) })
      if (started.data.dispatched) {
        setWarm('consulting'); setWarmWith(started.data.extension ?? queue.name); setPanel('none')
        setLiveNote('The in-group ' + queue.name + ' is ringing its agents. Keep talking with the customer; when one answers, all three of you can talk. Then leave the 3-way call.')
      } else setError('The call server did not start the consult, so the call stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The 3-way call could not be started.')
    } finally {
      setRequestingAction(false)
    }
  }
  // Outbound call transfer: the customer goes to the voice bot the Bots screen set for this campaign; the bot hands the customer back to the agents.
  async function submitBot() {
    const bot = targets.data?.data.bot
    if (!bot) return
    setRequestingAction(true); setError('')
    try {
      const result = await apiRequest<{ dispatched: boolean }>(base + '/bot-transfer', { method: 'POST' })
      if (result.data.dispatched) {
        transferRef.current = bot.name; setPanel('none')
        setLiveNote('The customer is sent to the bot ' + bot.name + '. The bot hands them back to an agent when they want one.')
      } else setError('The call server did not move the call, so it stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The call could not be sent to the bot.')
    } finally {
      setRequestingAction(false)
    }
  }
  function press(key: string) {
    play(tones[key]!, 140)
    // During a call the keys go into the call (a menu on the other side, such as "press 1"); otherwise they fill the number to dial.
    if (live) { setSent((value) => (value + key).slice(-24)); if (liveMode) browser.sendDtmf(key) }
    else setNumber((value) => (value + key).slice(0, 24))
    setError('')
  }

  // The simulated network: progress, answer and time-outs.
  useEffect(() => {
    if (liveMode) {
      // A real call: give up if the call server never rings the browser phone.
      if (phase !== 'dialing') return
      const timer = window.setTimeout(() => {
        liveRef.current = false; setLiveMode(false); browser.hangup()
        setLiveNote('The call server did not ring the browser phone in time.')
        finish('cancelled')
      }, 40_000)
      return () => window.clearTimeout(timer)
    }
    if (phase === 'dialing') {
      const timer = window.setTimeout(() => setPhase('ringing'), 700)
      return () => window.clearTimeout(timer)
    }
    if (phase === 'ringing' || phase === 'incoming') {
      play([440, 480], 900)
      const ring = window.setInterval(() => play([440, 480], 900), 2500)
      const timer = window.setTimeout(
        () => (phase === 'incoming' ? finish('missed') : answer()),
        phase === 'incoming' ? 20000 : 2200,
      )
      return () => { window.clearInterval(ring); window.clearTimeout(timer) }
    }
  }, [phase, liveMode]) // eslint-disable-line react-hooks/exhaustive-deps
  function toggleNoise() {
    const next = !noise
    setNoise(next)
    try { localStorage.setItem('softphone.noise', next ? 'on' : 'off') } catch { /* the choice then lasts for this visit only */ }
    browser.applyNoiseReduction(next)
  }
  // Ringing tone made in this browser every 3 seconds for as long as the call is not connected: until the customer picks up.
  // Two rules: the ringing-back tone belongs to calls the agent dials by hand (never to a call that connects by itself), and the
  // ringtone of a call coming in sounds only while the agent is free; a call that waits behind a running call never makes a sound.
  useEffect(() => {
    if (!liveMode || (phase !== 'ringing' && phase !== 'dialing' && phase !== 'incoming') || browser.waiting) return
    if (phase === 'incoming' ? browser.state === 'in-call' : directionRef.current !== 'outbound') return
    // A call coming in has its own ringtone (a short melody); a call going out plays the usual ringing-back tone.
    const tone = () => {
      if (phase !== 'incoming') { play([440, 480], 1000); return }
      // A soft music-box style melody (new, written for this app): gentle notes that ring out and fade, then a pause.
      const tune: [number, number][] = [[1047, 0], [1319, 220], [1568, 440], [1319, 660], [1175, 1000], [1397, 1220], [1760, 1440], [1397, 1660], [1047, 2000], [1319, 2220], [1568, 2440], [2093, 2660]]
      for (const [frequency, at] of tune) play.note(frequency, at, 900, 0.09)
    }
    tone()
    const ring = window.setInterval(tone, phase === 'incoming' ? 4600 : 3000)
    return () => { window.clearInterval(ring); play.silence() }
  }, [liveMode, phase, sound, !!browser.waiting, browser.state]) // eslint-disable-line react-hooks/exhaustive-deps
  // One small beep when a call ends (never a ring).
  const lastPhase = useRef<Phase>('idle')
  useEffect(() => {
    if (phase === 'wrapup' && lastPhase.current !== 'wrapup') play([620], 110)
    lastPhase.current = phase
  }, [phase]) // eslint-disable-line react-hooks/exhaustive-deps
  // A call that waits while the agent is on a call makes no sound at all (no ring, no beep): the banner on the screen is the only sign.
  const waitingFrom = browser.waiting?.from
  useEffect(() => { if (waitingFrom) play.silence() }, [waitingFrom]) // eslint-disable-line react-hooks/exhaustive-deps
  const answeredAt = call?.answeredAt
  useEffect(() => {
    if (phase !== 'connected' || !answeredAt) return
    const timer = window.setInterval(() => setSeconds(Math.round((Date.now() - answeredAt) / 1000)), 500)
    return () => window.clearInterval(timer)
  }, [phase, answeredAt])

  async function save(autoStatus?: string, force = false) {
    if (!call?.outcome || saving) return
    // A disposition is required whenever the campaign has the disposition screen on and offers choices.
    if (!autoStatus && !force && dispoMode === 'DISPO_ENABLED' && wrapupChoices.data?.length && !disposition) { setError('Select a disposition to save this call.'); return }
    setSaving(true); setError('')
    // Without a chosen disposition, the campaign may set the status (Disable Dispo Status / Dispo Call Max Status).
    const fallback = autoStatus || (dispoMode !== 'DISPO_ENABLED' ? rules?.disable_dispo_status : '') || ''
    const chosen = wrapupChoices.data?.find((c) => String(c.id) === disposition)
    const wantsCallback = !!chosen?.callback && callbacks.data?.settings.allowed === true && dispoMode === 'DISPO_ENABLED'
    try {
      // A callback outcome schedules the callback first, so a refused one (no lead, limit reached) keeps the wrap-up open.
      if (wantsCallback) {
        setCallbackProblem('')
        try {
          await apiRequest(base + '/callbacks', { method: 'POST', body: JSON.stringify({ number: call.number, scheduled_at: toUtc(draft.at, draft.zone || undefined), comments: draft.comments.trim() || null, user_only: draft.userOnly, ...(draft.zone ? { timezone: draft.zone } : {}) }) })
        } catch (e) {
          setCallbackProblem(callbackError(e))
          return
        }
        void callbacks.refetch()
      }
      await apiRequest(base + '/calls', {
        method: 'POST',
        body: JSON.stringify({
          client_ref: call.ref, direction: call.direction, number: call.number, outcome: call.outcome,
          duration_seconds: call.duration, started_at: call.startedAt, disposition: null,
          ...(disposition && dispoMode === 'DISPO_ENABLED' ? { disposition_id: Number(disposition) } : fallback ? { auto_status: fallback } : {}),
          notes: notesOn ? notes.trim() || null : null, transferred_to: call.transferredTo,
          ...(call.hangupParty ? { hangup_party: call.hangupParty } : {}),
        }),
      })
      reset(); setNotes(''); setNumber(''); setLiveNote(''); setDraft({ at: '', comments: '', userOnly: false, zone: '' }); setActiveCallback(null)
      void callbacks.refetch()
      await cache.invalidateQueries({ queryKey: ['softphone-calls', org] })
      await cache.invalidateQueries({ queryKey: ['call-history', org] })
      notify('Call saved')
      // Campaign wrap-up: a pause before the next call, and an automatic pause after each call.
      const wrapSeconds = Number(rules?.wrapup_seconds ?? 0)
      if (wrapSeconds > 0) { setClockNow(Date.now()); setWrapUntil(Date.now() + wrapSeconds * 1000) }
      const pauseNow2 = rules?.pause_after_each_call === 'Y' || pauseAfterThis.current
      pauseAfterThis.current = false; setPauseNext(false)
      if (pauseNow2 && !paused) changeMode('pause')
    } catch (e) {
      if (e instanceof ApiError && e.fields.disposition_id) {
        setError(e.fields.disposition_id)
        setDisposition('')
        void wrapupChoices.refetch()
      } else setError(e instanceof Error ? e.message : 'Could not save this call.')
    } finally {
      setSaving(false)
    }
  }

  const idleKind = paused ? 'paused' : phase === 'idle' && assignment.isSuccess ? 'ready' : 'busy'
  useEffect(() => { setIdleSince(Date.now()); setIdleNow(Date.now()) }, [idleKind, number])
  const pauseExempt = (rules?.pause_max_exceptions ?? '').split(/\s+/).filter(Boolean).includes(activePauseCode)
  const idleLimit = idleKind === 'paused' ? (pauseExempt ? 0 : pauseMax) : idleKind === 'ready' ? readyMax : 0
  useEffect(() => {
    if (idleLimit <= 0) return
    const timer = window.setInterval(() => setIdleNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [idleLimit])
  const idleLeft = idleLimit > 0 ? Math.max(0, idleLimit - Math.floor((idleNow - idleSince) / 1000)) : -1
  const signingOut = useRef(false)
  useEffect(() => {
    if (idleLeft !== 0 || signingOut.current) return
    signingOut.current = true
    notify(idleKind === 'paused' ? 'Signed out: paused longer than your campaign allows.' : 'Signed out: idle longer than your campaign allows.')
    void signOut()
  }, [idleLeft]) // eslint-disable-line react-hooks/exhaustive-deps

  // Timer Action MESSAGE_ONLY: a reminder shows once the call has run Timer Action Seconds.
  const timerSeconds = Number(rules?.timer_action_seconds ?? 0)
  const timerShown = useRef('')
  useEffect(() => {
    if (rules?.timer_action !== 'MESSAGE_ONLY' || phase !== 'connected' || !call || timerShown.current === call.ref || timerSeconds < 1 || seconds < timerSeconds) return
    timerShown.current = call.ref
    notify(rules.timer_action_message || 'Call timer reached ' + timerSeconds + ' seconds.')
  }, [rules?.timer_action, phase, call?.ref, seconds, timerSeconds]) // eslint-disable-line react-hooks/exhaustive-deps
  // Agent Screen Clipboard Copy: the chosen lead field is copied when the call connects (never a hidden phone number).
  const copied = useRef('')
  useEffect(() => {
    const choice = rules?.agent_clipboard_copy ?? 'NONE'
    if (choice === 'NONE' || phase !== 'connected' || !call || !lead.data || copied.current === call.ref) return
    const key = ({ address1: 'address', postal_code: 'zip' } as Record<string, string>)[choice] ?? choice
    const value = choice === 'lead_id' ? String(lead.data.id) : choice === 'list_id' ? String(lead.data.list_id ?? '') : lead.data.fields.find((f) => f.key === key)?.value
    copied.current = call.ref
    if (value) void navigator.clipboard?.writeText(value).catch(() => undefined)
  }, [rules?.agent_clipboard_copy, phase, call?.ref, lead.data]) // eslint-disable-line react-hooks/exhaustive-deps
  const leadComments = lead.data?.fields.find((f) => f.key === 'comments')?.value ?? ''
  // Status Display Fields: which of the lead's name, lead id and list id the status line shows (the call id is never shown).
  const statusParts = (rules?.status_display_fields ?? 'CALLID') === '---NONE---' ? [] : (rules?.status_display_fields ?? 'CALLID').split('_')
  const leadName = [lead.data?.fields.find((f) => f.key === 'first_name')?.value, lead.data?.fields.find((f) => f.key === 'last_name')?.value].filter(Boolean).join(' ')
  const statusLine = [statusParts.includes('NAME') && leadName ? leadName : '',
    statusParts.includes('LEADID') && lead.data ? 'Lead ' + lead.data.id : '', statusParts.includes('LISTID') && lead.data?.list_id ? 'List ' + lead.data.list_id : ''].filter(Boolean).join(' · ')
  // Comments Callback Screen REPLACE_CB_NOTES: the lead's comments start the callback comments.
  useEffect(() => {
    if (rules?.comments_callback_screen === 'REPLACE_CB_NOTES' && phase === 'wrapup' && leadComments && !draft.comments.trim()) setDraft((d) => ({ ...d, comments: leadComments }))
  }, [rules?.comments_callback_screen, phase, leadComments]) // eslint-disable-line react-hooks/exhaustive-deps
  // Comments Dispo Screen REPLACE_CALL_NOTES: the lead's comments start the call notes.
  useEffect(() => {
    if (rules?.comments_dispo_screen === 'REPLACE_CALL_NOTES' && phase === 'wrapup' && leadComments && !notes.trim()) setNotes(leadComments)
  }, [rules?.comments_dispo_screen, phase, leadComments]) // eslint-disable-line react-hooks/exhaustive-deps

  // Wrap-up rules: with the disposition screen disabled the call saves at once; Dispo Call Max Seconds saves it
  // with the campaign's status when the agent takes too long.
  useEffect(() => {
    if (phase !== 'wrapup' || !call?.outcome) { setInWrap(0); return }
    const started = Date.now()
    const timer = window.setInterval(() => setInWrap(Math.floor((Date.now() - started) / 1000)), 1000)
    return () => window.clearInterval(timer)
  }, [phase, call?.ref, call?.outcome]) // eslint-disable-line react-hooks/exhaustive-deps
  // Dead call (VICIdial): the customer hung up and the agent is still on the call's wrap-up. Dead Call Max Seconds saves it with
  // the campaign's Dead Call Max Status; Customer Gone Warning Seconds shows a warning; the Dead Call Trigger plays its audio.
  const dead = phase === 'wrapup' && call?.outcome === 'completed' && call?.hangupParty === 'customer'
  const deadMax = Number(rules?.dead_max ?? 0)
  const goneAfter = Number(rules?.customer_gone_seconds ?? 0)
  useEffect(() => {
    if (phase !== 'wrapup' || !call?.outcome || saving || autoSaved.current === call.ref) return
    // The agent took the waiting call: this one is saved now so the next one connects at once.
    if (switching.current) { switching.current = false; autoSaved.current = call.ref; void save(rules?.dispo_max_dispo || rules?.disable_dispo_status || undefined, true); return }
    if (dispoMode === 'DISPO_DISABLED') { autoSaved.current = call.ref; void save() }
    else if (dead && deadMax > 0 && inWrap >= deadMax) { autoSaved.current = call.ref; void save(rules?.dead_max_dispo || 'DCMX') }
    else if (dispoMax > 0 && inWrap >= dispoMax) { autoSaved.current = call.ref; void save(rules?.dispo_max_dispo || undefined) }
  }, [phase, call?.ref, call?.outcome, dispoMode, dispoMax, dead, deadMax, inWrap, saving]) // eslint-disable-line react-hooks/exhaustive-deps
  const deadPlayed = useRef(0)
  useEffect(() => {
    const action = rules?.dead_trigger_action ?? 'DISABLED'
    const every = Number(rules?.dead_trigger_seconds ?? 0)
    if (!dead || !action.includes('AUDIO') || every <= 0 || inWrap <= 0 || inWrap % every !== 0 || deadPlayed.current === inWrap) return
    const repeat = rules?.dead_trigger_repeat === 'REPEAT_ALL' || rules?.dead_trigger_repeat === 'REPEAT_AUDIO'
    if (inWrap !== every && !repeat) return
    deadPlayed.current = inWrap
    // The campaign's clip (Dead Call Trigger Audio); a short alert when it has none or it cannot play.
    if (/^\d+$/.test(rules?.dead_trigger_filename ?? '')) {
      const audio = new Audio(base + '/dead-call-audio')
      audio.play().catch(() => play([660, 520], 180))
    } else play([660, 520], 180)
  }, [dead, inWrap]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (!dead) deadPlayed.current = 0 }, [dead])

  useEffect(() => {
    if (!offerReady || !nextInbound || nextInbound.line !== lineId || pauseRequested.current) return
    const request = new AbortController()
    const offer = async () => {
      try {
        const { data } = await apiRequest<{ paused: boolean; can_receive: boolean; extension: PhoneLine | null }>(base + '/extension', { signal: request.signal })
        if (request.signal.aborted || pauseRequested.current) return
        if (data.paused || !data.can_receive || data.extension?.id !== lineId) {
          void cache.invalidateQueries({ queryKey: ['softphone', org] })
          void cache.invalidateQueries({ queryKey: ['agent-portal', org] })
          return
        }
        if (agent) await apiRequest(agentPortalPath(org) + '/actions', {
          method: 'POST', body: JSON.stringify({ action: 'inbound_calls' }), signal: request.signal,
        })
        if (request.signal.aborted || pauseRequested.current) return
        setWaiting(items => items.filter(item => item !== nextInbound))
        start('inbound', nextInbound.caller)
      } catch {
        if (!request.signal.aborted) setError('The waiting call could not be offered. Refresh availability to retry.')
      }
    }
    void offer()
    return () => request.abort()
  }, [base, org, cache, lineId, offerReady, nextInbound, assignment.dataUpdatedAt, Boolean(agent)]) // eslint-disable-line react-hooks/exhaustive-deps

  function pauseNow(code: string | null) {
    setPausePicking(false)
    pauseRequested.current = true
    setActivePauseCode(code ?? '')
    setMode('manual')
    controls.mutate({ paused: true, ...(code ? { pause_code: code } : {}) }, { onSettled: () => { pauseRequested.current = false } })
  }

  // Manual dialing turned off while the agent sits in Manual mode (no customer calls either): they are paused instead, as on VICIdial.
  const manualOff = rules?.manual_dial_allowed === 'N'
  const pausedForManualOff = useRef(false)   // tried once each time manual dialing turns off, never in a loop
  useEffect(() => {
    if (!manualOff) { pausedForManualOff.current = false; return }
    if (pausedForManualOff.current || mode !== 'manual' || paused || phase !== 'idle' || changingControls || !assignment.data?.data.can_pause) return
    pausedForManualOff.current = true
    pauseNow(null)
  }, [manualOff, mode, paused, phase, changingControls, assignment.data?.data.can_pause]) // eslint-disable-line react-hooks/exhaustive-deps

  function rememberMode(next: 'active' | 'manual') {
    try { localStorage.setItem(modeKey, next) } catch { /* the choice then lasts for this visit only */ }
  }

  function changeMode(next: DialMode) {
    setAutoNotice('')
    if (next === 'pause') {
      // With campaign pause codes, the agent picks a reason first.
      if (pauseCodes.data?.codes.length) { setPauseCode(pauseCodes.data.codes[0]?.code ?? ''); setPausePicking(true); return }
      pauseNow(null)
    } else if (paused) {
      controls.mutate({ paused: false }, { onSuccess: () => { setMode(next); rememberMode(next) } })
    } else {
      setMode(next)
      rememberMode(next)
    }
  }

  useAutoLead(base, extension?.id, mode === 'active' && !(isAgentRole && phoneDetails?.available) && !nextInbound && ready && !autoUnavailable && !changingControls &&
    !saving && phase === 'idle', target => {
      liveRef.current = false
      setLiveMode(false)
      start('outbound', target)
      setAutoCall(true)
      setLiveNote('')
    }, message => {
      // Running out of leads leaves Active selected; any other failure falls back to Manual.
      if (!message.startsWith('No eligible')) setMode('manual')
      setAutoNotice(message)
    })

  const modeRef = useRef(mode)
  modeRef.current = mode
  const live = phase === 'dialing' || phase === 'ringing' || phase === 'connected'
  // Tell the server which phase the call is in (with a heartbeat) so Live Monitoring shows this agent in a call.
  const reportedPhase = phase === 'incoming' ? 'ringing' : phase
  useEffect(() => {
    // The mode rides along so the server's auto dialer knows whether this agent takes calls directly (Active) or from the Queue list (Manual or paused).
    const send = (value: string, keepalive = false) => { void apiRequest(base + '/call-state', { method: 'PUT', body: JSON.stringify({ phase: value, mode: modeRef.current }), keepalive }).catch(() => undefined) }
    send(reportedPhase)
    const beat = window.setInterval(() => send(reportedPhase), reportedPhase === 'idle' ? 30000 : 15000)
    return () => window.clearInterval(beat)
  }, [base, reportedPhase, mode])
  useEffect(() => () => { void apiRequest(base + '/call-state', { method: 'PUT', body: JSON.stringify({ phase: 'idle' }), keepalive: true }).catch(() => undefined) }, [base])
  const state = {
    idle: paused ? (agent ? 'Unavailable' : 'Paused') : !assignment.isSuccess || !extension ? 'Unavailable' : 'Ready', dialing: 'Dialing…', ringing: 'Ringing…', incoming: 'Incoming call',
    connected: held ? 'On hold' : 'Connected', wrapup: 'Wrap-up',
  }[phase]
  const keypad = (
    <div className="phone-keys" role="group" aria-label="Dial pad">
      {keys.map(([key, letters]) => (
        <button type="button" key={key} aria-label={'Key ' + key} onClick={() => press(key)}>
          <b>{key}</b><small>{letters}</small>
        </button>
      ))}
    </div>
  )

  return (
    <div className="page-stack">
      <DirtyFormGuard dirty={phase !== 'idle'} />
      {forcedCallback && (
        <div className="phone-force" role="alertdialog" aria-modal="true" aria-label="Callback due">
          <div className="phone-force-card">
            <BellRing size={22} /><h2>Callback due</h2>
            <p><b>{forcedCallback.name ?? forcedCallback.number}</b><br />{forcedCallback.number}</p>
            {forcedCallback.comments && <p className="phone-note-hint">{forcedCallback.comments}</p>}
            <p className="phone-note-hint">Your campaign makes you take this callback before anything else.</p>
            <Button variant="primary" onClick={() => void startCallback(forcedCallback)}><Phone size={16} />Dial now</Button>
          </div>
        </div>
      )}
      {!agent && <PageHeader title="Softphone" description={browser.state === 'off' || browser.state === 'failed'
        ? (phoneOnly ? 'Practice the full call flow. Calls are simulated unless live calling is switched on for your extension.' : 'Practice the full call flow. Saved calls appear under Call history. Calls are simulated unless live calling is switched on for your extension.')
        : 'Your browser is the phone. Calls to numbers on the lab list are real; any other number is a rehearsal.'}>
        <Button onClick={() => {
          void assignment.refetch()
          if (workspaceWide) void choices.refetch()
          else if (inventory.readable) inventory.retry()
        }} disabled={assignment.isFetching || choices.isFetching}>
          <RefreshCw className={assignment.isFetching ? 'refresh-spin' : ''}/>
          {assignment.isFetching ? 'Refreshing…' : 'Refresh'}
        </Button>
      </PageHeader>}
      {assignment.isError && <ErrorState message={assignment.error.message} retry={() => void assignment.refetch()} />}
      <div className="phone-layout">
        <SoftphoneQueue org={org} onTake={() => { takeAt.current = Date.now() }} auto={offerReady && !pauseRequested.current} manual={validator} ready={offerReady && !pauseRequested.current}
          incoming={phase === 'connected' && browser.waiting && !directAnswer ? { from: maskNumber(browser.waiting.from), busy: requestingAction, onReject: () => browser.rejectWaiting(), onAccept: () => void acceptWaitingCall() } : undefined}
          ringing={phase === 'incoming' && call ? { from: maskNumber(call.number), onAccept: answer, onReject: () => void declineRinging() } : undefined} />
        <section className="panel phone" aria-label="Phone">
          <header>
            <div className="phone-line">
              <label htmlFor="softphone-extension">Extension</label>
              <select id="softphone-extension" aria-label="Softphone extension"
                value={selection?.extension_id ?? (lines.some(line => line.id === currentId) ? currentId : '') ?? ''}
                disabled={mode === 'active' || !!agent || !choicesReady || !assignment.isSuccess || phase !== 'idle' || controls.isPending}
                onChange={event => {
                  controls.reset()
                  const id = Number(event.target.value)
                  setSelection(id === currentId ? null : { extension_id: id, previous_id: currentId ?? null })
                }}>
                <option value="" disabled>{extension ? extension.name + ' · ' + extension.number : assignment.isPending ? 'Loading…' : workspaceWide && lines.length ? 'Select extension' : 'Unassigned'}</option>
                {lines.map(line => <option key={line.id} value={line.id} disabled={!!line.reason}>{line.name} · {line.number}{line.reason && ' — ' + line.reason}</option>)}
                {inventory.unconfigured.map(line => <option key={line.code} value={'asset-'+line.code} disabled>{line.name} · {line.code} — Unconfigured</option>)}
              </select>
            </div>
            <AutoDialMode mode={paused ? 'pause' : mode} onChange={changeMode} manualHidden={rules?.manual_dial_allowed === 'N'}
              disabled={!assignment.isSuccess || changingControls || (phase !== 'idle' && !autoCall)}
              activeDisabled={!!autoUnavailable} pauseDisabled={!assignment.data?.data.can_pause && !paused} />
            
            {callbacks.data?.settings.show_previous && activeCallback && (activeCallback.comments || activeCallback.name) && (
              <div className="phone-prev-callback" role="note"><b>Callback · {activeCallback.name ?? activeCallback.number}</b>
                <span>Set for {new Date(activeCallback.scheduled_at).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })}</span>
                {activeCallback.comments && <p>{activeCallback.comments}</p>}</div>
            )}
            {showsStats && agentStats.data && (
              <dl className="phone-stats" aria-label="Your numbers today">
                {agentStats.data.calls_today !== null && <div><dt>Calls today</dt><dd>{agentStats.data.calls_today}</dd></div>}
                {agentStats.data.talk_seconds_today !== null && <div><dt>Talk time</dt><dd>{clock(agentStats.data.talk_seconds_today)}</dd></div>}
                {agentStats.data.average_talk_seconds !== null && <div><dt>Average talk</dt><dd>{clock(agentStats.data.average_talk_seconds)}</dd></div>}
                {agentStats.data.queue_count !== null && <div><dt>Calls in queue</dt><dd>{agentStats.data.queue_count}</dd></div>}
                {agentStats.data.dialable_leads !== null && <div><dt>Dialable leads</dt><dd>{agentStats.data.dialable_leads}</dd></div>}
              </dl>
            )}
            {idleLeft > 0 && idleLeft <= 30 && (
              <div className="phone-wrap phone-warn" role="alert">You will be signed out in {idleLeft}s ({idleKind === 'paused' ? 'paused too long' : 'idle too long'}).</div>
            )}
            {dead && goneAfter > 0 && inWrap >= goneAfter && (
              <div className="phone-wrap phone-warn" role="alert">The customer hung up {inWrap}s ago. Choose a disposition to save the call{deadMax > inWrap ? ' (saved as ' + (rules?.dead_max_dispo || 'DCMX') + ' in ' + (deadMax - inWrap) + 's)' : ''}.</div>
            )}
            {wrapLeft > 0 && (
              <div className="phone-wrap" role="status">
                <span>{rules?.wrapup_message || 'Wrap up'} · {wrapLeft}s</span>
                {rules?.wrapup_bypass === 'ENABLED' && <Button type="button" variant="quiet" onClick={() => setWrapUntil(0)}>Bypass</Button>}
              </div>
            )}
            {pausePicking && (
              <div className="phone-pause-pick" role="group" aria-label="Pause code">
                <select aria-label="Pause code" value={pauseCode} onChange={(e) => setPauseCode(e.target.value)}>
                  {!pauseCodes.data?.required && <option value="">No pause code</option>}
                  {pauseCodes.data?.codes.map((c) => <option key={c.code} value={c.code}>{c.code} - {c.name}</option>)}
                </select>
                <Button type="button" variant="primary" disabled={pauseCodes.data?.required && !pauseCode} onClick={() => pauseNow(pauseCode || null)}>Pause</Button>
                <Button type="button" variant="quiet" onClick={() => setPausePicking(false)}>Cancel</Button>
              </div>
            )}
            {rules?.crm_popup_login === 'Y' && /^https?:\/\//i.test(rules.crm_login_address ?? '') && <a className="phone-line-help" href={rules.crm_login_address} target="_blank" rel="noopener noreferrer">Open CRM</a>}
            <span className="phone-availability">
              <Status tone={state === 'Ready' ? 'good' : 'warn'}>{state}</Status>
            </span>
            {extension && assignment.isSuccess && !((live || phase === 'incoming') && call) && <div className="phone-numbers">
              <div className="phone-number-card"><small>Inbound number</small>
                {canChangeNumbers
                  ? <select aria-label="Inbound number" value={inboundNumbers[0]?.number ?? ''} disabled={changeNumbers.isPending} onChange={event => { if (event.target.value) changeNumbers.mutate({ inbound: event.target.value }) }}>
                    {!inboundNumbers.length && <option value="">Not assigned</option>}
                    {numbers.filter(item => item.kind === 'inbound').map(item => <option key={item.number} value={item.number}>{item.display || item.number}{item.label ? ' · ' + item.label : ''}</option>)}
                  </select>
                  : <strong>{inboundNumbers.length ? inboundNumbers.map(item => item.display || item.number).join(', ') : 'not assigned'}</strong>}
                <em>→ ext {extension.number}</em></div>
              <div className="phone-number-card"><small>Outbound number</small>
                {canChangeNumbers
                  ? <select aria-label="Outbound number" value={outbound} disabled={changeNumbers.isPending} onChange={event => changeNumbers.mutate({ outbound: event.target.value })}>
                    {!numbers.some(item => item.number === outbound) && <option value={outbound}>{outbound || 'Not set'}</option>}
                    {numbers.map(item => <option key={item.number} value={item.number}>{item.display || item.number}{item.label ? ' · ' + item.label : ''}</option>)}
                  </select>
                  : <strong>{outbound || 'not set'}</strong>}</div>
            </div>}
            {!extension && assignment.isSuccess && (session?.permissions.includes('carriers.read')
              ? <Link className="phone-line-help" to="/admin/phones">Assign one in Extensions</Link>
              : agent && <small className="phone-line-help">Ask an administrator to assign your extension.</small>)}
          </header>
          {inventory.readable && inventory.failed && <ErrorState message="Could not load extension choices." retry={inventory.retry}/>}
          {workspaceWide && choices.isError && <ErrorState message="Could not load extension choices." retry={() => void choices.refetch()}/>}
          {selection !== null && <section className="phone-switch" aria-label="Confirm extension change">
            <p>Use {selected?.name ?? 'this extension'}{selected && ' · ' + selected.number} for your softphone?
              {!workspaceWide && selection.previous_id !== null && ' Your previous extension assignment will be released.'}</p>
            <div><Button variant="primary" disabled={!selected || !!selected.reason || controls.isPending}
              onClick={() => controls.mutate(selection)}>Use extension</Button>
              <Button disabled={controls.isPending} onClick={() => {setSelection(null); controls.reset()}}>Cancel</Button></div>
          </section>}
          {controls.isError && <ErrorState message={controls.error.message}/>}

          {browser.state !== 'off' && (
            <p role="status" className="phone-live">
              {browser.state === 'connecting' ? 'Browser phone: connecting…' : browser.state === 'failed' ? 'Browser phone: not connected. ' + browser.problem
                : 'Browser phone: connected' + (browser.problem ? '. ' + browser.problem : '')}
            </p>
          )}
          {lineId && inboundAllowed && assignment.data?.data.rehearsal && (
            <div className="phone-inbound-rehearsal">
              <Button disabled={changingControls} onClick={() => {
                const caller = phase === 'idle' && ready && NUMBER.test(dialable(number)) ? dialable(number) : 'ext_caller_' + ++rehearsalSequence.current
                setWaiting(items => [...items, { line: lineId, caller }])
              }}>
                <PhoneIncoming />Simulate incoming call
              </Button>
              {waiting.length > 0 && <span role="status">{waiting.length} waiting</span>}
            </div>
          )}
          {liveNote && <p role="status" className="phone-live">{liveNote}</p>}
          {phase === 'idle' && (
            <form onSubmit={submit} className="phone-body">
              {mode === 'active' ? <>
                <p role="status" className="phone-wait">{autoNotice && !autoNotice.startsWith('No eligible') ? autoNotice + ' Choose Manual to dial a number yourself.' : 'Active: you will receive customer calls. Please wait.'}</p>
              </> : canDial ? <>
                <div className="phone-display">
                  <input aria-label="Number to call" placeholder="Enter number" value={number} maxLength={36} autoComplete="off"
                    onChange={(e) => { setNumber(e.target.value.replace(/\s/g, '')); setError('') }} />
                  <button type="button" aria-label="Erase last digit" disabled={!number} onClick={() => setNumber(number.slice(0, -1))}><Delete size={18} /></button>
                </div>
                {presets.data?.data.length ? <div className="phone-pair" role="group" aria-label="Quick dial">{presets.data.data.map(preset => <Button key={preset.id} onClick={() => { setNumber(preset.number.replace(/\s/g, '')); setError('') }}>{preset.name}</Button>)}</div> : null}
                {keypad}
                <button type="submit" className="phone-call" disabled={!number || requestingAction || changingControls || wrapLeft > 0}><Phone size={18} />Call</button>
              </> : <p className="text-muted">{paused ? 'Resume availability to start new calls.' : !ready ? 'Waiting for softphone availability.' : rules?.manual_dial_allowed === 'N' ? (rules.manual_dial_off === 'campaign' ? 'Manual dialing is turned off for your campaign.' : 'Manual dialing is turned off for your account.') : 'Manual dial is disabled for your group.'}</p>}
              {error && <p role="alert">{error}</p>}
              <div className="phone-toolbar">
                <div className="phone-options">
                  <Button aria-pressed={sound} onClick={() => setSound(!sound)}>{sound ? <Volume2 /> : <VolumeX />}Tones</Button>
                  <Button aria-pressed={noise} onClick={toggleNoise}><AudioLines />Noise reduction: {noise ? 'on' : 'off'}</Button>
                </div>
                <MicrophoneCheck muted={false} />
              </div>
            </form>
          )}

          {(live || phase === 'incoming') && call && (
            <div className={'phone-body phone-active' + (call.direction === 'inbound' ? ' phone-incoming' : '')}>
              {extension && (
                <div className="phone-numbers-top" aria-label="Your numbers">
                  <span><small>Inbound</small><b>{inboundNumbers.length ? inboundNumbers.map(item => item.display || item.number).join(', ') : 'not assigned'}</b><em>→ ext {extension.number}</em></span>
                  <span><small>Outbound</small><b>{outbound || 'not set'}</b></span>
                </div>
              )}
              <div className="phone-callhead">
                <span className="phone-chip phone-direction">{call.direction === 'inbound' ? 'Incoming' : 'Outgoing'}</span>
                <span className="phone-chip phone-number">{call.number}</span>
                <span className="phone-chip phone-timer" role="status">{phase === 'connected' ? state + ' · ' + clock(seconds) : state}</span>
                {liveMode && browser.pingMs !== null && <span className="phone-chip phone-ping" role="status" title="Round trip time between your browser and the call server">Ping {browser.pingMs} ms</span>}
              </div>
              {statusLine && <p className="phone-note-hint">{statusLine}</p>}
              {rules?.comments_all_tabs === 'ENABLED' && leadComments && <p className="phone-note-hint" role="note">Lead comments: {leadComments}</p>}
              {phase === 'incoming' && (
                <div className="phone-pair">
                  <button type="button" className="phone-call" onClick={answer}><Phone size={18} />{validator ? 'Accept' : 'Answer'}</button>
                  {allows('hangup') && <button type="button" className="phone-hangup" disabled={requestingAction} onClick={() => void declineRinging()}><PhoneOff size={18} />{validator ? 'Reject' : 'Decline'}</button>}
                </div>
              )}
              {(phase === 'connected' || phase === 'dialing') && lead.data && (
                <dl className="phone-lead" aria-label="Customer information">
                  {lead.data.fields.map((f) => <div key={f.key}><dt>{f.label}</dt><dd>{f.value}</dd></div>)}
                </dl>
              )}
              {phase === 'connected' && script.data && (
                <details className="phone-script" open>
                  <summary>Script · {script.data.name}</summary>
                  <ScriptFrame html={script.data.html} color={script.data.color} />
                </details>
              )}
              {phase === 'connected' && (
                <>
                  <div className="phone-controls">
                    <button type="button" aria-pressed={muted} onClick={() => { const next = !muted; setMuted(next); if (liveMode) browser.mute(next) }}>{muted ? <MicOff /> : <Mic />}{muted ? 'Unmute' : 'Mute'}</button>
                    {liveMode && <button type="button" aria-pressed={noise} onClick={toggleNoise}><AudioLines />Noise {noise ? 'on' : 'off'}</button>}
                    {warm === 'none' && <button type="button" aria-pressed={held} disabled={requestingAction} onClick={() => void toggleHold()}>{held ? <Play /> : <Pause />}{held ? 'Resume' : 'Hold'}</button>}
                    {liveMode && recordingOn && allows('record') && rules?.recording_allowed !== 'N' && <button type="button" aria-pressed={recording === 'paused'} disabled={requestingAction} onClick={() => void toggleRecording()}><CircleDot />{recording === 'paused' ? 'Resume recording' : 'Pause recording'}</button>}
                    {rules?.pause_after_next_call === 'ENABLED' && <button type="button" aria-pressed={pauseNext} onClick={() => { pauseAfterThis.current = !pauseAfterThis.current; setPauseNext(pauseAfterThis.current) }}><Pause />Pause after this call</button>}
                    {warm === 'none' && <button type="button" aria-pressed={panel === 'keypad'} onClick={() => setPanel(panel === 'keypad' ? 'none' : 'keypad')} title="Open the keypad to answer a menu (IVR) on the other side"><Grid3x3 />Keypad</button>}
                    {canTransfer && warm === 'none' && <button type="button" aria-pressed={panel === 'transfer'} onClick={() => setPanel(panel === 'transfer' ? 'none' : 'transfer')}><PhoneForwarded />Transfer</button>}
                  </div>
                  {panel === 'keypad' && warm === 'none' && (
                    <section className="phone-dtmf" aria-label="Keypad for the call">
                      <div className="phone-sent"><input aria-label="Digits sent" readOnly value={sent} placeholder="Press keys to send tones" inputMode="none" autoComplete="off"
                        onKeyDown={(event) => {
                          if (/^[0-9*#]$/.test(event.key)) { event.preventDefault(); press(event.key) }
                          else if (event.key === 'Backspace') { event.preventDefault(); setSent(value => value.slice(0, -1)) }
                        }} />{sent && <><button type="button" aria-label="Erase last digit" onClick={() => setSent(value => value.slice(0, -1))}><Delete size={18} /></button><button type="button" onClick={() => setSent('')}>Clear</button></>}</div>
                      {keypad}
                    </section>
                  )}
                  {warm === 'consulting' && (
                    <div className="phone-transfer" role="group" aria-label="Warm transfer">
                      <p role="status">{consultJoined ? 'You, the customer and ' + warmWith + ' are on the line together.' : 'Calling ' + warmWith + '… the customer is still on the line with you.'}</p>
                      <div className="phone-pair">
                        <Button variant="primary" disabled={!consultJoined || requestingAction} onClick={() => void warmStep('merge')}><Users />Keep 3-way</Button>
                        <Button disabled={requestingAction} onClick={() => void warmStep('cancel')}>Cancel consult</Button>
                      </div>
                    </div>
                  )}
                  {warm === 'conference' && <p role="status" className="phone-live"><Users size={14} /> Three-way call with {warmWith}. When you leave, they and the customer stay connected.</p>}
                  {panel === 'transfer' && canTransfer && warm === 'none' && (
                    <form id="xfer-form" className="phone-transfer" onSubmit={(e) => {
                      e.preventDefault()
                      // Only the confirm button transfers: pressing Enter in the search box or choosing an extension never does.
                      const by = (e.nativeEvent as SubmitEvent).submitter as HTMLElement | null
                      if (!by || by.dataset.confirmTransfer !== 'yes') return
                      if (transferMode === 'bot') void submitBot(); else if (transferMode === 'queue' || pickedBusy) void submitQueue(); else void submitTransfer()
                    }}>
                      {liveMode && (
                        <div className="phone-pair" role="group" aria-label="Transfer type">
                          {blindAllowed && <Button className="xfer xfer-blind" aria-pressed={transferMode === 'blind'} onClick={() => setTransferMode('blind')}>Blind transfer</Button>}
                          {warmAllowed && allows('threeway') && <Button className="xfer xfer-warm" aria-pressed={transferMode === 'warm'} onClick={() => setTransferMode('warm')}>Warm transfer</Button>}
                          {inGroups.length > 0 && <Button className="xfer xfer-queue" aria-pressed={transferMode === 'queue'} onClick={() => setTransferMode('queue')}>In-group</Button>}
                          {call?.direction === 'outbound' && targets.data?.data.bot && <Button className="xfer xfer-bot" aria-pressed={transferMode === 'bot'} onClick={() => setTransferMode('bot')}>To bot</Button>}
                        </div>
                      )}
                      {transferMode !== 'queue' && transferMode !== 'bot' && rules?.enable_xfer_presets === 'ENABLED' && (
                        <div className="phone-pair" role="group" aria-label="Transfer presets">
                          {(['a', 'b', 'c', 'd', 'e'] as const).map((letter) => rules[`xferconf_${letter}_number`]).filter((n): n is string => !!n).map((n) => (
                            <Button key={n} aria-pressed={transfer === n} onClick={() => setTransfer(n)}>{rules.hide_xfer_number_to_dial === 'ENABLED' ? 'Preset' : n}</Button>
                          ))}
                        </div>
                      )}
                      {transferMode === 'bot' && liveMode
                        ? <p>{targets.data?.data.bot ? 'The customer talks to the bot ' + targets.data.data.bot.name + ' first. You leave the call; the bot hands the customer to an agent when they want one.' : 'No bot is set up for outbound call transfer.'}</p>
                        : transferMode === 'queue' && liveMode
                        ? (chosenInGroup
                          ? <div className="xfer-ingroup">
                              <select aria-label="In-group" value={chosenInGroup.id} onChange={(e) => setInGroupPick(e.target.value)}>
                                {inGroups.map((q) => <option key={q.id} value={q.id}>{q.name}</option>)}
                              </select>
                              <p>Send: the customer waits in this in-group with music until one of its agents takes the call, and you leave. 3-way: you stay with the customer until one of its agents answers, then leave.</p>
                            </div>
                          : <p>No in-group is set for your campaign.</p>)
                        : (
                          <div className={'xfer-split' + (extensionOptions.length || xferCampaign || xferContacts.length ? '' : ' is-pad-only')}>
                            {(xferCampaign || xferContacts.length > 0) && (
                              <section className="xfer-users xfer-campaign" aria-label="Campaign transfer">
                                {xferCampaign && (<>
                                <h4>Campaign transfer</h4>
                                <div className="phone-picker">
                                  <ul role="listbox" aria-label="Campaign">
                                    <li role="option" aria-selected={campaignPicked}>
                                      <button type="button" aria-pressed={campaignPicked} className={'phone-target is-' + (xferCampaign.next ? 'available' : 'offline')} onClick={() => { setTransferQuery(''); setTransfer(''); setContactId(null) }}>
                                        <span className="phone-target-dot" aria-hidden="true" />
                                        <span><b>{xferCampaign.name}</b></span>
                                        <em>{xferCampaign.free} free</em>
                                      </button>
                                    </li>
                                  </ul>
                                </div>
                                <p className="xfer-next" role="status">
                                  {xferCampaign.next
                                    ? <>Goes to <b>{xferCampaign.next.number}</b> · {xferCampaign.next.name}, ready for {clock(xferCampaign.next.waiting_seconds)}</>
                                    : 'No agent of this campaign is free right now.'}
                                </p>
                                </>)}
                                {xferContacts.length > 0 && (<>
                                  <h4>Transfer numbers</h4>
                                  <div className="phone-picker xfer-contacts">
                                    <ul role="listbox" aria-label="Transfer numbers">
                                      {xferContacts.map((row) => (
                                        <li key={row.id} role="option" aria-selected={pickedContact?.id === row.id}>
                                          <button type="button" aria-pressed={pickedContact?.id === row.id} className="phone-target is-available" onClick={() => { setTransferQuery(''); setTransfer(''); setContactId(row.id) }}>
                                            <span className="phone-target-dot" aria-hidden="true" />
                                            <span><b>{row.name}</b>{row.number ? <small>{row.number}</small> : null}</span>
                                          </button>
                                        </li>
                                      ))}
                                    </ul>
                                  </div>
                                </>)}
                              </section>
                            )}
                            {!!extensionOptions.length && (
                              <section className="xfer-users" aria-label="Users">
                                <h4>Users</h4>
                                <ExtensionPicker options={extensionOptions} value={transfer} onChange={setTransfer} query="" />
                              </section>
                            )}
                            <section className="xfer-dial" aria-label="Keypad">
                              <h4>Transfer to</h4>
                              {/* A real input: type, or paste a number (spaces, dashes and brackets are fine); the keypad below fills it too. */}
                              <input className={'xfer-number' + (transfer || transferQuery ? '' : ' is-empty')} type="text" inputMode="tel" autoComplete="off" spellCheck={false} maxLength={40}
                                aria-label="Number to transfer to" placeholder="Dial or paste a number" value={transfer || transferQuery}
                                onChange={(event) => {
                                  const text = event.target.value.replace(/[^0-9+*#()\s-]/g, '').slice(0, 36)
                                  if (!extensionOptions.length) setTransfer(text); else typeTransfer(text)
                                }}
                                onPaste={(event) => {
                                  // A pasted number such as "+1 (209) 259-2594" is cleaned up to its digits.
                                  const pasted = event.clipboardData.getData('text')
                                  if (!pasted) return
                                  event.preventDefault()
                                  const cleaned = pasted.replace(/[^0-9+*#]/g, '').replace(/(?!^)\+/g, '').slice(0, 24)
                                  if (!extensionOptions.length) setTransfer(cleaned); else typeTransfer(cleaned)
                                }}
                                onKeyDown={(event) => { if (event.key === 'Enter') event.preventDefault() }} />
                              <TransferPad
                                onDigit={(digit) => {
                                  if (!extensionOptions.length) { setTransfer((value) => (value + digit).slice(0, 36)); return }
                                  // A user picked from the list is replaced by the digits typed on the keypad.
                                  const start = pickedTarget ? '' : transferQuery
                                  if (pickedTarget) setTransfer('')
                                  typeTransfer((start + digit).slice(0, 20))
                                }}
                                onBack={() => transfer ? setTransfer('') : extensionOptions.length ? typeTransfer(transferQuery.slice(0, -1)) : setTransfer((value) => value.slice(0, -1))}
                                onClear={() => { setTransferQuery(''); setTransfer('') }}
                              />
                              <Button type="submit" className="xfer-send" data-confirm-transfer="yes" variant="primary" disabled={!outsideTarget || requestingAction}>{transferMode === 'warm' && liveMode ? 'Call this number first' : 'Transfer to this number'}</Button>
                            </section>
                          </div>
                        )}
                      {outsideTarget && transferMode !== 'queue' && transferMode !== 'bot' && (
                        <p className="xfer-outside" role="status">
                          {outsideTarget} is an outside number. {transferMode === 'warm' && liveMode ? 'You talk to them first, then join the customer.' : 'The customer is sent to this number.'}
                        </p>
                      )}
                    </form>
                  )}
                </>
              )}
              {(phase === 'connected' || (live && allows('hangup') && warm !== 'consulting')) && (
                <div className="phone-footer">
                  {phase === 'connected' && panel === 'transfer' && canTransfer && warm === 'none' && (
                    <>
                            {transferMode === 'bot' && liveMode
                              ? <Button type="submit" form="xfer-form" className="phone-send" data-confirm-transfer="yes" variant="primary" disabled={!targets.data?.data.bot || requestingAction}>Send to bot</Button>
                              : transferMode === 'queue' && liveMode
                              ? <>
                                  {warmAllowed && allows('threeway') && <Button type="button" className="phone-send" disabled={!chosenInGroup || requestingAction} onClick={() => void submitInGroupConsult()}>3-way with in-group</Button>}
                                  <Button type="submit" form="xfer-form" className="phone-send" data-confirm-transfer="yes" variant="primary" disabled={!chosenInGroup || requestingAction}>Send to in-group</Button>
                                </>
                              : pickedContact
                              ? <Button type="submit" form="xfer-form" className="phone-send" data-confirm-transfer="yes" variant="primary" disabled={requestingAction}>{transferMode === 'warm' && liveMode ? 'Call ' + pickedContact.name + ' first' : 'Transfer to ' + pickedContact.name}</Button>
                              : campaignPicked
                              ? <Button type="submit" form="xfer-form" className="phone-send" data-confirm-transfer="yes" variant="primary" disabled={!xferCampaign?.next || requestingAction}>{transferMode === 'warm' && liveMode ? 'Start consult' : 'Transfer to campaign'}</Button>
                              : <Button type="submit" form="xfer-form" className="phone-send" data-confirm-transfer="yes" variant="primary" disabled={!NUMBER.test(transferTarget) || (!outsideTarget && ((!pickedReady && !pickedBusy) || (!!extensionOptions.length && !pickedTarget))) || requestingAction}>{pickedBusy ? 'Send to queue (' + transfer + ' is on a call)' : outsideTarget ? (transferMode === 'warm' && liveMode ? 'Call ' + outsideTarget + ' first' : 'Transfer to ' + outsideTarget) : transferMode === 'warm' && liveMode ? 'Start consult' : transferMode === 'blind' && liveMode ? 'Blind transfer' : 'Transfer call'}</Button>}

                    </>
                  )}
                  {phase === 'connected' && <MicrophoneCheck muted={muted || held} live={liveMode} />}
                  {live && allows('hangup') && warm !== 'consulting' && (
                  <button type="button" className="phone-hangup" disabled={requestingAction} onClick={() => void authorized('hangup', () => { endedByAgent.current = true;
                    if (liveMode) { liveRef.current = false; setLiveMode(false); browser.hangup() }
                    finish(phase === 'connected' ? 'completed' : 'cancelled')
                  })}>
                    <PhoneOff size={18} />{warm === 'conference' ? 'Leave call' : phase === 'connected' ? 'Hang up' : 'Cancel call'}
                  </button>
                  )}
                </div>
              )}
              {error && <p role="alert">{error}</p>}
            </div>
          )}

          {phase === 'wrapup' && call?.outcome && (
            createPortal(<div className="dispo-backdrop" role="dialog" aria-modal="true" aria-label="Call disposition"><form className="phone-body dispo-modal" onSubmit={(e) => { e.preventDefault(); void save() }}>
              <p className="phone-number">{call.number}</p>
              {rules?.script_top_dispo === 'Y' && script.data && (
                <details className="phone-script" open>
                  <summary>Script · {script.data.name}</summary>
                  <ScriptFrame html={script.data.html} color={script.data.color} />
                </details>
              )}
              {rules?.comments_dispo_screen && rules.comments_dispo_screen !== 'DISABLED' && leadComments && <p className="phone-note-hint" role="note">Lead comments: {leadComments}</p>}
              <p className="phone-timer" role="status">
                {outcomes[call.outcome]} · {clock(call.duration)}{call.transferredTo ? ' · Transferred to ' + call.transferredTo : ''}
              </p>
              {dispoMode === 'DISPO_ENABLED' && (
                <div className="dispo-field">
                  <span className="dispo-label" id="dispo-label">Disposition</span>
                  {wrapupChoices.isPending ? <p className="phone-note-hint">Loading dispositions…</p>
                    : wrapupChoices.isError ? <p className="phone-note-hint">Dispositions unavailable</p>
                      : !wrapupChoices.data.length ? <p className="phone-note-hint">No dispositions available</p>
                        : (
                          <div className="dispo-cards" role="radiogroup" aria-labelledby="dispo-label">
                            {wrapupChoices.data.map(choice => (
                              <button key={choice.id} type="button" role="radio" aria-checked={String(choice.id) === disposition} disabled={saving}
                                className={'dispo-card' + (String(choice.id) === disposition ? ' is-selected' : '')}
                                onClick={() => { setDisposition(String(choice.id)); setError('') }}>
                                {choice.shortcut && hotkeysOn && <kbd>{choice.shortcut}</kbd>}
                                <strong>{choice.label}</strong>
                                {(session?.role === 'super_admin' ? choice.campaign_name ?? 'All campaigns' : null) && <small>{choice.campaign_name ?? 'All campaigns'}</small>}
                              </button>
                            ))}
                          </div>
                        )}
                </div>
              )}
              {callbacks.data && wrapupChoices.data?.find((c) => String(c.id) === disposition)?.callback && callbacks.data.settings.allowed && dispoMode === 'DISPO_ENABLED' && (
                <CallbackScheduler settings={callbacks.data.settings} value={draft} onChange={setDraft} error={callbackProblem} />
              )}
              {dispoMax > 0 && <p className="phone-note-hint" role="status">Saves automatically in {Math.max(0, dispoMax - inWrap)}s.</p>}
              {wrapupChoices.isError && <ErrorState message="Could not load dispositions." retry={() => void wrapupChoices.refetch()}/>}
              {notesOn && (
                <label className="dispo-notes">
                  <span className="dispo-label">Notes</span>
                  <textarea value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} rows={3} disabled={saving} placeholder="Add notes for this call (saved with it)" />
                  <small>{notes.length}/500</small>
                </label>
              )}
              {error && <p role="alert">{error}</p>}
              <div className="phone-pair">
                <Button type="submit" variant="primary" disabled={saving}>{saving ? 'Saving…' : 'Save call'}</Button>
                {!(dispoMode === 'DISPO_ENABLED' && wrapupChoices.data?.length) && <Button disabled={saving} onClick={() => { reset(); setNotes('') }}>Discard</Button>}
              </div>
            </form></div>, document.body)
          )}
        </section>

        {notesOn && <SoftphoneNotes storageKey={'softphone-notes:' + org + ':' + (session?.id ?? '')} value={notes} onChange={setNotes} disabled={saving} />}
      </div>
    </div>
  )
}
