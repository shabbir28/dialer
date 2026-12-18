import { useEffect, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Headphones, Square } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { ErrorState, Skeleton } from '../../ui'
import { readDirectory } from '../organizations/directory'
import { useMonitoringStream } from './useMonitoringStream'
import { useListenPhone } from './useListenPhone'
import type { BrowserPhoneDetails } from '../management/browserPhone'
import type { AgentStatus, MainReport } from './types'
import './realtime.css'

const REFRESH_CHOICES = [1, 3, 5, 10, 30, 0]
const DIAL_LEVELS = [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 8, 10, 15, 20, 25, 30, 40]
type CampaignRow = { id: number; parent_id?: number | null; configuration: { revision: number; options: Record<string, unknown> } }

const pad = (n: number) => String(n).padStart(2, '0')
const clock = (seconds: number) => `${pad(Math.floor(seconds / 60))}:${pad(seconds % 60)}`
const hms = (seconds: number) => `${pad(Math.floor(seconds / 3600))}:${pad(Math.floor(seconds / 60) % 60)}:${pad(seconds % 60)}`

/** Row colour follows the status and how long the agent has been in it. */
function tone(status: AgentStatus, seconds: number) {
  if (status === 'INCALL') return seconds > 300 ? 'call-5' : seconds > 60 ? 'call-1' : seconds > 10 ? 'call-10' : 'call'
  if (status === 'PAUSED') return seconds > 300 ? 'paused-5' : seconds > 60 ? 'paused-1' : 'paused'
  if (status === 'RINGING') return 'ringing'
  if (status === 'DISPO') return 'dispo'
  return seconds > 300 ? 'ready-5' : seconds > 60 ? 'ready-1' : 'ready'
}
const LEGEND: [string, string][] = [
  ['chat', 'Agent chatting'], ['ready', 'Agent waiting for call'], ['ready-5', 'Agent waiting for call > 5 minutes'],
  ['ringing', 'Agent phone ringing / dialing'], ['dispo', 'Agent in disposition (wrap-up)'], ['call-1', 'Agent on call > 1 minute'], ['paused', 'Agent Paused'],
  ['paused-5', 'Agent Paused > 5 minutes'], ['email', 'Agent in email'], ['ready-1', 'Agent waiting for call > 1 minute'],
  ['call-10', 'Agent on call > 10 seconds'], ['notready', 'Agent phone not ready'], ['call-5', 'Agent on call > 5 minutes'],
  ['paused-1', 'Agent Paused > 1 minute'], ['threeway', 'Agent in 3-WAY > 10 seconds'], ['dead', 'Agent on a dead call'],
]

export default function Monitor() {
  const { orgId, session } = useWorkspace()
  const cache = useQueryClient()
  const [params, setParams] = useSearchParams()
  const chosenCampaign = params.get('campaign') ?? ''
  const chosenGroup = params.get('group') ?? ''
  const team = params.get('team') ?? ''
  const hidePaused = params.get('hide_paused') === '1'
  const hideWaiting = params.get('hide_waiting') === '1'
  const more = params.get('more') === '1'
  const refreshSeconds = params.has('refresh') ? Number(params.get('refresh')) : 3
  const set = (changes: Record<string, string | null>) => {
    const next = new URLSearchParams(params)
    for (const [key, value] of Object.entries(changes)) {
      if (value === null || value === '') next.delete(key)
      else next.set(key, value)
    }
    setParams(next, { replace: true })
  }

  // The Campaign picker lists top-level campaigns; the Group picker narrows to one of that campaign's groups.
  // An old link that names a group as the campaign still works: the group's parent becomes the campaign.
  const [campaignList, setCampaignList] = useState<{ id: number; name: string; parent_id?: number | null }[]>([])
  const named = campaignList.find((c) => String(c.id) === chosenCampaign)
  const parentCampaign = named?.parent_id ? String(named.parent_id) : chosenCampaign
  const group = named?.parent_id ? chosenCampaign : chosenGroup
  const campaign = group || parentCampaign
  const base = '/api/v1/organizations/' + orgId
  const key = ['monitoring-main', session?.id, orgId, campaign, team, hidePaused] as const
  const query = useQuery<MainReport>({
    queryKey: key,
    placeholderData: (previous) => previous,
    refetchInterval: refreshSeconds > 0 ? refreshSeconds * 1000 : false,
    queryFn: ({ signal }) => {
      const search = new URLSearchParams()
      if (campaign) search.set('campaign_id', campaign)
      if (team) search.set('team_id', team)
      if (hidePaused) search.set('hide_paused', '1')
      return apiRequest<MainReport>(base + '/monitoring/realtime?' + search, { signal }).then((r) => r.data)
    },
  })
  // The server tells us when something changed, so the page is current between timed reloads too.
  const stream = useMonitoringStream(() => void cache.invalidateQueries({ queryKey: ['monitoring-main', session?.id, orgId] }), { minIntervalMs: 1500 })

  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [])
  const report = query.data
  useEffect(() => { if (report?.campaigns) setCampaignList(report.campaigns) }, [report?.campaigns])
  const elapsed = Math.max(0, Math.floor((now - query.dataUpdatedAt) / 1000))

  const canTune = !!session?.permissions.includes('campaigns.manage')
  // Live listening: the supervisor's own softphone rings, and this page answers it silently.
  const canListen = !!session?.permissions.includes('monitoring.listen')
  const phoneDetails = useQuery({ queryKey: ['listen-phone', orgId, session?.id], enabled: canListen && !!orgId, retry: false,
    queryFn: ({ signal }) => apiRequest<BrowserPhoneDetails>('/api/v1/organizations/' + orgId + '/softphone/webrtc', { signal }).then((r) => r.data) })
  // The listening phone registers only while a listen is wanted, so it never takes the supervisor's own softphone registration away.
  const [wantListen, setWantListen] = useState(false)
  const [waitingFor, setWaitingFor] = useState<number | null>(null)
  const listenPhone = useListenPhone(phoneDetails.data, canListen && wantListen)
  const [listenNote, setListenNote] = useState('')
  const listen = useMutation({
    mutationFn: (agentId: number) => apiRequest<{ agent: string; dispatched: boolean; message: string }>('/api/v1/organizations/' + orgId + '/monitoring/listen',
      { method: 'POST', body: JSON.stringify({ agent_id: agentId }) }).then((r) => r.data),
    onSuccess: (result) => { setListenNote(result.message); if (!result.dispatched) setWantListen(false) },
    onError: (error) => { setListenNote(error instanceof Error ? error.message : 'Could not start listening.'); setWantListen(false) },
  })
  const listenReady = listenPhone.state === 'ready' || listenPhone.state === 'listening'
  const heard = useRef(false)
  useEffect(() => {
    // Ask the call server to ring the listening phone only once it is registered.
    if (waitingFor !== null && listenPhone.state === 'ready') { const agent = waitingFor; setWaitingFor(null); listen.mutate(agent) }
    if (waitingFor !== null && listenPhone.state === 'failed') { setWaitingFor(null); setWantListen(false); setListenNote(listenPhone.problem) }
    // The call is over: let go of the registration again.
    if (listenPhone.state === 'listening') heard.current = true
    if (listenPhone.state === 'ready' && heard.current) { heard.current = false; setWantListen(false) }
  }, [waitingFor, listenPhone.state, listenPhone.problem, listen])
  useEffect(() => {
    // Nobody answered: stop waiting after a while.
    if (!wantListen || listenPhone.state === 'listening') return
    const timer = window.setTimeout(() => { setWantListen(false); setWaitingFor(null) }, 60_000)
    return () => window.clearTimeout(timer)
  }, [wantListen, listenPhone.state])
  const startListen = (agentId: number) => {
    setListenNote('')
    if (phoneDetails.data && !phoneDetails.data.available) { setListenNote('Listening needs an extension of your own with live calling on. Ask an administrator to assign one.'); return }
    setWantListen(true); setWaitingFor(agentId)
  }
  const [level, setLevel] = useState('')
  useEffect(() => {
    setLevel(report?.settings.dial_level == null ? '' : String(report.settings.dial_level))
  }, [report?.settings.dial_level, campaign])
  const levels = useMemo(() => {
    const current = report?.settings.dial_level
    return current != null && !DIAL_LEVELS.includes(current) ? [...DIAL_LEVELS, current].sort((a, b) => a - b) : DIAL_LEVELS
  }, [report?.settings.dial_level])
  const apply = useMutation({
    mutationFn: async () => {
      const ids = (report?.campaigns ?? []).filter((c) => !campaign || c.id === Number(campaign) || c.parent_id === Number(campaign)).map((c) => c.id)
      const rows = await readDirectory<CampaignRow>(base + '/campaigns', new AbortController().signal)
      for (const id of ids) {
        const row = rows.find((r) => r.id === id)
        if (!row) continue
        await apiRequest(base + '/campaigns/' + id, {
          method: 'PATCH',
          body: JSON.stringify({ expected_revision: row.configuration.revision, options: { ...row.configuration.options, dial_level: Number(level) } }),
        })
      }
    },
    onSuccess: () => cache.invalidateQueries({ queryKey: ['monitoring-main', session?.id, orgId] }),
  })
  const scopedCount = (report?.campaigns ?? []).filter((c) => !campaign || c.id === Number(campaign) || c.parent_id === Number(campaign)).length
  const confirmApply = () => {
    if (!level) return
    if (scopedCount > 1 && !window.confirm(`Set the dial level to ${level} on ${scopedCount} campaigns?`)) return
    apply.mutate()
  }

  if (!orgId) return <Skeleton label="Loading live monitoring" />
  if (query.isPending) return <Skeleton label="Loading live monitoring" />
  if (query.isError && !report) return <ErrorState message="The live report could not be loaded." retry={() => void query.refetch()} />
  if (!report) return null

  const live = report.live
  const groups = report.campaigns.filter((c) => parentCampaign !== '' && String(c.parent_id ?? '') === parentCampaign)
  const agentsLabel = report.scope.team ? report.scope.team : 'All teams'
  const socketLive = stream === 'live'
  const metric = (value: number, label: string) => (
    <div className="rt-metric"><b>{value}</b><span>{label}</span></div>
  )

  return (
    <div className="rt-page" aria-label="Live monitoring">
      <section className="rt-bar">
        <Link className="rt-back" to="/dashboard">← Call Monitoring</Link>
        <h1 className="rt-title">Real-Time Main Report: <span>{report.scope.label}</span></h1>
        <label className="rt-inline">Campaign
          <select aria-label="Campaign" className="rt-campaign" value={parentCampaign} onChange={(e) => set({ campaign: e.target.value, group: null })}>
            <option value="">All campaigns</option>
            {report.campaigns.filter((c) => !c.parent_id).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </label>
        <label className="rt-inline">Group
          <select aria-label="Group" value={group} onChange={(e) => set({ campaign: parentCampaign, group: e.target.value })} disabled={!parentCampaign || !groups.length}>
            <option value="">All groups</option>
            {groups.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </label>
        <label className="rt-inline">Dial Level:
          <select aria-label="Dial level" value={level} onChange={(e) => setLevel(e.target.value)} disabled={!canTune}>
            {level === '' && <option value="">—</option>}
            {levels.map((v) => <option key={v} value={v}>{v}</option>)}
          </select>
        </label>
        <button type="button" className="rt-apply" onClick={confirmApply} disabled={!canTune || !level || apply.isPending}>{apply.isPending ? 'Applying…' : 'Apply'}</button>
        <span className="rt-dialer"><i className={report.settings.dialer === 'ON' ? 'on' : ''} />DIALLER {report.settings.dialer}</span>
        <span className="rt-spacer" />
        <button type="button" className="rt-reload" onClick={() => void query.refetch()} disabled={query.isFetching}>RELOAD NOW</button>
        <label className="rt-inline">Auto refresh
          <select aria-label="Auto refresh" value={refreshSeconds} onChange={(e) => set({ refresh: e.target.value })}>
            {REFRESH_CHOICES.map((s) => <option key={s} value={s}>{s === 0 ? 'Off' : s + ' s'}</option>)}
          </select>
        </label>
        <span className="rt-count rt-sr" role="status">
          {socketLive ? 'Live updates connected' : 'Waiting for the live connection'} <i className={socketLive ? 'on' : 'warn'} />
        </span>
      </section>
      {apply.isError && <p className="rt-error" role="alert">The dial level could not be saved. Reload and try again.</p>}

      <section className="rt-options">
        <div className="rt-scope"><b>Report options</b> · {report.scope.campaign_id ? report.scope.label : 'all campaigns'} · {report.scope.team ?? 'all user groups'} · all in-groups</div>
        <nav className="rt-quick" aria-label="Quick filters">
          <button type="button" className={!team ? 'is-on' : ''} onClick={() => set({ team: null })}>ALL AGENTS</button>
          {report.teams.map((t) => (
            <button key={t.id} type="button" className={team === String(t.id) ? 'is-on' : ''} onClick={() => set({ team: String(t.id) })}>{t.name.toUpperCase()} ONLY</button>
          ))}
          <button type="button" className={hideWaiting ? 'is-on' : ''} onClick={() => set({ hide_waiting: hideWaiting ? null : '1' })}>{hideWaiting ? 'SHOW' : 'HIDE'} WAITING CALLS</button>
          <button type="button" className={more ? 'is-on' : ''} onClick={() => set({ more: more ? null : '1' })}>{more ? '−VIEW LESS' : '+VIEW MORE'}</button>
          <button type="button" className={hidePaused ? 'is-on' : ''} onClick={() => set({ hide_paused: hidePaused ? null : '1' })}>{hidePaused ? 'SHOW' : 'HIDE'} PAUSED AGENTS</button>
        </nav>
      </section>

      <section className="rt-stats" aria-label="Dialer statistics">
        <dl>
          <div><dt>DIAL LEVEL:</dt><dd>{report.settings.dial_level ?? '—'}</dd></div>
          <div><dt>HOPPER (RINGING / TARGET):</dt><dd>{report.settings.hopper_target == null ? '—' : report.ringing_calls.length + ' / ' + report.settings.hopper_target}</dd></div>
          <div><dt>DIALABLE LEADS:</dt><dd>{report.leads.dialable}</dd></div>
          <div><dt>CALLBACKS:</dt><dd>{report.leads.callbacks}</dd></div>
          <div><dt>ACTIVE FILES:</dt><dd>{report.leads.active_files}</dd></div>
        </dl>
        <dl>
          <div><dt>CALLS TODAY:</dt><dd>{report.today.calls}</dd></div>
          <div><dt>DROPPED / ANSWERED:</dt><dd>{report.today.dropped} / {report.today.answered}</dd></div>
          <div><dt>DROPPED PERCENT:</dt><dd>{report.today.drop_percent}%</dd></div>
          <div><dt>TALKED TODAY:</dt><dd>{hms(report.today.talk_seconds)}</dd></div>
          <div><dt>AGENTS (READY):</dt><dd>{live.agents_waiting}</dd></div>
        </dl>
        <dl>
          <div><dt>DIAL METHOD:</dt><dd>{report.settings.dial_method ?? '—'}</dd></div>
          <div><dt>AUTO-DIAL:</dt><dd className={report.settings.auto_dial ? 'rt-on' : 'rt-off'}>{report.settings.auto_dial ? 'ON' : 'OFF'}</dd></div>
          <div><dt>RING TIME:</dt><dd>{report.settings.ring_seconds ?? '—'} s · <span className="rt-sub">MAX WAIT:</span> {report.settings.max_wait_seconds ?? '—'} s</dd></div>
          <div><dt>TIME:</dt><dd>{new Date(now).toLocaleString()}</dd></div>
          {more && <div><dt>DIALLER:</dt><dd className="rt-off">{report.settings.dialer}</dd></div>}
        </dl>
      </section>

      <section className="rt-live" aria-label="Live counts">
        <div className="rt-grid">
          {metric(live.active_calls, 'current active calls')}
          {metric(live.ringing, 'calls ringing')}
          {!hideWaiting && metric(live.waiting, 'calls waiting for agents')}
          {metric(live.connecting, 'calls being connected')}
          {metric(live.agents_logged_in, 'agents logged in')}
          {metric(live.agents_in_calls, 'agents in calls')}
          {metric(live.agents_waiting, 'agents waiting')}
          {metric(live.agents_paused, 'paused agents')}
        </div>
      </section>

      <section className="rt-table rt-ringing" aria-label="Calls ringing">
        <p className="rt-caption">Calls ringing now · dialer · {report.ringing_calls.length}</p>
        <table>
          <thead><tr>{['STATUS', 'CAMPAIGN', 'CUSTOMER', 'RINGING'].map((h) => <th key={h}>{h}</th>)}</tr></thead>
          <tbody>
            {report.ringing_calls.length === 0 && <tr><td className="rt-empty" colSpan={4}>No calls are ringing.</td></tr>}
            {report.ringing_calls.map((call) => (
              <tr key={call.id} className="tone-ringing">
                <td>RINGING</td><td>{call.campaign}</td><td>{call.number}</td><td>{clock(call.seconds + elapsed)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>

      <section className="rt-table" aria-label="Agents time on calls">
        {canListen && (listenPhone.state === 'listening' || listenNote || listenPhone.problem || wantListen) && (
          <div className={'rt-listen' + (listenPhone.state === 'listening' ? ' on' : '')} role="status">
            {listenPhone.state === 'listening'
              ? <><Headphones size={15} aria-hidden /><span>Listening to <b>{listenPhone.agent}</b> (you cannot be heard)</span>
                  <button type="button" onClick={listenPhone.stop}><Square size={12} aria-hidden />Stop</button></>
              : <span>{listenPhone.problem || (wantListen && !listenNote ? (listenReady ? 'Your softphone is ringing…' : 'Connecting your listening phone…') : listenNote)}</span>}
          </div>
        )}
        <p className="rt-caption">Agents Time On Calls · {agentsLabel} · {new Date(now).toLocaleString()}</p>
        <table>
          <thead><tr>{[...['STATION', 'USER', 'TEAM', 'STATUS', 'MM:SS', 'CAMPAIGN', 'CALLS', 'CUSTOMER', 'BOT', 'IN-GROUPS'], ...(canListen ? ['LISTEN'] : [])].map((h) => <th key={h}>{h}</th>)}</tr></thead>
          <tbody>
            {report.agents.length === 0 && <tr><td className="rt-empty" colSpan={canListen ? 11 : 10}>No agents are logged in.</td></tr>}
            {report.agents.map((a) => {
              const seconds = a.seconds + elapsed
              return (
                <tr key={a.id} className={'tone-' + tone(a.status, seconds)}>
                  <td>{a.station ?? '—'}</td><td>{a.user}</td><td>{a.team ?? '—'}</td><td>{a.status}{a.pause_code ? ' · ' + a.pause_code : ''}</td><td>{clock(seconds)}</td>
                  <td>{a.campaign ?? '—'}</td><td>{a.calls}</td><td>{a.customer ?? '—'}</td><td>{a.bot ?? '—'}</td><td>{a.in_groups ?? '—'}</td>
                  {canListen && <td className="rt-listen-cell">{a.status === 'INCALL' && a.id.startsWith('user:')
                    ? <button type="button" className="rt-listen-btn" title={'Listen to ' + a.user} aria-label={'Listen to ' + a.user}
                        disabled={listen.isPending || wantListen || listenPhone.state === 'listening' || phoneDetails.isPending}
                        onClick={() => startListen(Number(a.id.slice(5)))}><Headphones size={14} aria-hidden /></button>
                    : null}</td>}
                </tr>
              )
            })}
          </tbody>
        </table>
        <p className="rt-foot">{report.agents.length} agents logged in on all servers</p>
      </section>

      <section className="rt-legend" aria-label="Colour legend">
        {LEGEND.map(([cls, label]) => <div key={cls}><i className={'tone-' + cls} />{label}</div>)}
      </section>
    </div>
  )
}
