import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing, Phone, X } from 'lucide-react'
import { Button } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'

export type CallbackItem = { id: number; number: string; name: string | null; scheduled_at: string; timezone: string; comments: string | null; user_only: boolean; mine: boolean; status: 'ACTIVE' | 'LIVE'; due: boolean; can_dial: boolean }
export type CallbackList = { items: CallbackItem[]; due: number; count: number; alert: string; settings: { allowed: boolean; agent_only_allowed: boolean; my_callback_default: boolean; days_limit: number; force_dial: boolean; show_previous: boolean; timezones: string[]; user_only_open: boolean } }

const stamp = (iso: string, zone?: string) => new Date(iso).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', ...(zone && zone !== 'UTC' ? { timeZone: zone, timeZoneName: 'short' } : {}) })
const localInput = (date: Date) => new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16)

export function useCallbacks(base: string, enabled: boolean) {
  return useQuery({ queryKey: ['softphone-callbacks', base], enabled, refetchInterval: 30000,
    queryFn: async ({ signal }) => (await apiRequest<CallbackList>(base + '/callbacks', { signal })).data })
}

/** VICIdial's scheduled callbacks list: how many are waiting, which are due, and a dial or cancel for each. */
export function CallbacksPanel({ base, data, onDial, busy }: { base: string; data: CallbackList; onDial: (item: CallbackItem) => void; busy: boolean }) {
  const cache = useQueryClient()
  const [open, setOpen] = useState(false)
  const move = useMutation({
    mutationFn: ({ id, status }: { id: number; status: 'LIVE' | 'DONE' | 'CANCELLED' }) => apiRequest(base + '/callbacks/' + id, { method: 'PUT', body: JSON.stringify({ status }) }),
    onSettled: () => cache.invalidateQueries({ queryKey: ['softphone-callbacks', base] }),
  })
  // The alert style the campaign picked: a red badge, a blinking one, or both. DEFER variants calm down once the list is open.
  const red = data.alert.includes('RED') && data.due > 0
  const blink = data.alert.includes('BLINK') && data.due > 0 && !(data.alert.includes('DEFER') && open)
  if (!data.settings.allowed) return null
  return (
    <div className="phone-callbacks">
      <button type="button" className={'phone-cb-toggle' + (red ? ' is-red' : '') + (blink ? ' is-blink' : '')} aria-expanded={open} onClick={() => setOpen((v) => !v)}>
        <BellRing size={15} />Callbacks <b>{data.count}</b>{data.due > 0 && <em>{data.due} due</em>}
      </button>
      {open && (data.items.length === 0 ? <p className="phone-note-hint">No callbacks waiting.</p> : (
        <ul className="phone-cb-list">
          {data.items.map((item) => (
            <li key={item.id} className={item.due ? 'is-due' : ''}>
              <div><b>{item.name ?? item.number}</b><span>{stamp(item.scheduled_at, item.timezone)}{item.due ? ' · due' : ''}{item.user_only ? ' · only me' : ''}{!item.can_dial ? ' · outside call time' : ''}</span>
                {item.comments && <small>{item.comments}</small>}</div>
              <div className="phone-cb-actions">
                <button type="button" aria-label={'Call back ' + (item.name ?? item.number)} disabled={busy || move.isPending || !item.can_dial} onClick={() => { move.mutate({ id: item.id, status: 'LIVE' }, { onSuccess: () => onDial(item) }) }}><Phone size={14} /></button>
                {item.mine && <button type="button" aria-label="Cancel callback" disabled={move.isPending} onClick={() => move.mutate({ id: item.id, status: 'CANCELLED' })}><X size={14} /></button>}
              </div>
            </li>
          ))}
        </ul>
      ))}
    </div>
  )
}

export type CallbackDraft = { at: string; comments: string; userOnly: boolean; zone: string }

/** The wrap-up scheduler: when and why, and whether the callback is for this agent only. */
export function CallbackScheduler({ settings, value, onChange, error }: { settings: CallbackList['settings']; value: CallbackDraft; onChange: (draft: CallbackDraft) => void; error?: string }) {
  const [now] = useState(() => new Date())
  // The first time it opens: an hour from now, and the campaign's default for "my callback only" (when the agent may use it).
  useEffect(() => {
    if (!value.at) onChange({ ...value, at: localInput(new Date(now.getTime() + 60 * 60000)), zone: settings.timezones[0] ?? '', userOnly: settings.agent_only_allowed && settings.my_callback_default && settings.user_only_open })
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const max = settings.days_limit > 0 ? localInput(new Date(now.getTime() + settings.days_limit * 86400000)) : undefined
  return (
    <fieldset className="phone-cb-sched">
      <legend>Schedule a callback</legend>
      {settings.timezones.length > 0 && (
        <label>Customer time zone<select aria-label="Customer time zone" value={value.zone} onChange={(e) => onChange({ ...value, zone: e.target.value })}>
          {settings.timezones.map((z) => <option key={z} value={z}>{z.replace('_', ' ')}</option>)}</select></label>
      )}
      <label>{settings.timezones.length > 0 ? 'Call back on (customer time)' : 'Call back on'}<input type="datetime-local" aria-label="Callback date and time" value={value.at} min={settings.timezones.length > 0 ? undefined : localInput(now)} max={settings.timezones.length > 0 ? undefined : max} onChange={(e) => onChange({ ...value, at: e.target.value })} /></label>
      <label>Comments<input aria-label="Callback comments" maxLength={255} value={value.comments} onChange={(e) => onChange({ ...value, comments: e.target.value })} /></label>
      {settings.agent_only_allowed && <label className="phone-cb-check" title={settings.user_only_open ? undefined : 'You already have the most callbacks for yourself only'}><input type="checkbox" checked={value.userOnly} disabled={!settings.user_only_open} onChange={(e) => onChange({ ...value, userOnly: e.target.checked })} />My callback only</label>}
      {error && <p role="alert">{error}</p>}
    </fieldset>
  )
}

export const callbackError = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The callback could not be scheduled.'
/** A date and time typed in the customer's time zone (or in the agent's own when none), as UTC. */
export function toUtc(local: string, zone?: string) {
  if (!zone) return new Date(local).toISOString().replace(/\.\d{3}Z$/, 'Z')
  const asUtc = new Date(local + ':00Z')
  const wall = (when: Date) => { const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }).formatToParts(when).map((x) => [x.type, x.value])); return Date.UTC(+p.year!, +p.month! - 1, +p.day!, +p.hour!, +p.minute!, +p.second!) }
  const offset = wall(asUtc) - asUtc.getTime()
  return new Date(asUtc.getTime() - offset).toISOString().replace(/\.\d{3}Z$/, 'Z')
}
