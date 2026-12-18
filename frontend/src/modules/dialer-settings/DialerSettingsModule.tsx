import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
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

const statusLabel = { ringing: 'Ringing', answered: 'Answered · with agent', no_answer: 'No answer' } as const
const statusTone = { ringing: 'warn', answered: 'good', no_answer: 'neutral' } as const

/** One whole campaign: how many calls ring together (dial level), how long they ring, and which time zones and states may be called. */
function CampaignCard({ campaign, options, url }: { campaign: CampaignSettings; options: Options; url: string }) {
  const { notify } = useWorkspace(),
    client = useQueryClient()
  const [level, setLevel] = useState(campaign.dial_level),
    [timeout, setTimeoutValue] = useState(String(campaign.dial_timeout)),
    [zones, setZones] = useState<string[]>(campaign.time_zones),
    [states, setStates] = useState<string[]>(campaign.states)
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
  return (
    <section className="vc-card ds-card" aria-label={campaign.name + ' dialer settings'}>
      <header className="ds-head">
        <h2>{campaign.name}</h2>
        <span>
          <Status tone={campaign.ringing > 0 ? 'warn' : 'neutral'}>{campaign.ringing} ringing now</Status>{' '}
          {!campaign.saved && <Status tone="neutral">Not configured</Status>}
        </span>
      </header>
      <div className="ds-grid">
        <label className="field">
          <span>Dial level</span>
          <select value={level} onChange={(event) => setLevel(Number(event.target.value))}>
            {options.dial_levels.map((l) => (
              <option key={l.level} value={l.level}>
                Level {l.level} — {l.calls} calls ringing together
              </option>
            ))}
          </select>
          <small>
            Hopper: up to <strong>{calls}</strong> calls ring in the background while agents are ready. A customer who answers goes to a free agent.
          </small>
        </label>
        <label className="field">
          <span>Dial timeout (seconds)</span>
          <input
            type="text"
            inputMode="numeric"
            autoComplete="off"
            maxLength={2}
            className="ds-input"
            value={timeout}
            aria-invalid={!timeoutOk}
            onChange={(event) => setTimeoutValue(event.target.value.replace(/\D/g, ''))}
          />
          <small>
            A call that is not answered in this time is disposed as NA. Type {options.timeout.min}–{options.timeout.max} seconds (default {options.timeout.default}).{!timeoutOk && <b className="ds-bad"> Enter a number from {options.timeout.min} to {options.timeout.max}.</b>}
          </small>
        </label>
      </div>
      <fieldset className="ds-set">
        <legend>Time zones — only numbers in the chosen zones are called (none chosen = all)</legend>
        {options.time_zones.map((zone) => (
          <label key={zone.key} className="ds-check">
            <input type="checkbox" checked={zones.includes(zone.key)} onChange={() => setZones(toggle(zones, zone.key))} /> {zone.label}
          </label>
        ))}
      </fieldset>
      <fieldset className="ds-set">
        <legend>States — only numbers of the chosen states are called (none chosen = all)</legend>
        <div className="ds-states">
          {options.states.map((state) => (
            <label key={state} className="ds-check">
              <input type="checkbox" checked={states.includes(state)} onChange={() => setStates(toggle(states, state))} /> {state}
            </label>
          ))}
        </div>
        <Button type="button" variant="quiet" onClick={() => setStates([])}>
          Clear states
        </Button>
      </fieldset>
      <footer className="ds-foot">
        <Button variant="primary" disabled={save.isPending || !timeoutOk} onClick={() => save.mutate()}>
          {save.isPending ? 'Saving…' : 'Save'}
        </Button>
      </footer>
    </section>
  )
}

function Hopper({ url }: { url: string }) {
  const query = useQuery({
    queryKey: ['dialer-hopper', url],
    refetchInterval: 3000,
    queryFn: ({ signal }) => apiRequest<HopperResponse>(url + '/hopper', { signal }).then((r) => r.data),
  })
  if (query.isLoading) return <Skeleton />
  if (query.isError || !query.data) return <ErrorState message="Could not load the hopper." retry={() => void query.refetch()} />
  const { summary, calls } = query.data
  return (
    <>
      <div className="ds-tiles">
        <div><b>{summary.ringing}</b><span>Ringing now</span></div>
        <div><b>{summary.target}</b><span>Hopper target</span></div>
        <div><b>{summary.answered_today}</b><span>Answered today</span></div>
        <div><b>{summary.no_answer_today}</b><span>No answer today (NA)</span></div>
      </div>
      <section className="ds-box" aria-label="Hopper calls">
        <header className="ds-box-head">
          <h2>Live hopper</h2>
          <span>
            <i className={summary.ringing > 0 ? 'ds-dot on' : 'ds-dot'} /> {summary.ringing} of {summary.target} calls ringing
          </span>
        </header>
        <div className="ds-box-body">
          <table className="ds-table">
            <thead>
              <tr>{['Placed', 'Campaign', 'Customer', 'State', 'Status', 'Ring time', 'Disposition'].map((h) => <th key={h}>{h}</th>)}</tr>
            </thead>
            <tbody>
              {calls.length === 0 && (
                <tr><td colSpan={7} className="ds-empty">No calls in the last hour.</td></tr>
              )}
              {calls.map((call) => (
                <tr key={call.id} className={'ds-' + call.status}>
                  <td>{new Date(call.placed_at).toLocaleTimeString()}</td>
                  <td>{call.campaign}</td>
                  <td>{call.number}</td>
                  <td>{call.state ?? '—'}</td>
                  <td><Status tone={statusTone[call.status]}>{statusLabel[call.status]}</Status></td>
                  <td>{call.status === 'ringing' ? call.seconds + 's' : '—'}</td>
                  <td>{call.disposition ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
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
    <div className="sc">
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
        <div className="ds-row">
          {settings.data.campaigns.map((campaign) => (
            <CampaignCard key={campaign.id} campaign={campaign} options={settings.data.options} url={url} />
          ))}
        </div>
      )}
    </div>
  )
}
