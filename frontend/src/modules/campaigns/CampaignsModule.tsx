import { useMemo, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ChevronDown, ChevronRight, Pencil, PhoneCall, PhoneIncoming, Search, X } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { CampaignRow } from '../configuration-review/CampaignWorkspace'
import { defaultSettings, fieldByKey, readSettings, sections, writeSettings, type CoreOptions, type ViciField } from './vicidial'
import { TableEditor, TableListing, tables } from './CampaignTables'
import { usePaging } from '../../usePaging'
import './campaigns.css'

/** The fields VICIdial asks for on "Add A New Campaign", in its order. */
const ADD_FIELDS = ['campaign_description', 'user_group', 'active', 'park_file_name', 'web_form_address', 'allow_closers', 'hopper_level',
  'auto_dial_level', 'next_agent_call', 'local_call_time', 'voicemail_ext', 'script_id', 'get_call_launch']

interface DidRow { id: number; did: string; scope: 'campaign' | 'inbound'; campaign_id: number | null; campaign_name: string | null; carrier_code: string | null; carrier_codes?: string[] }
const codesOf = (d: DidRow) => (d.carrier_codes?.length ? d.carrier_codes : d.carrier_code ? [d.carrier_code] : [])
interface Trunk { code: string; name: string; host: string; port: string; transport: string }
const profileText = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value) : '')

/** The SIP trunks of the inventory (name, address, port, transport). The list is empty for someone who may not read carriers. */
function useTrunks(orgBase: string) {
  const assets = useQuery({ queryKey: ['did-trunk-assets', orgBase], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string; kind: string; archived_at?: string | null }>(orgBase + '/carrier-assets', signal) })
  const profiles = useQuery({ queryKey: ['did-trunk-profiles', orgBase], retry: false, queryFn: ({ signal }) => readDirectory<{ fields: Record<string, unknown> }>(orgBase + '/configuration/sip-profiles', signal) })
  const byCode = new Map((profiles.data ?? []).map((p) => [profileText(p.fields.asset_code), p.fields]))
  const trunks: Trunk[] = (assets.data ?? []).filter((a) => a.kind === 'carrier' && !a.archived_at).map((a) => {
    const f = byCode.get(a.code) ?? {}
    return { code: a.code, name: a.name, host: profileText(f.host), port: profileText(f.port), transport: profileText(f.transport) }
  })
  return trunks
}
const trunkLine = (t?: Trunk) => (t ? t.name + (t.host ? ' · ' + t.host + (t.port ? ':' + t.port : '') : '') + (t.transport ? ' · ' + t.transport : '') : '')

const showDid = (digits: string) => (digits.length === 10 ? '(' + digits.slice(0, 3) + ') ' + digits.slice(3, 6) + '-' + digits.slice(6) : digits)

const NEW_TRUNK = '__new'
const optionsOf = (row: CampaignRow) => row.configuration.options as CoreOptions
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function CampaignsModule() {
  const { orgId } = useWorkspace()
  return orgId ? <Campaigns key={orgId} orgId={orgId} /> : <EmptyState title="Select an organization" />
}

function Campaigns({ orgId }: { orgId: number }) {
  const context = useWorkspace()
  const membership = context.organizations.find((o) => o.id === orgId)
  const canEdit = !!membership && ['manager', 'owner'].includes(membership.role) && !!context.session?.permissions.includes('campaigns.manage')
  const base = '/api/v1/organizations/' + orgId + '/campaigns'
  const [params, setParams] = useSearchParams()
  const view = params.get('view') ?? ''
  const go = (next: Record<string, string>) => setParams(next, { replace: false })
  const registry = useQuery({ queryKey: ['registry', base], queryFn: ({ signal }) => readDirectory<CampaignRow>(base, signal) })
  const rows = (registry.data ?? []).filter((r) => !r.archived_at)
  const selected = rows.find((r) => String(r.id) === params.get('campaign'))
  const table = tables.find((t) => t.key === params.get('t'))
  const ordered = rows.filter((r) => !r.parent_id).flatMap((parent) => [parent, ...rows.filter((r) => r.parent_id === parent.id)])

  return (
    <section className="vc-page" aria-label="Campaigns">
      <header className="vc-head">
        <h1>Campaigns</h1>
        <nav className="vc-nav" aria-label="Campaign screens">
          <button type="button" className={view === '' ? 'on' : ''} onClick={() => go({})}>Show Campaigns</button>
          {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New Campaign</button>}
          {canEdit && <button type="button" className={view === 'copy' ? 'on' : ''} onClick={() => go({ view: 'copy' })}>Copy Campaign</button>}
        </nav>
        <nav className="vc-nav vc-subnav" aria-label="Campaign sub-screens">
          {tables.map((t) => <button key={t.key} type="button" className={view === 'table' && table?.key === t.key ? 'on' : ''} onClick={() => go({ view: 'table', t: t.key })}>{t.label}</button>)}
        </nav>
      </header>
      {registry.isPending ? <Skeleton label="Loading campaigns" />
        : registry.isError ? <ErrorState message="Campaigns could not be loaded." retry={() => void registry.refetch()} />
        : view === 'add' && canEdit ? <AddCampaign base={base} rows={rows} parentId={params.get('parent')} onDone={(id) => go({ view: 'modify', campaign: String(id) })} />
        : view === 'copy' && canEdit ? <CopyCampaign base={base} rows={rows} onDone={(id) => go({ view: 'modify', campaign: String(id) })} />
        : view === 'table' && table && selected ? <TableEditor key={table.key + ':' + selected.id + ':' + selected.configuration.revision} base={base} table={table} row={selected} canEdit={canEdit} />
        : view === 'table' && table ? <TableListing table={table} rows={ordered} onModify={(id) => go({ view: 'table', t: table.key, campaign: String(id) })} />
        : view === 'modify' && selected ? <ModifyCampaign key={selected.id + ':' + selected.configuration.revision} base={base} row={selected} rows={rows} canEdit={canEdit} go={go} />
        : <CampaignList base={base} canEdit={canEdit} rows={rows} onModify={(id) => go({ view: 'modify', campaign: String(id) })} />}
    </section>
  )
}

function CampaignList({ base, canEdit, rows, onModify }: { base: string; canEdit: boolean; rows: CampaignRow[]; onModify: (id: number) => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const setActive = useMutation({
    mutationFn: ({ row, value }: { row: CampaignRow; value: string }) => apiRequest(base + '/' + row.id, { method: 'PATCH', body: JSON.stringify({
      expected_revision: row.configuration.revision, options: writeSettings(optionsOf(row), { ...readSettings(optionsOf(row)), active: value }) }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Campaign saved') },
    onError: (error) => notify(errorText(error)),
  })
  const orgBase = base.replace(/\/campaigns$/, '')
  const dids = useQuery({ queryKey: ['campaign-dids', orgBase], queryFn: ({ signal }) => readDirectory<DidRow>(orgBase + '/campaign-dids', signal) })
  const removeDid = useMutation({
    mutationFn: (id: number) => apiRequest(orgBase + '/campaign-dids/' + id, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['campaign-dids', orgBase] }); notify('Number removed') },
    onError: (error) => notify(errorText(error)),
  })
  const trunks = useTrunks(orgBase)
  const trunkOf = (code: string | null) => trunks.find((t) => t.code === code)
  const [adding, setAdding] = useState<{ campaign: CampaignRow; scope: 'campaign' | 'inbound' } | null>(null)
  const [editing, setEditing] = useState<DidRow | null>(null)
  const inboundDids = (dids.data ?? []).filter((d) => d.scope === 'inbound')
  const [activeOnly, setActiveOnly] = useState(false)
  const ordered = rows.filter((r) => !r.parent_id).flatMap((parent) => [parent, ...rows.filter((r) => r.parent_id === parent.id)])
  const shown = ordered.filter((r) => !activeOnly || readSettings(optionsOf(r)).active === 'Y')
  const paged = usePaging(shown, 10, 'campaigns')
  return (
    <div className="vc-card">
      <div className="vc-card-head">
        <h2>Campaign listings</h2>
        <label className="vc-check"><input type="checkbox" checked={activeOnly} onChange={(e) => setActiveOnly(e.target.checked)} />show only active campaigns</label>
      </div>
      {inboundDids.length > 0 && (
        <div className="vc-didbar"><PhoneIncoming size={14} aria-hidden="true" /><b>Inbound numbers (ring every campaign):</b>
          {inboundDids.map((d) => <span key={d.id} className="vc-chip inbound" title={codesOf(d).map((c) => trunkLine(trunkOf(c)) || c).join('\n')}>{showDid(d.did)}{codesOf(d).map((c) => <em key={c}>{trunkLine(trunkOf(c)) || c}</em>)}{canEdit && <button type="button" aria-label={'Edit ' + d.did} onClick={() => setEditing(d)}><Pencil size={11} /></button>}{canEdit && <button type="button" aria-label={'Remove ' + d.did} onClick={() => removeDid.mutate(d.id)}><X size={12} /></button>}</span>)}
        </div>
      )}
      {shown.length === 0 ? <EmptyState title="No campaigns yet" /> : (
        <div className="vc-scroll">
          <table className="vc-table">
            <thead><tr><th>Campaign</th><th>Numbers</th><th>Active</th><th>Group</th><th>Dial method</th><th>Level</th><th>Lead order</th><th>Dial statuses</th><th aria-label="Actions" /></tr></thead>
            <tbody>
              {paged.rows.map((r) => {
                const s = readSettings(optionsOf(r))
                return (
                  <tr key={r.id}>
                    <td className="vc-name">{r.parent_id ? '↳ ' : ''}<b>{r.name}</b><small>{r.code}</small></td>
                    <td className="vc-dids">
                      {(dids.data ?? []).filter((d) => d.scope === 'campaign' && d.campaign_id === r.id).map((d) => (
                        <div key={d.id} className="vc-did">
                          <PhoneCall size={13} aria-hidden="true" /><b>{showDid(d.did)}</b>
                          {codesOf(d).map((c) => <small key={c}>{trunkLine(trunkOf(c)) || c}</small>)}
                          {canEdit && <button type="button" className="vc-did-edit" aria-label={'Edit ' + d.did} onClick={() => setEditing(d)}><Pencil size={12} /></button>}
                          {canEdit && <button type="button" aria-label={'Remove ' + d.did} onClick={() => removeDid.mutate(d.id)}><X size={12} /></button>}
                        </div>
                      ))}
                      {canEdit && ((dids.data ?? []).some((d) => d.scope === 'campaign' && d.campaign_id === r.id)
                        ? <button type="button" className="vc-mini vc-plus" aria-label={'Add another number to ' + r.name} title="Add another number" onClick={() => setAdding({ campaign: r, scope: 'campaign' })}>+</button>
                        : <span className="vc-didbtns">
                          <button type="button" className="vc-mini" title="Calls to this number reach only this campaign's agents" onClick={() => setAdding({ campaign: r, scope: 'campaign' })}><PhoneCall size={12} aria-hidden="true" />Campaign DID</button>
                          <button type="button" className="vc-mini" title="Calls to this number reach the agents of every campaign" onClick={() => setAdding({ campaign: r, scope: 'inbound' })}><PhoneIncoming size={12} aria-hidden="true" />Inbound DID</button>
                        </span>)}
                    </td>
                    <td>{canEdit
                      ? <select className={'vc-yn-select ' + (s.active === 'Y' ? 'y' : 'n')} aria-label={'Active for ' + r.code} value={s.active} disabled={setActive.isPending} onChange={(e) => setActive.mutate({ row: r, value: e.target.value })}><option value="Y">Y</option><option value="N">N</option></select>
                      : <span className={'vc-yn ' + (s.active === 'Y' ? 'y' : 'n')}>{s.active}</span>}</td>
                    <td>{s.user_group || '---ALL---'}</td>
                    <td>{s.dial_method}</td>
                    <td>{s.auto_dial_level}</td>
                    <td>{s.lead_order}</td>
                    <td className="vc-statuses">{s.dial_statuses}</td>
                    <td><button type="button" className="vc-link" onClick={() => onModify(r.id)}>Modify</button></td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      {paged.pager}
      {adding && <AddDid orgBase={orgBase} trunks={trunks} campaign={adding.campaign} initial={adding.scope} onClose={() => setAdding(null)} />}
      {editing && <AddDid orgBase={orgBase} trunks={trunks} edit={editing} initial={editing.scope} onClose={() => setEditing(null)} />}
    </div>
  )
}

function AddDid({ orgBase, trunks, campaign, edit, initial, onClose }: { orgBase: string; trunks: Trunk[]; campaign?: CampaignRow; edit?: DidRow; initial: 'campaign' | 'inbound'; onClose: () => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const [scope, setScope] = useState(initial)
  const [number, setNumber] = useState(edit ? showDid(edit.did) : '')
  const [chosen, setChosen] = useState<string[]>(edit ? codesOf(edit) : [])     // trunk codes this number is allowed from
  const [pick, setPick] = useState('')                                          // the trunk being added: '' none, NEW_TRUNK, or a trunk code
  const [fresh, setFresh] = useState({ name: '', host: '', port: '5060', transport: 'UDP' })
  const [created, setCreated] = useState<(Trunk & { code: string })[]>([])      // new IPs, saved to the inventory when the form is saved
  const known = [...trunks, ...created]
  const lineOf = (code: string) => trunkLine(known.find((t) => t.code === code)) || code
  const free = trunks.filter((t) => !chosen.includes(t.code))
  const freshOk = fresh.name.trim() !== '' && fresh.host.trim() !== '' && Number(fresh.port) >= 1 && Number(fresh.port) <= 65535
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState('')
  const publicIp = /^(?!10\.|127\.|0\.|192\.168\.|169\.254\.|172\.(1[6-9]|2\d|3[01])\.)(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(fresh.host.trim())
  /** Adds the picked IP to this number. A new IP is saved to the SIP Trunk Inventory at once, which also opens it on the call server. */
  async function addPicked(another: boolean) {
    setProblem('')
    if (pick === NEW_TRUNK) {
      if (!freshOk || busy) return
      const code = 'TRK-' + crypto.randomUUID().slice(0, 12).toUpperCase()
      setBusy(true)
      try {
        await apiRequest(orgBase + '/carrier-assets', { method: 'POST', body: JSON.stringify({ name: fresh.name.trim(), code, kind: 'carrier', provider_key: null, profile: {
          group_id: 1, driver: 'PJSIP', peer: 'Other SIP peer', host: fresh.host.trim(), port: Number(fresh.port), transport: fresh.transport, auth: 'IP allowlist', codec: 'PCMU',
          dtmf: 'RFC4733', media: 'RTP', three_way: 'disabled', channel_limit: 1, status: 'ready' } }) })
      } catch (failure) {
        setProblem(errorText(failure)); setBusy(false); return
      }
      setCreated([...created, { code, name: fresh.name.trim(), host: fresh.host.trim(), port: fresh.port, transport: fresh.transport }])
      setChosen([...chosen, code]); setFresh({ name: '', host: '', port: '5060', transport: 'UDP' })
      await Promise.all([cache.invalidateQueries({ queryKey: ['did-trunk-assets', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-profiles', orgBase] })])
      setBusy(false)
      notify('IP saved and allowed on the call server')
    } else if (pick) setChosen([...chosen, pick])
    setPick(another ? NEW_TRUNK : '')
  }
  const save = useMutation({
    mutationFn: async () => {
      if (edit) return apiRequest(orgBase + '/campaign-dids/' + edit.id, { method: 'PATCH', body: JSON.stringify({ did: number.trim(), carrier_codes: chosen }) })
      return apiRequest(orgBase + '/campaign-dids', { method: 'POST', body: JSON.stringify({ did: number.trim(), scope, ...(scope === 'campaign' && campaign ? { campaign_id: campaign.id } : {}), carrier_codes: chosen }) })
    },
    onSuccess: async () => {
      await Promise.all([cache.invalidateQueries({ queryKey: ['campaign-dids', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-assets', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-profiles', orgBase] }),
        cache.invalidateQueries({ queryKey: ['registry'] })])
      notify(edit ? 'Number saved' : 'Number added'); onClose()
    },
  })
  const name = campaign?.name ?? edit?.campaign_name ?? 'every campaign'
  return (
    <Modal title={(edit ? 'Edit DID · ' : 'Add a DID · ') + name} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="vc-didform" onSubmit={(e) => { e.preventDefault(); if (pick) { if (pick !== NEW_TRUNK || freshOk) void addPicked(false) } else save.mutate() }}>
        {!edit && <div className="vc-choice" role="radiogroup" aria-label="Type of number">
          <label className={scope === 'campaign' ? 'on' : ''}><input type="radio" name="scope" checked={scope === 'campaign'} onChange={() => setScope('campaign')} />
            <PhoneCall size={18} aria-hidden="true" /><b>Campaign DID</b><small>Calls to this number reach only {name}'s agents.</small></label>
          <label className={scope === 'inbound' ? 'on' : ''}><input type="radio" name="scope" checked={scope === 'inbound'} onChange={() => setScope('inbound')} />
            <PhoneIncoming size={18} aria-hidden="true" /><b>Inbound DID</b><small>Calls to this number reach the agents of every campaign.</small></label>
        </div>}
        {edit && <p className="vc-muted">{edit.scope === 'inbound' ? 'Inbound DID: reaches the agents of every campaign.' : 'Campaign DID: reaches only ' + name + "'s agents."}</p>}
        <label className="vc-row"><span className="vc-label">Phone number</span>
          <input aria-label="Phone number" required autoFocus inputMode="tel" maxLength={24} placeholder="e.g. +1 555 010 0100" value={number} onChange={(e) => setNumber(e.target.value)} /></label>
        <fieldset className="vc-trunk">
          <legend>Allow the carrier's IPs (whitelist)</legend>
          {chosen.length > 0 && <ul className="vc-iplist" aria-label="Allowed IPs">
            {chosen.map((code) => <li key={code}><span>{lineOf(code)}</span>
              <button type="button" aria-label={'Remove ' + lineOf(code)} onClick={() => setChosen(chosen.filter((c) => c !== code))}><X size={12} /></button></li>)}
          </ul>}
          <label className="vc-row"><span className="vc-label">{chosen.length ? 'Add another IP' : 'SIP trunk'}</span>
            <select aria-label="SIP trunk" value={pick} onChange={(e) => setPick(e.target.value)}>
              <option value="">{chosen.length ? 'Choose an IP to add' : 'No IP for now'}</option>
              {free.map((t) => <option key={t.code} value={t.code}>{trunkLine(t)}</option>)}
              <option value={NEW_TRUNK}>+ Add a new IP</option>
            </select></label>
          {pick === NEW_TRUNK && <div className="vc-newtrunk">
            <label className="vc-row"><span className="vc-label">Trunk name</span><input aria-label="Trunk name" maxLength={100} placeholder="e.g. Connectivo" value={fresh.name} onChange={(e) => setFresh({ ...fresh, name: e.target.value })} /></label>
            <label className="vc-row"><span className="vc-label">IP address</span><input aria-label="IP address" maxLength={253} placeholder="e.g. 203.0.113.10" value={fresh.host} onChange={(e) => setFresh({ ...fresh, host: e.target.value })} /></label>
            <div className="vc-two">
              <label className="vc-row"><span className="vc-label">Port</span><input aria-label="Port" inputMode="numeric" maxLength={5} value={fresh.port} onChange={(e) => setFresh({ ...fresh, port: e.target.value.replace(/\D/g, '') })} /></label>
              <label className="vc-row"><span className="vc-label">Transport</span>
                <select aria-label="Transport" value={fresh.transport} onChange={(e) => setFresh({ ...fresh, transport: e.target.value })}><option>UDP</option><option>TCP</option><option>TLS</option></select></label>
            </div>
            <small className="vc-muted">{fresh.host.trim() && !publicIp ? 'Only a public IPv4 address is opened on the call server firewall.' : 'Saved in the SIP Trunk Inventory (authentication "IP allowlist") and allowed on the call server.'}</small>
          </div>}
          {problem && <p className="vc-error" role="alert">{problem}</p>}
          {pick && <div className="vc-ipbtns">
            <Button type="button" variant="primary" onClick={() => void addPicked(false)} disabled={busy || (pick === NEW_TRUNK && !freshOk)}>{busy ? 'Saving IP…' : 'Add this IP'}</Button>
            <Button type="button" onClick={() => void addPicked(true)} disabled={busy || (pick === NEW_TRUNK && !freshOk)}>Add &amp; add another IP</Button>
          </div>}
        </fieldset>
        <p className="vc-muted">Either way the agent who has been free the longest is rung first. Agents who are paused, on a call or in Manual mode are skipped.</p>
        {save.isError && <p className="vc-error" role="alert">{errorText(save.error)}</p>}
        <div className="actions"><Button type="submit" variant="primary" disabled={save.isPending || busy || !number.trim() || !!pick} onClick={(e) => { e.preventDefault(); save.mutate() }}>{save.isPending ? 'Saving…' : edit ? 'Save changes' : 'Add number'}</Button><Button type="button" onClick={onClose} disabled={save.isPending}>Cancel</Button></div>
      </form>
    </Modal>
  )
}

function Control({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  if (field.type === 'choice') {
    const options = field.options ?? []
    return (
      <select aria-label={field.label} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
        {!options.includes(value) && <option value={value}>{value}</option>}
        {options.map((o) => <option key={o} value={o}>{o}</option>)}
      </select>
    )
  }
  return <input aria-label={field.label} value={value} maxLength={field.max} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
}

function Row({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  return (
    <label className="vc-row">
      <span className="vc-label">{field.label}{field.bind && <i title="Used by this dialer now">●</i>}</span>
      <Control field={field} value={value} onChange={onChange} disabled={disabled} />
      {field.note && <small>{field.note}</small>}
    </label>
  )
}

function useCreate(base: string, onDone: (id: number) => void) {
  const cache = useQueryClient()
  return useMutation({
    mutationFn: async (payload: Record<string, unknown>) => (await apiRequest<{ id: number }>(base, { method: 'POST', body: JSON.stringify(payload) })).data,
    onSuccess: async (created) => { await cache.invalidateQueries({ queryKey: ['registry', base] }); onDone(created.id) },
  })
}

function AddCampaign({ base, rows, parentId, onDone }: { base: string; rows: CampaignRow[]; parentId: string | null; onDone: (id: number) => void }) {
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [kind, setKind] = useState('outreach')
  const [parent, setParent] = useState(parentId ?? '')
  const [values, setValues] = useState(defaultSettings)
  const create = useCreate(base, onDone)
  const submit = (event: FormEvent) => {
    event.preventDefault()
    create.mutate({ code: code.trim().toUpperCase(), name: name.trim(), kind, options: writeSettings({}, values), ...(parent ? { parent_id: Number(parent) } : {}) })
  }
  return (
    <form className="vc-card vc-form" onSubmit={submit}>
      <div className="vc-card-head"><h2>Add a new campaign</h2></div>
      <div className="vc-grid">
        <label className="vc-row"><span className="vc-label">Campaign ID</span>
          <input aria-label="Campaign ID" required maxLength={48} value={code} placeholder="e.g. MEDICARE" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,47}" onChange={(e) => setCode(e.target.value)} />
          <small>Letters, digits, - and _. Saved in capitals.</small></label>
        <label className="vc-row"><span className="vc-label">Campaign Name</span><input aria-label="Campaign Name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} /></label>
        <label className="vc-row"><span className="vc-label">Campaign Type</span>
          <select aria-label="Campaign Type" value={kind} onChange={(e) => setKind(e.target.value)}><option value="outreach">Outbound</option><option value="service">Inbound / service</option></select></label>
        <label className="vc-row"><span className="vc-label">Group of campaign</span>
          <select aria-label="Group of campaign" value={parent} onChange={(e) => setParent(e.target.value)}>
            <option value="">None (top-level campaign)</option>
            {rows.filter((r) => !r.parent_id).map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </select></label>
        {ADD_FIELDS.map((key) => fieldByKey.get(key)).filter((f): f is ViciField => !!f).map((field) => (
          <Row key={field.key} field={field} value={values[field.key] ?? ''} onChange={(v) => setValues((s) => ({ ...s, [field.key]: v }))} />
        ))}
      </div>
      {create.isError && <p className="vc-error" role="alert">{errorText(create.error)}</p>}
      <div className="vc-actions"><Button type="submit" variant="primary" disabled={create.isPending}>{create.isPending ? 'Saving…' : 'Submit'}</Button></div>
    </form>
  )
}

function CopyCampaign({ base, rows, onDone }: { base: string; rows: CampaignRow[]; onDone: (id: number) => void }) {
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [source, setSource] = useState(rows[0] ? String(rows[0].id) : '')
  const create = useCreate(base, onDone)
  const submit = (event: FormEvent) => {
    event.preventDefault()
    const from = rows.find((r) => String(r.id) === source)
    if (!from) return
    create.mutate({ code: code.trim().toUpperCase(), name: name.trim(), kind: from.kind, options: writeSettings(optionsOf(from), readSettings(optionsOf(from))),
      ...(from.parent_id ? { parent_id: from.parent_id } : {}) })
  }
  return (
    <form className="vc-card vc-form" onSubmit={submit}>
      <div className="vc-card-head"><h2>Copy a campaign</h2></div>
      <div className="vc-grid">
        <label className="vc-row"><span className="vc-label">Campaign ID</span><input aria-label="Campaign ID" required maxLength={48} pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,47}" value={code} onChange={(e) => setCode(e.target.value)} /></label>
        <label className="vc-row"><span className="vc-label">Campaign Name</span><input aria-label="Campaign Name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} /></label>
        <label className="vc-row"><span className="vc-label">Source Campaign</span>
          <select aria-label="Source Campaign" value={source} onChange={(e) => setSource(e.target.value)}>
            {rows.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </select></label>
      </div>
      {create.isError && <p className="vc-error" role="alert">{errorText(create.error)}</p>}
      <div className="vc-actions"><Button type="submit" variant="primary" disabled={create.isPending || !source}>{create.isPending ? 'Copying…' : 'Submit'}</Button></div>
    </form>
  )
}

function ModifyCampaign({ base, row, rows, canEdit, go }: { base: string; row: CampaignRow; rows: CampaignRow[]; canEdit: boolean; go: (next: Record<string, string>) => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const initial = useMemo(() => readSettings(optionsOf(row)), [row])
  const [values, setValues] = useState(initial)
  const [name, setName] = useState(row.name)
  const [filter, setFilter] = useState('')
  const [closed, setClosed] = useState<Set<string>>(() => new Set(sections.slice(1).map((s) => s.name)))
  const [deleting, setDeleting] = useState(false)
  const dirty = name !== row.name || Object.keys(values).some((k) => values[k] !== initial[k])
  const save = useMutation({
    mutationFn: () => apiRequest(base + '/' + row.id, { method: 'PATCH', body: JSON.stringify({
      ...(name.trim() !== row.name ? { name: name.trim() } : {}), expected_revision: row.configuration.revision, options: writeSettings(optionsOf(row), values) }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Campaign saved') },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + row.id, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Campaign deleted'); go({}) },
  })
  const needle = filter.trim().toLowerCase()
  const groups = rows.filter((r) => r.parent_id === row.id)
  const parent = rows.find((r) => r.id === row.parent_id)
  const toggle = (section: string) => setClosed((s) => { const n = new Set(s); n.has(section) ? n.delete(section) : n.add(section); return n })

  return (
    <form className="vc-modify" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="vc-card">
        <div className="vc-card-head">
          <h2>Modify a campaign: <b>{row.code}</b>{parent && <span className="vc-sub"> · group of {parent.code}</span>}</h2>
          <div className="vc-tools">
            <label className="vc-search"><Search size={14} /><input aria-label="Find a setting" placeholder="Find a setting…" value={filter} onChange={(e) => setFilter(e.target.value)} /></label>
            <button type="button" className="vc-link" onClick={() => setClosed(new Set())}>Expand all</button>
            <button type="button" className="vc-link" onClick={() => setClosed(new Set(sections.map((s) => s.name)))}>Collapse all</button>
          </div>
        </div>
        <div className="vc-grid">
          <label className="vc-row"><span className="vc-label">Campaign ID</span><input aria-label="Campaign ID" value={row.code} disabled /></label>
          <label className="vc-row"><span className="vc-label">Campaign Name</span><input aria-label="Campaign Name" required maxLength={100} value={name} disabled={!canEdit} onChange={(e) => setName(e.target.value)} /></label>
        </div>
      </div>
      {sections.map((section) => {
        const list = section.fields.filter((f) => !needle || f.label.toLowerCase().includes(needle) || f.key.includes(needle))
        if (list.length === 0) return null
        const open = needle !== '' || !closed.has(section.name)
        return (
          <div key={section.name} className="vc-card vc-section">
            <button type="button" className="vc-section-head" aria-expanded={open} onClick={() => toggle(section.name)}>
              {open ? <ChevronDown size={15} /> : <ChevronRight size={15} />}<span>{section.name}</span><em>{list.length}</em>
            </button>
            {open && <div className="vc-grid">{list.map((field) => (
              <Row key={field.key} field={field} value={values[field.key] ?? ''} disabled={!canEdit} onChange={(v) => setValues((s) => ({ ...s, [field.key]: v }))} />
            ))}</div>}
          </div>
        )
      })}
      {!row.parent_id && (
        <div className="vc-card">
          <div className="vc-card-head"><h2>Groups of this campaign</h2>
            {canEdit && <button type="button" className="vc-link" onClick={() => go({ view: 'add', parent: String(row.id) })}>Add a group</button>}</div>
          {groups.length === 0 ? <p className="vc-muted">No groups.</p> : (
            <ul className="vc-groups">{groups.map((g) => <li key={g.id}><button type="button" className="vc-link" onClick={() => go({ view: 'modify', campaign: String(g.id) })}>{g.code} - {g.name}</button></li>)}</ul>
          )}
        </div>
      )}
      {canEdit && (
        <div className="vc-savebar">
          {save.isError && <span className="vc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this campaign. Reload and try again.' : errorText(save.error)}</span>}
          <Button type="button" variant="danger" onClick={() => setDeleting(true)}>Delete this campaign</Button>
          <Button type="submit" variant="primary" disabled={!dirty || save.isPending}>{save.isPending ? 'Saving…' : 'Submit'}</Button>
        </div>
      )}
      {deleting && (
        <Modal title="Delete campaign?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{row.code} - {row.name} will be archived{groups.length ? ' with its groups hidden from the list' : ''}. Call history keeps its name.</p>
          {remove.isError && <p className="vc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions">
            <Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button>
            <Button onClick={() => setDeleting(false)} disabled={remove.isPending}>Cancel</Button>
          </div>
        </Modal>
      )}
    </form>
  )
}
