import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ChevronDown, ChevronUp } from 'lucide-react'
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
  status: 'ringing' | 'answered' | 'no_answer'
  disposition: string | null
  seconds: number
  placed_at: string
}
interface HopperResponse {
  summary: { ringing: number; target: number; answered_today: number; no_answer_today: number }
  calls: HopperCall[]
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
    [open, setOpen] = useState(false)
  useEffect(() => {
    setLevel(campaign.dial_level)
    setTimeoutValue(String(campaign.dial_timeout))
    setZones(campaign.time_zones)
    setStates(campaign.states)
  }, [campaign])
  const calls = options.dial_levels.find((l) => l.level === level)?.calls ?? 0
  const toggle = (list: string[], value: string) => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value])
  const save = useMutation({
    mutationFn: () =>
      apiRequest(url + '/' + campaign.id, {
        method: 'PUT',
        body: JSON.stringify({ dial_level: level, dial_timeout: Number(timeout), time_zones: zones, states }),
      }),
    onSuccess: async () => {
      notify('Dialer settings saved for ' + campaign.name)
      await client.invalidateQueries({ queryKey: ['dialer-settings'] })
    },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'Could not save the dialer settings'),
  })
  const seconds = Number(timeout),
    timeoutOk = /^\d+$/.test(timeout) && seconds >= options.timeout.min && seconds <= options.timeout.max
  const zoneShort = (key: string) => options.time_zones.find((z) => z.key === key)?.label.replace(/ \(.*\)/, '') ?? key
  return (
    <>
      <tr className={'dset-row-main' + (open ? ' open' : '')}>
        <td>
          <div className="dset-name">
            <strong>{campaign.name}</strong>
            <span className={'dset-state' + (campaign.ringing > 0 ? ' on' : '')}>
              <i /> {campaign.ringing > 0 ? campaign.ringing + ' ringing' : campaign.saved ? 'Idle' : 'Not configured'}
            </span>
          </div>
        </td>
        <td>
          <select className="dset-select" aria-label={campaign.name + ' dial level'} value={level} onChange={(event) => setLevel(Number(event.target.value))}>
            {options.dial_levels.map((l) => (
              <option key={l.level} value={l.level}>
                Level {l.level} · {l.calls} {l.calls === 1 ? 'call' : 'calls'}
              </option>
            ))}
          </select>
        </td>
        <td>
          <label className="dset-timeout" title={'Unanswered calls become NA after this many seconds (' + options.timeout.min + '–' + options.timeout.max + ')'}>
            <input
              type="text"
              inputMode="numeric"
              autoComplete="off"
              maxLength={2}
              aria-label={campaign.name + ' dial timeout in seconds'}
              aria-invalid={!timeoutOk}
              value={timeout}
              onChange={(event) => setTimeoutValue(event.target.value.replace(/\D/g, ''))}
            />
            <span>sec</span>
            <span className="dset-arrows">
              <button type="button" tabIndex={-1} aria-label="Longer timeout" onClick={() => setTimeoutValue(String(Math.min(options.timeout.max, (timeoutOk ? seconds : options.timeout.default) + 1)))}>
                <ChevronUp size={12} aria-hidden="true" />
              </button>
              <button type="button" tabIndex={-1} aria-label="Shorter timeout" onClick={() => setTimeoutValue(String(Math.max(options.timeout.min, (timeoutOk ? seconds : options.timeout.default) - 1)))}>
                <ChevronDown size={12} aria-hidden="true" />
              </button>
            </span>
          </label>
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
          <Button variant="primary" disabled={save.isPending || !timeoutOk} onClick={() => save.mutate()}>
            {save.isPending ? 'Saving…' : 'Save'}
          </Button>
        </td>
      </tr>
      {open && (
        <tr className="dset-row-open">
          <td colSpan={5}>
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
              <p className="dset-hint">
                Level {level} rings <b>{calls}</b> {calls === 1 ? 'call' : 'calls'} together while agents are ready. Nobody picking up within the timeout is disposed as NA.
                {!timeoutOk && <b className="dset-bad"> Timeout must be {options.timeout.min}–{options.timeout.max} seconds.</b>}
              </p>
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
  const { summary, calls } = query.data
  const elapsed = Math.max(0, Math.floor((now - query.dataUpdatedAt) / 1000))
  const ringing = calls.filter((call) => call.status === 'ringing'),
    finished = calls.filter((call) => call.status !== 'ringing')
  return (
    <>
      <div className="dset-tiles">
        <div><b>{summary.ringing}</b><span>Ringing now</span></div>
        <div><b>{summary.target}</b><span>Hopper target</span></div>
        <div><b>{summary.answered_today}</b><span>Answered today</span></div>
        <div><b>{summary.no_answer_today}</b><span>No answer today (NA)</span></div>
      </div>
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
                <td>{call.status === 'answered' ? 'ANSWERED' : 'NO ANSWER'}</td>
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
  const tab = params.get('tab') === 'hopper' ? 'hopper' : 'settings'
  const url = '/api/v1/organizations/' + orgId + '/dialer-settings'
  const settings = useQuery({
    queryKey: ['dialer-settings', orgId],
    enabled: Boolean(orgId),
    queryFn: ({ signal }) => apiRequest<SettingsResponse>(url, { signal }).then((r) => r.data),
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc dset-page">
      <PageHeader title="Dialer Settings" description="Dial level, dial timeout, time zones and states for each whole campaign, and the live hopper." />
      <nav className="sc-tabs" aria-label="Dialer settings screens">
        <button type="button" className={tab === 'settings' ? 'on' : ''} onClick={() => setParams({})}>Campaign settings</button>
        <button type="button" className={tab === 'hopper' ? 'on' : ''} onClick={() => setParams({ tab: 'hopper' })}>Hopper (live)</button>
      </nav>
      {tab === 'hopper' ? (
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
                <th>Dial level</th>
                <th>Timeout</th>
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
