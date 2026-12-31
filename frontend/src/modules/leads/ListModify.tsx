import { useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { Button, ErrorState, Skeleton } from '../../ui'
import { ListStatistics } from './ListVicidialPanels'
import '../campaigns/campaigns.css'
import './list-modify.css'

type Field = { key: string; label: string; type: 'text' | 'choice'; default: string; max?: number; options?: string[]; labels?: Record<string, string> }
type View = { sections: { name: string; fields: Field[] }[]; version: number; settings: Record<string, string>; reset_at: string | null; changed_at?: string | null }
type Prefs = { version: number; settings: Record<string, string | number | boolean> }
type Campaign = { id: number; name: string; parent_id?: number | null }
type ListRow = { id: number; name: string; summary?: { campaign_id?: number | null; last_call_at?: string | null } }

/** Settings shown in their own place on the screen (in VICIdial's order), before the rest. */
const PLACED = new Set(['reset_time', 'daily_reset_limit', 'expiration_date', 'local_call_time', 'audit_comments'])
const stamp = (iso?: string | null) => (iso ? new Date(iso).toLocaleString() : '')

function Row({ label, children }: { label: string; children?: ReactNode }) {
  return <div className="vd-row"><span className="vd-label">{label}:</span><span className="vd-value">{children}</span></div>
}

/**
 * VICIdial's "Modify a lists record": the list's name, description, campaign and Active switch, its called-status reset, and its
 * calling settings and overrides, as Label: value lines with one SUBMIT; the list's status tables follow underneath.
 */
export function ListModify({ list, listUrl, campaigns, campaignsKnown, writable, onSaved }: {
  list: ListRow; listUrl: string; campaigns: Campaign[]; campaignsKnown: boolean; writable: boolean; onSaved: (message: string) => Promise<void>
}) {
  const { orgId } = useWorkspace()
  const cache = useQueryClient()
  const vicUrl = listUrl + '/vicidial'
  const prefs = useQuery({ queryKey: ['resource-preferences', listUrl + '/settings'], staleTime: 0,
    queryFn: async ({ signal }) => (await apiRequest<Prefs>(listUrl + '/settings', { signal })).data })
  const vic = useQuery({ queryKey: ['list-vicidial', vicUrl], staleTime: 0, queryFn: async ({ signal }) => (await apiRequest<View>(vicUrl, { signal })).data })
  const timesUrl = '/api/v1/organizations/' + orgId + '/call-times'
  const times = useQuery({ queryKey: ['call-time-choices', timesUrl], staleTime: 60_000,
    queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(timesUrl, signal) })

  const [name, setName] = useState(list.name)
  const [description, setDescription] = useState('')
  const [active, setActive] = useState('N')
  const [campaign, setCampaign] = useState(list.summary?.campaign_id ? String(list.summary.campaign_id) : '')
  const [reset, setReset] = useState('N')
  const [draft, setDraft] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState('')
  useEffect(() => {
    if (!prefs.data) return
    setDescription(String(prefs.data.settings.description ?? ''))
    setActive(prefs.data.settings.active === false ? 'N' : 'Y')
  }, [prefs.data])
  useEffect(() => { if (vic.data) setDraft(vic.data.settings) }, [vic.data])

  if (prefs.isPending || vic.isPending) return <Skeleton />
  if (prefs.isError) return <ErrorState message={prefs.error.message} retry={() => void prefs.refetch()} />
  if (vic.isError) return <ErrorState message={vic.error.message} retry={() => void vic.refetch()} />
  const fields = vic.data.sections.flatMap((s) => s.fields)
  const field = (key: string) => fields.find((f) => f.key === key)
  const set = (key: string, value: string) => setDraft((d) => ({ ...d, [key]: value }))
  const savedCampaign = list.summary?.campaign_id ? String(list.summary.campaign_id) : ''
  const missingCampaign = campaignsKnown && savedCampaign !== '' && !campaigns.some((c) => String(c.id) === savedCampaign)
  const parents = campaigns.filter((c) => !c.parent_id).sort((a, b) => a.name.localeCompare(b.name))
  const callTimes = times.data ?? []
  const disabled = !writable || busy

  const control = (f: Field) => {
    const value = draft[f.key] ?? f.default
    if (f.key === 'local_call_time') {
      return <select aria-label={f.label} value={value} disabled={disabled || times.isPending} onChange={(e) => set(f.key, e.target.value)}>
        <option value="campaign">Campaign - Use Campaign Settings</option>
        {value !== 'campaign' && !callTimes.some((t) => t.code === value) && <option value={value}>{value}</option>}
        {callTimes.map((t) => <option key={t.code} value={t.code}>{t.code} - {t.name}</option>)}
      </select>
    }
    if (f.key === 'audit_comments') {
      return <select aria-label={f.label} className="lm-yn" value={value === '1' ? '1' : '0'} disabled={disabled} onChange={(e) => set(f.key, e.target.value)}>
        <option value="1">Y</option><option value="0">N</option></select>
    }
    if (f.key === 'expiration_date') {
      return <input aria-label={f.label} type="date" value={value} disabled={disabled} onChange={(e) => set(f.key, e.target.value)} />
    }
    if (f.type === 'choice') {
      return <select aria-label={f.label} value={value} disabled={disabled} onChange={(e) => set(f.key, e.target.value)}>
        {!(f.options ?? []).includes(value) && <option value={value}>{value}</option>}
        {(f.options ?? []).map((o) => <option key={o} value={o}>{f.labels?.[o] ?? o}</option>)}
      </select>
    }
    return <input aria-label={f.label} value={value} maxLength={f.max} disabled={disabled} onChange={(e) => set(f.key, e.target.value)} />
  }
  const placed = (key: string) => { const f = field(key); return f ? <Row key={key} label={f.label}>{control(f)}</Row> : null }

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!writable || busy) return
    if (!name.trim()) { setProblem('Enter a list name.'); return }
    setBusy(true); setProblem('')
    try {
      const p = prefs.data!
      if (name.trim() !== list.name || description !== String(p.settings.description ?? '') || (active === 'Y') !== (p.settings.active !== false)) {
        const settings: Record<string, unknown> = { ...p.settings, active: active === 'Y' }
        if (description.trim()) settings.description = description.trim(); else delete settings.description
        await apiRequest(listUrl + '/settings', { method: 'PUT', body: JSON.stringify({ expected_version: p.version, settings, name: name.trim() }) })
      }
      if (campaign !== savedCampaign) {
        await apiRequest(listUrl + '/campaign', { method: 'PUT', body: JSON.stringify({ campaign_id: campaign === '' ? null : Number(campaign) }) })
      }
      const changed = Object.fromEntries(Object.entries(draft).filter(([k, v]) => v !== vic.data!.settings[k]))
      if (Object.keys(changed).length) {
        await apiRequest(vicUrl, { method: 'PUT', body: JSON.stringify({ expected_version: vic.data!.version, settings: changed }) })
      }
      if (reset === 'Y') await apiRequest(vicUrl + '/reset', { method: 'POST' })
      setReset('N')
      await Promise.all([
        cache.invalidateQueries({ queryKey: ['resource-preferences', listUrl + '/settings'] }),
        cache.invalidateQueries({ queryKey: ['list-vicidial'] }),
        cache.invalidateQueries({ queryKey: ['list-vicidial-stats'] }),
      ])
      await onSaved('List ' + list.id + ' saved' + (reset === 'Y' ? ' and its lead called status reset' : ''))
    } catch (cause) {
      setProblem(cause instanceof ApiError && cause.status === 409 ? 'Someone else changed this list. Reload it and try again.'
        : cause instanceof ApiError ? Object.values(cause.fields)[0] ?? cause.message : cause instanceof Error ? cause.message : 'The list could not be saved.')
    } finally { setBusy(false) }
  }

  return <div className="lm-page">
    <form className="vc-card lm-form" onSubmit={submit} noValidate>
      <div className="vc-card-head"><h2>Modify a lists record: {list.id}</h2></div>
      <div className="vd-list">
        <Row label="List ID"><b>{list.id}</b></Row>
        <Row label="List Name"><input aria-label="List Name" required maxLength={100} value={name} disabled={disabled} onChange={(e) => setName(e.target.value)} /></Row>
        <Row label="List Description"><input aria-label="List Description" maxLength={300} value={description} disabled={disabled} onChange={(e) => setDescription(e.target.value)} /></Row>
        <Row label="Campaign">
          <select aria-label="Campaign" value={campaign} disabled={disabled || !campaignsKnown} onChange={(e) => setCampaign(e.target.value)}>
            <option value=""></option>
            {missingCampaign && <option value={savedCampaign}>Campaign {savedCampaign}</option>}
            {parents.map((p) => [<option key={p.id} value={p.id}>{p.name}</option>,
              ...campaigns.filter((g) => g.parent_id === p.id).sort((a, b) => a.name.localeCompare(b.name)).map((g) => <option key={g.id} value={g.id}>{'\u00a0\u00a0\u00a0' + g.name}</option>)])}
          </select>
          {missingCampaign && <b className="lm-warn">CAMPAIGN DOES NOT EXIST</b>}
        </Row>
        <Row label="Active"><select aria-label="Active" className="lm-yn" value={active} disabled={disabled} onChange={(e) => setActive(e.target.value)}><option>Y</option><option>N</option></select></Row>
        <Row label="Reset Lead-Called-Status for this list">
          <select aria-label="Reset Lead-Called-Status for this list" className="lm-yn" value={reset} disabled={disabled} onChange={(e) => setReset(e.target.value)}><option>N</option><option>Y</option></select>
          {vic.data.reset_at && <small className="lm-note">Last reset {stamp(vic.data.reset_at)}</small>}
        </Row>
        {placed('reset_time')}
        {placed('daily_reset_limit')}
        {placed('expiration_date')}
        {placed('local_call_time')}
        {placed('audit_comments')}
        <Row label="List Change Date">{stamp(vic.data.changed_at)}</Row>
        <Row label="List Last Call Date">{stamp(list.summary?.last_call_at)}</Row>
        {fields.filter((f) => !PLACED.has(f.key)).map((f) => <Row key={f.key} label={f.label}>{control(f)}</Row>)}
      </div>
      {problem && <p className="vc-error lm-error" role="alert">{problem}</p>}
      {writable && <div className="lm-actions"><Button type="submit" variant="primary" disabled={busy}>{busy ? 'Saving…' : 'SUBMIT'}</Button></div>}
    </form>
    <ListStatistics base={vicUrl} />
  </div>
}
