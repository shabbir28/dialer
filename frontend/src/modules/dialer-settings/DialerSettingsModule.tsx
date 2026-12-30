import { FiltersPanel } from '../filters/FiltersModule'
import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ChevronDown } from 'lucide-react'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import '../scripts/scripts.css'
import './dialer-settings.css'

interface CampaignSettings {
  id: number
  name: string
  saved: boolean
  dial_level: number
  dial_timeout: number
  time_zones: string[]
  states: string[]
  hopper_target: number
  ringing: number
  amd_enabled: boolean
  vicidial_rules?: boolean
}
interface Options {
  dial_levels: { level: number; calls: number }[]
  timeout: { min: number; max: number; default: number }
  time_zones: { key: string; label: string; states: string[] }[]
  states: string[]
}
interface SettingsResponse {
  campaigns: CampaignSettings[]
  options: Options
}
interface HopperCall {
  id: number
  campaign: string
  number: string
  state: string | null
  status: 'ringing' | 'answered' | 'no_answer' | 'machine'
  disposition: string | null
  seconds: number
  placed_at: string
}
interface HopperQueue {
  campaign_id: number
  campaign: string
  lists: { id: number; name: string; active: boolean; order: string; leads: number; left: number }[]
  agents_active: number
  agents_signed_in: number
  next: { number: string; state: string | null; list: number }[]
  blockers: string[]
}
interface HopperResponse {
  summary: { ringing: number; target: number; answered_today: number; no_answer_today: number }
  calls: HopperCall[]
  queue: HopperQueue[]
}

const summarize = (chosen: string[], all: string, short = (v: string) => v) =>
  chosen.length === 0 ? all : chosen.length <= 3 ? chosen.map(short).join(', ') : chosen.slice(0, 3).map(short).join(', ') + ' +' + (chosen.length - 3)

/** One whole campaign as one row: how many calls ring together (dial level), how long they ring, and which time zones and states may be called. */
function CampaignRow({ campaign, options, url }: { campaign: CampaignSettings; options: Options; url: string }) {
  const { notify } = useWorkspace(),
    client = useQueryClient()
  const [level, setLevel] = useState(campaign.dial_level),
    [timeout, setTimeoutValue] = useState(String(campaign.dial_timeout)),
    [zones, setZones] = useState<string[]>(campaign.time_zones),
    [states, setStates] = useState<string[]>(campaign.states),
    [amd, setAmd] = useState(campaign.amd_enabled),
    [rules, setRules] = useState(!!campaign.vicidial_rules),
    [open, setOpen] = useState(false)
  useEffect(() => {
    setLevel(campaign.dial_level)
    setTimeoutValue(String(campaign.dial_timeout))
    setZones(campaign.time_zones)
    setStates(campaign.states)
    setAmd(campaign.amd_enabled)
    setRules(!!campaign.vicidial_rules)
  }, [campaign])
  const calls = options.dial_levels.find((l) => l.level === level)?.calls ?? 0
  const same = (a: string[], b: string[]) => a.length === b.length && a.every((v) => b.includes(v))
  // Only a row with changes of its own can be saved: a Save button never saves another campaign by mistake.
  const dirty = level !== campaign.dial_level || Number(timeout) !== campaign.dial_timeout || !same(zones, campaign.time_zones) || !same(states, campaign.states)
    || amd !== campaign.amd_enabled || rules !== !!campaign.vicidial_rules
  const toggle = (list: string[], value: string) => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value])
  const save = useMutation({
    mutationFn: () =>
      apiRequest(url + '/' + campaign.id, {
        method: 'PUT',
        body: JSON.stringify({ dial_level: level, dial_timeout: Number(timeout), time_zones: zones, states, amd_enabled: amd, vicidial_rules: rules }),
      }),
    onSuccess: async () => {
      notify('Dialer settings saved for ' + campaign.name)
      await client.invalidateQueries({ queryKey: ['dialer-settings'] })
    },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'Could not save the dialer settings'),
  })
  const zoneShort = (key: string) => options.time_zones.find((z) => z.key === key)?.label.replace(/ \(.*\)/, '') ?? key
  return (
    <>
      <tr className={'dset-row-main' + (open ? ' open' : '')}>
        <td>
          <div className="dset-name">
            <strong>{campaign.name}</strong>
            <span className={'dset-state' + (campaign.ringing > 0 ? ' on' : '')}>
              <i /> {campaign.ringing > 0 ? campaign.ringing + ' ringing' : campaign.saved ? 'Idle' : 'Not configured'}{campaign.amd_enabled ? ' · AMD on' : ''}{campaign.vicidial_rules ? ' · VICIdial rules' : ''}
              {dirty && <em className="dset-unsaved"> · Unsaved changes</em>}
            </span>
          </div>
        </td>
        <td>
          <button type="button" className="dset-cover" aria-expanded={open} onClick={() => setOpen(!open)}>
            <span>
              <b>{summarize(zones, 'All zones', zoneShort)}</b>
              <small>{summarize(states, 'All states')}</small>
            </span>
            <ChevronDown size={14} aria-hidden="true" />
          </button>
        </td>
        <td className="dset-act">
          {dirty && (
            <Button variant="primary" disabled={save.isPending} onClick={() => save.mutate()} title={'Save ' + campaign.name}>
              {save.isPending ? 'Saving…' : 'Save'}
            </Button>
          )}
        </td>
      </tr>
      {open && (
        <tr className="dset-row-open">
          <td colSpan={3}>
            <div className="dset-picker">
              <div>
                <h3>
                  Time zones <em>{zones.length === 0 ? 'all zones are called' : zones.length + ' selected'}</em>
                </h3>
                <div className="dset-pills">
                  {options.time_zones.map((zone) => (
                    <label key={zone.key} className="dset-pill">
                      <input type="checkbox" checked={zones.includes(zone.key)} onChange={() => setZones(toggle(zones, zone.key))} />
                      <span>{zone.label}</span>
                    </label>
                  ))}
                </div>
              </div>
              <div>
                <h3>
                  States <em>{states.length === 0 ? 'all states are called' : states.length + ' selected'}</em>
                  {states.length > 0 && (
                    <button type="button" className="dset-clear" onClick={() => setStates([])}>
                      Clear
                    </button>
                  )}
                </h3>
                <div className="dset-pills">
                  {options.states.map((state) => (
                    <label key={state} className="dset-pill">
                      <input type="checkbox" checked={states.includes(state)} onChange={() => setStates(toggle(states, state))} />
                      <span>{state}</span>
                    </label>
                  ))}
                </div>
              </div>
              <div className="dset-toggles">
                <label className="dset-toggle">
                  <input type="checkbox" role="switch" checked={amd} onChange={() => setAmd(!amd)} />
                  <i aria-hidden="true" />
                  <span>
                    <b>Detect answering machines</b>
                    <small>A machine is hung up and saved as the Answering machine disposition.</small>
                  </span>
                </label>
                <label className="dset-toggle">
                  <input type="checkbox" role="switch" checked={rules} onChange={() => setRules(!rules)} />
                  <i aria-hidden="true" />
                  <span>
                    <b>Follow VICIdial rules</b>
                    <small>Dial Method, Auto Dial Level, Dial Statuses and Lead Recycle come from the campaign screen. Answered calls ring this campaign's agents only. MANUAL dials nothing.</small>
                  </span>
                </label>
              </div>
              <div className="dset-foot">
                <p className="dset-hint">
                  This campaign rings <b>{calls}</b> {calls === 1 ? 'call' : 'calls'} together (level {level}) and gives up after {timeout} seconds. Change the dial level and dial timeout on Call Monitoring.
                </p>
                {dirty && <span className="dset-unsaved">Unsaved changes</span>}
                <Button variant="primary" disabled={save.isPending || !dirty} onClick={() => save.mutate()}>
                  {save.isPending ? 'Saving…' : 'Save ' + campaign.name}
                </Button>
              </div>
            </div>
          </td>
        </tr>
      )}
    </>
  )
}

const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')

function Hopper({ url }: { url: string }) {
  // The ring time of a ringing call ticks every second between the refreshes.
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [])
  const query = useQuery({
    queryKey: ['dialer-hopper', url],
    refetchInterval: 3000,
    queryFn: ({ signal }) => apiRequest<HopperResponse>(url + '/hopper', { signal }).then((r) => r.data),
  })
  if (query.isLoading) return <Skeleton />
  if (query.isError || !query.data) return <ErrorState message="Could not load the hopper." retry={() => void query.refetch()} />
  const { summary, calls, queue } = query.data
  const waiting = queue.reduce((sum, c) => sum + c.next.length, 0)
  const elapsed = Math.max(0, Math.floor((now - query.dataUpdatedAt) / 1000))
  const ringing = calls.filter((call) => call.status === 'ringing'),
    finished = calls.filter((call) => call.status !== 'ringing')
  return (
    <>
      <div className="dset-tiles">
        <div><b>{summary.ringing}</b><span>Ringing now</span></div>
        <div><b>{summary.target}</b><span>Hopper target</span></div>
        <div><b>{waiting}</b><span>Next in line</span></div>
        <div><b>{summary.answered_today}</b><span>Answered today</span></div>
        <div><b>{summary.no_answer_today}</b><span>No answer today (NA)</span></div>
      </div>
      {queue.map((q) => (
        <section key={q.campaign_id} className="rt-hopper dset-queue" aria-label={'Leads waiting for ' + q.campaign}>
          <p className="rt-hopper-caption">
            Leads waiting · {q.campaign} · agents Active {q.agents_active} of {q.agents_signed_in} signed in
          </p>
          {q.blockers.map((why) => <p key={why} className="dset-why" role="status">{why}</p>)}
          <table>
            <thead>
              <tr>{['LEAD LIST', 'SWITCH', 'ORDER', 'LEADS', 'NOT CALLED YET'].map((h) => <th key={h}>{h}</th>)}</tr>
            </thead>
            <tbody>
              {q.lists.length === 0 && <tr><td className="rt-hopper-empty" colSpan={5}>No lead list is attached to this campaign.</td></tr>}
              {q.lists.map((l) => (
                <tr key={l.id} className={l.active ? 'rt-answered' : ''}>
                  <td>{l.name}</td><td><span className={'dset-switch ' + (l.active ? 'on' : 'off')}>{l.active ? 'ON' : 'OFF'}</span></td><td>{l.order === 'random' ? 'Random' : 'From the top'}</td><td>{l.leads.toLocaleString()}</td><td>{l.left.toLocaleString()}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {q.next.length > 0 && (
            <table>
              <thead>
                <tr>{['NEXT IN LINE', 'CUSTOMER', 'STATE'].map((h) => <th key={h}>{h}</th>)}</tr>
              </thead>
              <tbody>
                {q.next.map((n, i) => (
                  <tr key={i}><td>#{i + 1}</td><td>{n.number}</td><td>{n.state ?? '—'}</td></tr>
                ))}
              </tbody>
            </table>
          )}
        </section>
      ))}
      <section className="rt-hopper" aria-label="Calls ringing now">
        <p className="rt-hopper-caption">Calls ringing now · dialer · {ringing.length}</p>
        <table>
          <thead>
            <tr>{['STATUS', 'CAMPAIGN', 'CUSTOMER', 'RINGING'].map((h) => <th key={h}>{h}</th>)}</tr>
          </thead>
          <tbody>
            {ringing.length === 0 && (
              <tr><td className="rt-hopper-empty" colSpan={4}>No calls are ringing.</td></tr>
            )}
            {ringing.map((call) => (
              <tr key={call.id} className="rt-ringing">
                <td>RINGING</td>
                <td>{call.campaign}</td>
                <td>{call.number}</td>
                <td>{clock(call.seconds + elapsed)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
      <section className="rt-hopper rt-hopper-done" aria-label="Recent calls">
        <p className="rt-hopper-caption">Recent calls · last hour · answered and not answered (NA)</p>
        <table>
          <thead>
            <tr>{['STATUS', 'CAMPAIGN', 'CUSTOMER', 'PLACED', 'DISPOSITION'].map((h) => <th key={h}>{h}</th>)}</tr>
          </thead>
          <tbody>
            {finished.length === 0 && (
              <tr><td className="rt-hopper-empty" colSpan={5}>No finished calls yet.</td></tr>
            )}
            {finished.map((call) => (
              <tr key={call.id} className={'rt-' + call.status}>
                <td>{call.status === 'answered' ? 'ANSWERED' : call.status === 'machine' ? 'MACHINE' : 'NO ANSWER'}</td>
                <td>{call.campaign}</td>
                <td>{call.number}</td>
                <td>{new Date(call.placed_at).toLocaleTimeString()}</td>
                <td>{call.disposition ?? '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  )
}

/** The campaign-wise dialer settings page and the live hopper. */
export function DialerSettings() {
  const { orgId } = useWorkspace(),
    [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'hopper' ? 'hopper' : params.get('tab') === 'settings' ? 'settings' : 'filters'
  const url = '/api/v1/organizations/' + orgId + '/dialer-settings'
  const settings = useQuery({
    queryKey: ['dialer-settings', orgId],
    enabled: Boolean(orgId),
    queryFn: ({ signal }) => apiRequest<SettingsResponse>(url, { signal }).then((r) => r.data),
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc dset-page">
      <PageHeader title="Filters" description="Lead filters (VICIdial Filter SQL) a campaign uses as its Lead Filter, each campaign's time zones, states and dialing switches, and the live hopper." />
      <nav className="sc-tabs" aria-label="Filters screens">
        <button type="button" className={tab === 'filters' ? 'on' : ''} onClick={() => setParams({})}>Filters</button>
        <button type="button" className={tab === 'settings' ? 'on' : ''} onClick={() => setParams({ tab: 'settings' })}>Campaign settings</button>
        <button type="button" className={tab === 'hopper' ? 'on' : ''} onClick={() => setParams({ tab: 'hopper' })}>Hopper (live)</button>
      </nav>
      {tab === 'filters' ? (
        <FiltersPanel />
      ) : tab === 'hopper' ? (
        <Hopper url={url} />
      ) : settings.isLoading ? (
        <Skeleton />
      ) : settings.isError || !settings.data ? (
        <ErrorState message="Could not load the dialer settings." retry={() => void settings.refetch()} />
      ) : settings.data.campaigns.length === 0 ? (
        <EmptyState title="No campaigns yet" />
      ) : (
        <div className="dset-wrap">
          <table className="dset-list">
            <thead>
              <tr>
                <th>Campaign</th>
                <th>Calls only to</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {settings.data.campaigns.map((campaign) => (
                <CampaignRow key={campaign.id} campaign={campaign} options={settings.data.options} url={url} />
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
