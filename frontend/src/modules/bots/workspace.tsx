import { useEffect, useRef, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bot, Settings2 } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import type { WorkspacePage } from '../../workspace-types'
import './bots.css'

interface VoiceBot {
  id: number
  name: string
  ip: string
  did: string | null
  campaign_id: number | null
  campaign: string | null
  active: boolean
  has_token: boolean
  whitelist: 'whitelisted' | 'pending' | 'unsupported' | 'unknown'
  mode: BotMode
  results: BotResults
}
/** What the bot did with the dialer's customers in the period: answered, handed to the agents, answered by an agent (rates in percent). */
interface BotResults {
  dialed: number
  answered: number
  transferred: number
  connected: number
  transfer_rate: number | null
  connect_rate: number | null
  conversion: number | null
}
type Period = 'today' | '7d' | '30d'
const periods: { value: Period; label: string }[] = [
  { value: 'today', label: 'Today' },
  { value: '7d', label: '7 days' },
  { value: '30d', label: '30 days' },
]
type BotMode = 'auto_dial' | 'outbound_transfer' | 'inbound'
const modeLabel: Record<BotMode, string> = {
  auto_dial: 'Auto dial → bot',
  outbound_transfer: 'Outbound call transfer',
  inbound: 'Bot calls us (inbound)',
}
const modeHelp: Record<BotMode, string> = {
  auto_dial: "The dialer's answered calls go to the bot first, then the bot hands the customer to an agent.",
  outbound_transfer: "An agent on an outbound call sends the customer to the bot with the Transfer → Bot button.",
  inbound: 'The bot calls in on its own and hands over to the agents; the dialer never sends it calls.',
}
const whitelistChip = {
  whitelisted: { tone: 'good', text: 'Whitelisted ✓' },
  pending: { tone: 'warn', text: 'Waiting for the call server…' },
  unsupported: { tone: 'neutral', text: 'Needs one IPv4 address' },
  unknown: { tone: 'neutral', text: 'Not checked' },
} as const
interface BotPing { bot_id: number; status: 'up' | 'down' | 'unsupported'; ms: number | null; sip_ms: number | null }
const HISTORY = 20
interface BotsResponse {
  bots: VoiceBot[]
  campaigns: { id: number; name: string }[]
  handover: { extension: string | null; queue: string; host: string; port: number }
}
interface Draft {
  name: string
  ip: string
  did: string
  campaign_id: string
  active: boolean
  mode: BotMode
}
const blank: Draft = { name: '', ip: '', did: '', campaign_id: '', active: false, mode: 'auto_dial' }

/** Registers the voice bots: the name, the IP address the call server accepts the bot from, an optional DID and the whole campaign it works for. */
function Bots() {
  const { orgId, notify } = useWorkspace(),
    client = useQueryClient()
  const url = '/api/v1/organizations/' + orgId + '/bots'
  const [editing, setEditing] = useState<{ id: number | null; draft: Draft } | null>(null),
    [problem, setProblem] = useState(''),
    [issued, setIssued] = useState<{ name: string; token: string } | null>(null),
    [period, setPeriod] = useState<Period>('today')
  const list = useQuery<BotsResponse>({
    queryKey: ['voice-bots', orgId, period],
    enabled: Boolean(orgId),
    placeholderData: (previous) => previous,
    // While the call server is still letting an address in, look again every 3 seconds; the results refresh every 30 seconds.
    refetchInterval: (query) => (query.state.data?.bots.some((b) => b.whitelist === 'pending') ? 3000 : 30000),
    queryFn: ({ signal }) => apiRequest<BotsResponse>(url + '?period=' + period, { signal }).then((r) => r.data),
  })
  // A live SIP ping of every bot server, every 2 seconds while the page is open; the last 20 answers give the average and the loss.
  const ping = useQuery<{ pings: BotPing[]; checked_at: string }>({
    queryKey: ['voice-bot-ping', orgId],
    enabled: Boolean(orgId) && (list.data?.bots.length ?? 0) > 0,
    refetchInterval: 2000,
    retry: false,
    queryFn: ({ signal }) => apiRequest<{ pings: BotPing[]; checked_at: string }>(url + '/ping', { signal }).then((r) => r.data),
  })
  const history = useRef(new Map<number, (number | null)[]>())
  useEffect(() => {
    for (const p of ping.data?.pings ?? []) {
      if (p.status === 'unsupported') continue
      history.current.set(p.bot_id, [...(history.current.get(p.bot_id) ?? []), p.ms].slice(-HISTORY))
    }
  }, [ping.data])
  const resultCell = ({ results: r }: VoiceBot) => (
    <span className="bots-conv" title="Conversion: of the calls the bot answered, the share an agent answered after the bot's transfer">
      <b className={r.conversion === null ? 'none' : r.conversion >= 50 ? 'good' : r.conversion >= 20 ? 'fair' : 'low'}>{r.conversion === null ? '—' : r.conversion + '%'}</b>
      <small>
        {r.answered === 0
          ? r.dialed + ' dialed · none answered'
          : r.answered + ' answered → ' + r.transferred + ' transferred' + (r.transfer_rate === null ? '' : ' (' + r.transfer_rate + '%)') + ' → ' + r.connected + ' to agent'}
      </small>
    </span>
  )
  const pingCell = (bot: VoiceBot) => {
    const now = ping.data?.pings.find((p) => p.bot_id === bot.id)
    if (!now) return <span className="bots-ping-wait">{ping.isError ? 'Not available' : 'Checking…'}</span>
    if (now.status === 'unsupported') return <span className="bots-ping-wait">Needs a public IPv4</span>
    const last = history.current.get(bot.id) ?? [],
      answered = last.filter((v): v is number => v !== null)
    return (
      <span className={'bots-ping ' + (now.status === 'up' ? 'up' : 'down')} title="Ping (ICMP) of the bot's server; the SIP line is a SIP OPTIONS ping to its port 5060">
        <i aria-hidden="true" />
        <b>{now.status === 'up' ? now.ms?.toFixed(1) + ' ms' : 'No answer'}</b>
        <small>{answered.length > 0 ? 'avg ' + (answered.reduce((a, v) => a + v, 0) / answered.length).toFixed(1) + ' ms · ' : ''}lost {last.length - answered.length}/{last.length}</small>
        {now.status === 'up' && <small className={now.sip_ms === null ? 'bots-sip-off' : ''}>{now.sip_ms === null ? 'SIP: no reply to OPTIONS' : 'SIP ' + now.sip_ms.toFixed(1) + ' ms'}</small>}
      </span>
    )
  }
  // Tell the user when an address has been let in on the call server.
  const seen = useRef(new Map<number, string>())
  useEffect(() => {
    for (const bot of list.data?.bots ?? []) {
      if (bot.whitelist === 'whitelisted' && seen.current.get(bot.id) === 'pending') notify('IP ' + bot.ip + ' is whitelisted on the call server')
      seen.current.set(bot.id, bot.whitelist)
    }
  }, [list.data]) // eslint-disable-line react-hooks/exhaustive-deps
  const save = useMutation({
    mutationFn: ({ id, draft }: { id: number | null; draft: Draft }) =>
      apiRequest(id === null ? url : url + '/' + id, {
        method: id === null ? 'POST' : 'PUT',
        body: JSON.stringify({
          name: draft.name.trim(),
          ip: draft.ip.trim(),
          did: draft.did.replace(/\D/g, '') || null,
          campaign_id: draft.campaign_id === '' ? null : Number(draft.campaign_id),
          active: draft.active,
          mode: draft.mode,
        }),
      }),
    onSuccess: async () => {
      setEditing(null)
      setProblem('')
      notify('Bot saved. Its IP address is being whitelisted on the call server…')
      await client.invalidateQueries({ queryKey: ['voice-bots'] })
    },
    onError: (cause) => setProblem(cause instanceof Error ? cause.message : 'The bot could not be saved'),
  })
  // A new hand-over token: the bot sends it with its "customer wants an agent" signal. It is shown once; the old one stops working.
  const issue = useMutation({
    mutationFn: (bot: VoiceBot) => apiRequest<{ token: string }>(url + '/' + bot.id + '/token', { method: 'POST' }).then((r) => ({ name: bot.name, token: r.data.token })),
    onSuccess: async (result) => {
      setIssued(result)
      await client.invalidateQueries({ queryKey: ['voice-bots'] })
    },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'The token could not be created'),
  })
  const remove = useMutation({
    mutationFn: (id: number) => apiRequest(url + '/' + id, { method: 'DELETE' }),
    onSuccess: async () => {
      notify('Bot removed')
      await client.invalidateQueries({ queryKey: ['voice-bots'] })
    },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'The bot could not be removed'),
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  const open = (bot?: VoiceBot) => {
    setProblem('')
    setEditing(
      bot
        ? { id: bot.id, draft: { name: bot.name, ip: bot.ip, did: bot.did ?? '', campaign_id: bot.campaign_id === null ? '' : String(bot.campaign_id), active: bot.active, mode: bot.mode } }
        : { id: null, draft: blank },
    )
  }
  const submit = (event: FormEvent) => {
    event.preventDefault()
    if (editing) save.mutate(editing)
  }
  const set = (patch: Partial<Draft>) => editing && setEditing({ ...editing, draft: { ...editing.draft, ...patch } })
  return (
    <div className="bots-page">
      <PageHeader title="Bots" description="A voice bot talks to the customer first, then hands the call to a free agent of the campaign.">
        <Button variant="primary" onClick={() => open()}>Add bot</Button>
      </PageHeader>
      {list.isLoading ? (
        <Skeleton />
      ) : list.isError || !list.data ? (
        <ErrorState message="Could not load the bots." retry={() => void list.refetch()} />
      ) : list.data.bots.length === 0 ? (
        <section className="panel bots-soon" role="status">
          <h2>No bots yet</h2>
          <p>Add a bot with its name and the IP address it calls from. Give it a DID and a campaign, then switch it on, and that campaign&apos;s answered calls go to the bot first.</p>
        </section>
      ) : (
        <section className="panel bots-panel">
          <div className="bots-toolbar">
            <span>Bot → agent conversion</span>
            <div className="bots-period" role="group" aria-label="Results period">
              {periods.map((p) => (
                <button key={p.value} type="button" aria-pressed={period === p.value} className={period === p.value ? 'on' : ''} onClick={() => setPeriod(p.value)}>{p.label}</button>
              ))}
            </div>
          </div>
          <table className="bots-table">
            <thead>
              <tr>{['Name', 'Conversion', 'Allowed IP', 'Whitelist', 'Ping', 'DID', 'Campaign', 'Mode', 'State', 'Token', ''].map((h) => <th key={h}>{h}</th>)}</tr>
            </thead>
            <tbody>
              {list.data.bots.map((bot) => (
                <tr key={bot.id}>
                  <td>{bot.name}</td>
                  <td>{resultCell(bot)}</td>
                  <td>{bot.ip}</td>
                  <td><Status tone={whitelistChip[bot.whitelist].tone}>{whitelistChip[bot.whitelist].text}</Status></td>
                  <td>{pingCell(bot)}</td>
                  <td>{bot.did ?? '—'}</td>
                  <td>{bot.campaign ?? '—'}</td>
                  <td>
                    <select className="bots-mode" aria-label={'Mode of ' + bot.name} title={modeHelp[bot.mode]} value={bot.mode} disabled={save.isPending}
                      onChange={(e) => save.mutate({ id: bot.id, draft: { name: bot.name, ip: bot.ip, did: bot.did ?? '', campaign_id: bot.campaign_id === null ? '' : String(bot.campaign_id), active: bot.active, mode: e.target.value as BotMode } })}>
                      {(Object.keys(modeLabel) as BotMode[]).map((m) => <option key={m} value={m}>{modeLabel[m]}</option>)}
                    </select>
                  </td>
                  <td><Status tone={bot.active ? 'good' : 'neutral'}>{bot.active ? 'On' : 'Off'}</Status></td>
                  <td>{bot.has_token ? 'Set' : 'None'}</td>
                  <td className="bots-actions">
                    <Button variant="quiet" disabled={issue.isPending} onClick={() => { if (!bot.has_token || window.confirm('A new token stops the old one working. Continue?')) issue.mutate(bot) }}>{bot.has_token ? 'New token' : 'Make token'}</Button>
                    <Button variant="quiet" onClick={() => open(bot)}>Edit</Button>
                    <Button variant="quiet" disabled={remove.isPending} onClick={() => { if (window.confirm('Remove the bot ' + bot.name + '?')) remove.mutate(bot.id) }}>Remove</Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
      <p className="bots-note">
        The call server must accept the bot&apos;s IP address and know its number before a bot is switched on: that is set up on the call server by its operator. A bot that is Off, or has no DID, takes no calls.
      </p>
      {issued && list.data && (() => {
        const h = list.data.handover
        const host = h.host || '<your call server IP>'
        const webhook = window.location.origin + '/api/v1/bot-handover'
        const message = [
          'Send the call to the dialer on this extension:',
          h.extension ? 'Extension : ' + h.extension : 'Extension : ' + h.queue,
          'IP        : ' + host,
          'Port      : ' + h.port + ' (UDP)',
          'Codec     : ulaw / alaw',
          'Address   : sip:' + (h.extension ?? h.queue) + '@' + host + ':' + h.port,
          '',
          'Or, if SIP transfer is not possible, send an HTTPS signal when the customer wants an agent:',
          'POST ' + webhook,
          'Authorization: Bearer ' + issued.token,
          'Content-Type: application/json',
          '{"number": "<customer number>"}',
          '',
          'Calls are accepted only from the bot\'s registered IP address.',
        ].join('\n')
        return (
          <Modal title={'Token for ' + issued.name} onClose={() => setIssued(null)}>
            <p>Copy it now: it is shown once. Give the bot the call extension below; the token is only for the HTTPS signal.</p>
            <dl className="bots-handover">
              <div><dt>Call extension</dt><dd>{h.extension ?? h.queue}</dd></div>
              <div><dt>IP</dt><dd>{host}</dd></div>
              <div><dt>Port</dt><dd>{h.port} (UDP)</dd></div>
              <div><dt>Webhook</dt><dd>POST {webhook}</dd></div>
            </dl>
            <input readOnly className="bots-token" value={issued.token} onFocus={(e) => e.currentTarget.select()} aria-label="Hand-over token" />
            <div className="bots-actions">
              <Button onClick={() => { void navigator.clipboard?.writeText(issued.token); notify('Token copied') }}>Copy token</Button>
              <Button variant="primary" onClick={() => { void navigator.clipboard?.writeText(message); notify('Message for the bot copied') }}>Copy full message for the bot</Button>
            </div>
          </Modal>
        )
      })()}
      {editing && (
        <Modal title={editing.id === null ? 'Add bot' : 'Edit bot'} onClose={() => { if (!save.isPending) setEditing(null) }}>
          <form className="space-y-4" onSubmit={submit}>
            <Field label="Bot name"><input required maxLength={60} value={editing.draft.name} onChange={(e) => set({ name: e.target.value })} /></Field>
            <Field label="Allowed IP address (one IPv4 address is needed to switch the bot on)"><input required maxLength={64} value={editing.draft.ip} onChange={(e) => set({ ip: e.target.value })} /></Field>
            <Field label="DID or extension of the bot (optional, e.g. 77777)"><input inputMode="numeric" maxLength={20} value={editing.draft.did} onChange={(e) => set({ did: e.target.value.replace(/[^\d]/g, '') })} /></Field>
            <Field label="Campaign">
              <select value={editing.draft.campaign_id} onChange={(e) => set({ campaign_id: e.target.value })}>
                <option value="">No campaign</option>
                {list.data?.campaigns.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </Field>
            <Field label="How the bot works">
              <select value={editing.draft.mode} onChange={(e) => set({ mode: e.target.value as BotMode })}>
                {(Object.keys(modeLabel) as BotMode[]).map((m) => <option key={m} value={m}>{modeLabel[m]}</option>)}
              </select>
            </Field>
            <p className="bots-note">{modeHelp[editing.draft.mode]}</p>
            <label className="checkbox-row">
              <input type="checkbox" checked={editing.draft.active} onChange={(e) => set({ active: e.target.checked })} /> Bot on (needs a DID)
            </label>
            {problem && <p role="alert" className="bots-problem">{problem}</p>}
            <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Save'}</Button>
          </form>
        </Modal>
      )}
    </div>
  )
}

/** Bot Settings: what the bot switch does. The per-campaign switch lives on each bot. */
function BotSettings() {
  return (
    <div className="bots-page">
      <PageHeader title="Bot Settings" description="How bot calls work." />
      <section className="panel bots-plan">
        <h2>Flow</h2>
        <ul>
          <li><strong>Dialer calls the customer</strong><span>The campaign&apos;s hopper rings the numbers as set on Filters and Call Monitoring (level, timeout, time zones, states).</span></li>
          <li><strong>Bot talks first</strong><span>When the customer answers, the call goes to the campaign&apos;s bot (the bot that is On and has a DID).</span></li>
          <li><strong>Hand over to an agent</strong><span>When the bot is done, the customer is connected to a free agent of the campaign.</span></li>
        </ul>
      </section>
    </div>
  )
}

export default [
  { path: '/bots', title: 'Bots', group: 'Bots', icon: Bot, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: Bots },
  { path: '/bot-settings', title: 'Bot Settings', group: 'Bots', icon: Settings2, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: BotSettings },
] satisfies WorkspacePage[]
