import { useMemo, useState, type FormEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { ChevronDown, ChevronRight, HelpCircle, Pencil, PhoneCall, PhoneIncoming, Plus, Search, X } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { CampaignRow } from '../configuration-review/CampaignWorkspace'
import { defaultSettings, fieldByKey, readSettings, sections, writeSettings, type CoreOptions, type ViciField } from './vicidial'
import { TableEditor, TableListing, tables } from './CampaignTables'
import { GroupTransfer } from './GroupTransfer'
import tablesCatalog from '../../../../backend/resources/campaign-vicidial-tables.json'
import { usePaging } from '../../usePaging'
import { RowActions } from '../../DataTable'
import { CampaignUsersButton } from './CampaignUsers'
import { CampaignSummary } from '../monitoring/CampaignSummary'
import { Dialing } from '../dialing/workspace'
import '../reports/vicidial-reports.css'
import './campaigns.css'

/** The fields VICIdial asks for on "Add A New Campaign", in its order. */
const ADD_FIELDS = ['campaign_description', 'user_group', 'active', 'park_file_name', 'web_form_address', 'allow_closers', 'hopper_level',
  'auto_dial_level', 'next_agent_call', 'local_call_time', 'voicemail_ext', 'script_id', 'get_call_launch']

interface DidRow { id: number; did: string; name?: string | null; scope: 'campaign' | 'inbound'; campaign_id: number | null; campaign_name: string | null; carrier_code: string | null; carrier_codes?: string[] }
const codesOf = (d: DidRow) => (d.carrier_codes?.length ? d.carrier_codes : d.carrier_code ? [d.carrier_code] : [])
interface Trunk { code: string; name: string; host: string; port: string; transport: string }
interface BotChoice { bots: { id: number; name: string; campaign_id: number | null; active: boolean; did: string | null; mode: string }[]; assignments: { campaign_id: number; bot_id: number | null }[] }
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

const optionsOf = (row: CampaignRow) => row.configuration.options as CoreOptions
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function CampaignsModule() {
  const { orgId } = useWorkspace()
  return orgId ? <Campaigns key={orgId} orgId={orgId} /> : <EmptyState title="Select an organization" />
}

/** The user groups of the campaigns, for the User Groups page; Modify opens the group's campaign settings. */
export function CampaignUserGroups({ orgId }: { orgId: number }) {
  const context = useWorkspace()
  const navigate = useNavigate()
  const membership = context.organizations.find((o) => o.id === orgId)
  const canEdit = !!membership && ['manager', 'owner'].includes(membership.role) && !!context.session?.permissions.includes('campaigns.manage')
  const base = '/api/v1/organizations/' + orgId + '/campaigns'
  const registry = useQuery({ queryKey: ['registry', base], queryFn: ({ signal }) => readDirectory<CampaignRow>(base, signal) })
  const [screen, setScreen] = useState<'groups' | 'transfer'>('groups')
  if (registry.isPending) return <Skeleton label="Loading user groups" />
  if (registry.isError) return <ErrorState message="User groups could not be loaded." retry={() => void registry.refetch()} />
  return (
    <section className="vc-page" aria-label="Campaign user groups">
      <nav className="vc-nav" aria-label="User group screens">
        <button type="button" className={screen === 'groups' ? 'on' : ''} onClick={() => setScreen('groups')}>Show User Groups</button>
        <button type="button" className={screen === 'transfer' ? 'on' : ''} onClick={() => setScreen('transfer')}>Transfer</button>
      </nav>
      {screen === 'transfer' ? <GroupTransfer /> : (
        <CampaignList base={base} canEdit={canEdit} rows={registry.data.filter((r) => !r.archived_at)} groups
          onModify={(id) => navigate('/campaigns?view=modify&campaign=' + id)} />
      )}
    </section>
  )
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
  const canSummary = !!context.session?.permissions.includes('monitoring.read')
  const canDialing = !!context.session?.permissions.includes('dialing.read')

  return (
    <section className="vc-page" aria-label="Campaigns">
      {/* As VICIdial's Campaigns menu: the campaign screens on the left (like the Lists menu), the chosen one on the right. */}
      <div className="vr vc-hub">
        <nav className="vr-menu" aria-label="Campaign screens">
          <div>
            <h3>Campaigns</h3>
            <button type="button" className={['', 'modify', 'add', 'copy', 'summary'].includes(view) ? 'on' : ''} onClick={() => go({})}>Campaigns Main</button>
            {tables.map((t) => <button key={t.key} type="button" className={view === 'table' && table?.key === t.key ? 'on' : ''} onClick={() => go({ view: 'table', t: t.key })}>{t.label}</button>)}
          </div>
          {canDialing && <div>
            <h3>More</h3>
            <button type="button" className={view === 'dialing' ? 'on' : ''} onClick={() => go({ view: 'dialing' })}>Dialing</button>
          </div>}
        </nav>
        <div className="vr-main">
      {view !== 'dialing' && <header className="vc-head"><h1>{view === 'table' && table ? table.label : view === 'add' ? 'Add A New Campaign' : view === 'copy' ? 'Copy Campaign' : view === 'summary' ? 'Real-Time Campaigns Summary' : 'Campaigns'}</h1></header>}
      {/* Campaigns Main's own links, as on VICIdial's campaign screen. */}
      {['', 'add', 'copy', 'summary'].includes(view) && <nav className="vc-links" aria-label="Campaigns Main">
        <button type="button" className={view === '' ? 'on' : ''} onClick={() => go({})}>Show Campaigns</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New Campaign</button>}
        {canEdit && <button type="button" className={view === 'copy' ? 'on' : ''} onClick={() => go({ view: 'copy' })}>Copy Campaign</button>}
        {canSummary && <button type="button" className={view === 'summary' ? 'on' : ''} onClick={() => go({ view: 'summary' })}>Real-Time Campaigns Summary</button>}
      </nav>}
      {registry.isPending ? <Skeleton label="Loading campaigns" />
        : registry.isError ? <ErrorState message="Campaigns could not be loaded." retry={() => void registry.refetch()} />
        : view === 'add' && canEdit ? <AddCampaign base={base} onDone={(id) => go({ view: 'modify', campaign: String(id) })} />
        : view === 'summary' && canSummary ? <div className="vc-summary"><CampaignSummary /></div>
        : view === 'dialing' && canDialing ? <div className="vc-summary"><Dialing /></div>
        : view === 'copy' && canEdit ? <CopyCampaign base={base} rows={rows} onDone={(id) => go({ view: 'modify', campaign: String(id) })} />
        : view === 'table' && table && selected ? <TableEditor key={table.key + ':' + selected.id + ':' + selected.configuration.revision} base={base} table={table} row={selected} canEdit={canEdit} />
        : view === 'table' && table ? <TableListing table={table} rows={ordered} onModify={(id) => go({ view: 'table', t: table.key, campaign: String(id) })} />
        : view === 'modify' && selected ? <ModifyCampaign key={selected.id + ':' + selected.configuration.revision} base={base} row={selected} rows={rows} canEdit={canEdit} go={go} />
        : <CampaignList base={base} canEdit={canEdit} rows={rows} onModify={(id) => go({ view: 'modify', campaign: String(id) })} />}
        </div>
      </div>
    </section>
  )
}

/**
 * The campaign listing. The Campaigns page lists the campaigns; the User Groups page (groups) lists the user groups made inside
 * them, with a campaign to filter by, in the same table: numbers, active, bot, users and actions work the same way.
 */
function CampaignList({ base, canEdit, rows, onModify, groups = false }: { base: string; canEdit: boolean; rows: CampaignRow[]; onModify: (id: number) => void; groups?: boolean }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const setActive = useMutation({
    mutationFn: ({ row, value }: { row: CampaignRow; value: string }) => apiRequest(base + '/' + row.id, { method: 'PATCH', body: JSON.stringify({
      expected_revision: row.configuration.revision, options: writeSettings(optionsOf(row), { ...readSettings(optionsOf(row)), active: value }) }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Campaign saved') },
    onError: (error) => notify(errorText(error)),
  })
  const [renaming, setRenaming] = useState<CampaignRow | null>(null)
  const [deleting, setDeleting] = useState<CampaignRow | null>(null)
  const [newName, setNewName] = useState('')
  const rename = useMutation({
    mutationFn: (row: CampaignRow) => apiRequest(base + '/' + row.id, { method: 'PATCH', body: JSON.stringify({ name: newName.trim() }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Campaign renamed'); setRenaming(null) },
  })
  const remove = useMutation({
    mutationFn: (row: CampaignRow) => apiRequest(base + '/' + row.id + '/permanent', { method: 'DELETE' }),
    onSuccess: async () => {
      await Promise.all([cache.invalidateQueries({ queryKey: ['registry'] }), cache.invalidateQueries({ queryKey: ['campaign-dids'] }), cache.invalidateQueries({ queryKey: ['campaign-assignments'] })])
      notify('Campaign deleted'); setDeleting(null)
    },
  })
  const orgBase = base.replace(/\/campaigns$/, '')
  const dids = useQuery({ queryKey: ['campaign-dids', orgBase], queryFn: ({ signal }) => readDirectory<DidRow>(orgBase + '/campaign-dids', signal) })
  const removeDid = useMutation({
    mutationFn: (id: number) => apiRequest(orgBase + '/campaign-dids/' + id, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['campaign-dids', orgBase] }); notify('Number removed') },
    onError: (error) => notify(errorText(error)),
  })
  // The bots of the campaigns: a campaign or group with an active bot lets you choose, per row, whether that bot takes its answered calls.
  const botsUrl = orgBase + '/bots'
  const botList = useQuery<BotChoice>({ queryKey: ['voice-bots', orgBase], retry: false, queryFn: ({ signal }) => apiRequest<BotChoice>(botsUrl, { signal }).then((r) => r.data) })
  const botsOf = (row: CampaignRow) => (botList.data?.bots ?? []).filter((b) => b.active && b.did && b.mode === 'auto_dial' && b.campaign_id === (row.parent_id ?? row.id))
  const botValue = (row: CampaignRow) => {
    const chosen = botList.data?.assignments.find((a) => a.campaign_id === row.id)
    return chosen ? (chosen.bot_id === null ? '' : String(chosen.bot_id)) : String(botsOf(row)[0]?.id ?? '')
  }
  const setBot = useMutation({
    mutationFn: ({ row, value }: { row: CampaignRow; value: string }) => apiRequest(botsUrl + '/campaigns/' + row.id, { method: 'PUT', body: JSON.stringify({ bot_id: value === '' ? null : Number(value) }) }),
    onSuccess: async (_data, { row, value }) => { await cache.invalidateQueries({ queryKey: ['voice-bots'] }); notify(value === '' ? 'Bot switched off for ' + row.name : 'Bot switched on for ' + row.name) },
    onError: (error) => notify(errorText(error)),
  })
  const trunks = useTrunks(orgBase)
  const trunkOf = (code: string | null) => trunks.find((t) => t.code === code)
  const [adding, setAdding] = useState<{ campaign: CampaignRow; scope: 'campaign' | 'inbound' } | null>(null)
  const [editing, setEditing] = useState<DidRow | null>(null)
  const inboundDids = (dids.data ?? []).filter((d) => d.scope === 'inbound')
  const [activeOnly, setActiveOnly] = useState(false)
  const campaigns = rows.filter((r) => !r.parent_id)
  // User Groups: each campaign is a row that opens to show its user groups.
  const [opened, setOpened] = useState<Set<number>>(() => new Set())
  const [addingGroup, setAddingGroup] = useState<string | null>(null)
  const isShown = (r: CampaignRow) => !activeOnly || readSettings(optionsOf(r)).active === 'Y'
  const groupsOf = (campaign: CampaignRow) => rows.filter((r) => r.parent_id === campaign.id && isShown(r))
  const toggleCampaign = (id: number) => setOpened((current) => { const next = new Set(current); if (next.has(id)) next.delete(id); else next.add(id); return next })
  const shown = groups ? campaigns : campaigns.filter(isShown)
  const paged = usePaging(shown, 10, groups ? 'user-groups' : 'campaigns')
  const renderRow = (r: CampaignRow) => {
    const s = readSettings(optionsOf(r))
    return (
      <tr key={r.id} className={groups ? 'vc-group-row' : undefined}>
        <td className="vc-name"><b>{r.name}</b><small>{r.code}</small></td>
        {!groups && <td className="vc-dids">
          {(dids.data ?? []).filter((d) => d.scope === 'campaign' && d.campaign_id === r.id).map((d) => (
            <div key={d.id} className="vc-did">
              <PhoneCall size={13} aria-hidden="true" /><b>{d.name || showDid(d.did)}</b>{d.name && <span className="vc-did-num">{showDid(d.did)}</span>}
              {codesOf(d).map((c) => <small key={c}>{trunkLine(trunkOf(c)) || c}</small>)}
              {canEdit && <button type="button" className="vc-did-edit" aria-label={'Edit ' + d.did} onClick={() => setEditing(d)}><Pencil size={12} /></button>}
              {canEdit && <button type="button" aria-label={'Remove ' + d.did} onClick={() => removeDid.mutate(d.id)}><X size={12} /></button>}
            </div>
          ))}
          {canEdit && ((dids.data ?? []).some((d) => d.scope === 'campaign' && d.campaign_id === r.id)
            ? <button type="button" className="vc-mini vc-plus" aria-label={'Add another number to ' + r.name} title="Add another number" onClick={() => setAdding({ campaign: r, scope: 'campaign' })}>+</button>
            : <span className="vc-didbtns">
              <button type="button" className="vc-mini" aria-label={'Add a campaign DID to ' + r.name} title="Campaign DID: calls to this number reach only this campaign's agents" onClick={() => setAdding({ campaign: r, scope: 'campaign' })}><PhoneCall size={12} aria-hidden="true" /><span>Campaign</span></button>
              <button type="button" className="vc-mini" aria-label={'Add an inbound DID to ' + r.name} title="Inbound DID: calls to this number reach the agents of every campaign" onClick={() => setAdding({ campaign: r, scope: 'inbound' })}><PhoneIncoming size={12} aria-hidden="true" /><span>Inbound</span></button>
            </span>)}
        </td>}
        {!groups && <td>{canEdit
          ? <select className={'vc-yn-select ' + (s.active === 'Y' ? 'y' : 'n')} aria-label={'Active for ' + r.code} value={s.active} disabled={setActive.isPending} onChange={(e) => setActive.mutate({ row: r, value: e.target.value })}><option value="Y">Y</option><option value="N">N</option></select>
          : <span className={'vc-yn ' + (s.active === 'Y' ? 'y' : 'n')}>{s.active}</span>}</td>}
        {/* Every campaign has the bot choice: No bot when it has none, and the bot of the campaign when one is assigned. */}
        {!groups && <td className="vc-bot">
          <select className={'vc-bot-select' + (botValue(r) !== '' ? ' on' : '')} aria-label={'Bot for ' + r.name} value={botValue(r)} disabled={!canEdit || setBot.isPending || botsOf(r).length === 0} onChange={(e) => setBot.mutate({ row: r, value: e.target.value })}>
            <option value="">No bot</option>
            {botsOf(r).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select></td>}
        {!groups && <><td>{s.user_group || '---ALL---'}</td>
        <td>{s.dial_method}</td>
        <td>{s.auto_dial_level}</td>
        <td>{s.lead_order}</td>
        <td className="vc-statuses">{s.dial_statuses}</td></>}
        {!groups && <td className="vc-users"><CampaignUsersButton row={r} rows={rows} /></td>}
        <td className="vc-actions"><RowActions name={r.name}>
          {groups && <CampaignUsersButton row={r} rows={rows} />}
          <Button onClick={() => onModify(r.id)}>Settings</Button>
          {canEdit && <Button onClick={() => { setNewName(r.name); setRenaming(r) }}>Rename</Button>}
          {canEdit && <Button variant="danger" onClick={() => setDeleting(r)}>Delete</Button>}
        </RowActions></td>
      </tr>
    )
  }
  return (
    <div className="vc-card">
      <div className="vc-card-head">
        <h2>{groups ? 'User group listings' : 'Campaign listings'}</h2>
        {!groups && <label className="vc-check"><input type="checkbox" checked={activeOnly} onChange={(e) => setActiveOnly(e.target.checked)} />show only active campaigns</label>}
        {groups && canEdit && <Button className="vc-head-right" variant="primary" onClick={() => setAddingGroup('')} disabled={campaigns.length === 0}>Add a user group</Button>}
      </div>
      {!groups && inboundDids.length > 0 && (
        <div className="vc-didbar"><PhoneIncoming size={14} aria-hidden="true" /><b>Inbound numbers (ring every campaign):</b>
          {inboundDids.map((d) => <span key={d.id} className="vc-chip inbound" title={codesOf(d).map((c) => trunkLine(trunkOf(c)) || c).join('\n')}>{showDid(d.did)}{codesOf(d).map((c) => <em key={c}>{trunkLine(trunkOf(c)) || c}</em>)}{canEdit && <button type="button" aria-label={'Edit ' + d.did} onClick={() => setEditing(d)}><Pencil size={11} /></button>}{canEdit && <button type="button" aria-label={'Remove ' + d.did} onClick={() => removeDid.mutate(d.id)}><X size={12} /></button>}</span>)}
        </div>
      )}
      {shown.length === 0 ? <EmptyState title="No campaigns yet" /> : (
        <div className="vc-scroll">
          <table className="vc-table">
            <thead>{groups
              ? <tr><th>Campaign / user group</th><th className="vc-th-actions">Actions</th></tr>
              : <tr><th>Campaign</th><th>Numbers</th><th>Active</th><th>Bot</th><th>Group</th><th>Dial method</th><th>Level</th><th>Lead order</th><th>Dial statuses</th><th>Users</th><th>Actions</th></tr>}</thead>
            <tbody>
              {groups ? campaigns.flatMap((campaign) => {
                const list = groupsOf(campaign)
                const open = opened.has(campaign.id)
                return [
                  <tr key={'campaign:' + campaign.id} className="vc-camp-row">
                    <td colSpan={2}>
                      <div className="vc-camp-line">
                        <button type="button" className="vc-camp-toggle" aria-expanded={open} onClick={() => toggleCampaign(campaign.id)}>
                          {open ? <ChevronDown size={15} aria-hidden="true" /> : <ChevronRight size={15} aria-hidden="true" />}<b>{campaign.name}</b>
                          <span className="vc-muted">{list.length} user group{list.length === 1 ? '' : 's'}</span>
                        </button>
                        {canEdit && <button type="button" className="vc-mini vc-camp-add" onClick={() => setAddingGroup(String(campaign.id))}><Plus size={12} aria-hidden="true" />Add user group</button>}
                      </div>
                    </td>
                  </tr>,
                  ...(!open ? [] : list.length ? list.map(renderRow)
                    : [<tr key={'empty:' + campaign.id}><td colSpan={2} className="vc-muted vc-camp-empty">No user groups in {campaign.name} yet.</td></tr>]),
                ]
              }) : paged.rows.map(renderRow)}
            </tbody>
          </table>
        </div>
      )}
      {!groups && paged.pager}
      {renaming && (
        <Modal title={'Edit ' + renaming.name} onClose={() => { if (!rename.isPending) setRenaming(null) }}>
          <form className="vc-didform" onSubmit={(e) => { e.preventDefault(); if (newName.trim()) rename.mutate(renaming) }}>
            <label className="vc-row"><span className="vc-label">Campaign name</span>
              <input aria-label="Campaign name" required autoFocus maxLength={100} value={newName} onChange={(e) => setNewName(e.target.value)} /></label>
            <p className="vc-muted">All other settings are on the Modify screen.</p>
            {rename.isError && <p className="vc-error" role="alert">{errorText(rename.error)}</p>}
            <div className="actions"><Button type="submit" variant="primary" disabled={rename.isPending || !newName.trim()}>{rename.isPending ? 'Saving…' : 'Save'}</Button><Button type="button" onClick={() => setRenaming(null)} disabled={rename.isPending}>Cancel</Button></div>
          </form>
        </Modal>
      )}
      {deleting && (
        <Modal title={'Delete ' + deleting.name + '?'} onClose={() => { if (!remove.isPending) setDeleting(null) }}>
          <div className="vc-didform">
            <p>This deletes <b>{deleting.name}</b>{rows.some((x) => x.parent_id === deleting.id) ? ', its groups' : ''}, its numbers, its user assignments and its settings for good. It is not kept under archived and cannot be undone.</p>
            {remove.isError && <p className="vc-error" role="alert">{errorText(remove.error)}</p>}
            <div className="actions"><Button type="button" variant="danger" disabled={remove.isPending} onClick={() => remove.mutate(deleting)}>{remove.isPending ? 'Deleting…' : 'Delete permanently'}</Button><Button type="button" onClick={() => setDeleting(null)} disabled={remove.isPending}>Cancel</Button></div>
          </div>
        </Modal>
      )}
      {adding && <AddDid orgBase={orgBase} trunks={trunks} campaign={adding.campaign} initial={adding.scope} onClose={() => setAdding(null)} />}
      {addingGroup !== null && <AddUserGroup base={base} campaigns={campaigns} initial={addingGroup} onClose={(id) => { if (id) setOpened((current) => new Set(current).add(id)); setAddingGroup(null) }} />}
      {editing && <AddDid orgBase={orgBase} trunks={trunks} edit={editing} initial={editing.scope} onClose={() => setEditing(null)} />}
    </div>
  )
}

/** A new user group: a group made inside a campaign, with the campaign's kind and the usual new-campaign settings. */
function AddUserGroup({ base, campaigns, initial, onClose }: { base: string; campaigns: CampaignRow[]; initial: string; onClose: (openCampaign?: number) => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const [campaign, setCampaign] = useState(initial || (campaigns.length === 1 && campaigns[0] ? String(campaigns[0].id) : ''))
  const [name, setName] = useState('')
  const create = useMutation({
    mutationFn: () => {
      const parent = campaigns.find((c) => String(c.id) === campaign)
      return apiRequest(base, { method: 'POST', body: JSON.stringify({ code: 'C-' + crypto.randomUUID().slice(0, 12).toUpperCase(), name: name.trim(),
        kind: parent?.kind ?? 'outreach', options: writeSettings({}, defaultSettings()), parent_id: Number(campaign) }) })
    },
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('User group added'); onClose(Number(campaign)) },
  })
  return (
    <Modal title="Add a user group" onClose={() => { if (!create.isPending) onClose() }}>
      <form className="vc-didform" onSubmit={(e) => { e.preventDefault(); if (campaign && name.trim()) create.mutate() }}>
        <label className="vc-row"><span className="vc-label">Campaign</span>
          <select aria-label="Campaign of the user group" required value={campaign} onChange={(e) => setCampaign(e.target.value)}>
            <option value="">Choose a campaign</option>
            {campaigns.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select></label>
        <label className="vc-row"><span className="vc-label">User group name</span>
          <input aria-label="User group name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} /></label>
        {create.isError && <p className="vc-error" role="alert">{errorText(create.error)}</p>}
        <div className="actions"><Button type="submit" variant="primary" disabled={create.isPending || !campaign || !name.trim()}>{create.isPending ? 'Saving…' : 'Add user group'}</Button><Button type="button" onClick={() => onClose()} disabled={create.isPending}>Cancel</Button></div>
      </form>
    </Modal>
  )
}

function AddDid({ orgBase, trunks, campaign, edit, initial, onClose }: { orgBase: string; trunks: Trunk[]; campaign?: CampaignRow; edit?: DidRow; initial: 'campaign' | 'inbound'; onClose: () => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const [scope, setScope] = useState(initial)
  const [number, setNumber] = useState(edit ? showDid(edit.did) : '')
  const [dname, setDname] = useState(edit?.name ?? '')
  const [more, setMore] = useState<{ name: string; number: string }[]>([])                            // extra numbers added in the same form (new numbers only)
  const [kept, setKept] = useState<string[]>(edit ? codesOf(edit) : [])   // IPs already in the inventory that stay allowed for this number
  const [ips, setIps] = useState<string[]>([''])                          // new IP addresses typed in this form
  const typed = ips.map((v) => v.trim()).filter(Boolean)
  const bad = typed.filter((v) => !/^(\d{1,3}\.){3}\d{1,3}$/.test(v) || v.split('.').some((n) => Number(n) > 255))
  const badNumber = (v: string) => !/^\+?[0-9 ()\-.]{7,24}$/.test(v.trim())
  const extra = more.map((m) => ({ name: m.name.trim(), number: m.number.trim() })).filter((m) => m.name || m.number)
  const badMore = extra.filter((m) => badNumber(m.number) || !m.name)
  const lineOf = (code: string) => trunkLine(trunks.find((t) => t.code === code)) || code
  const save = useMutation({
    mutationFn: async () => {
      // Every new IP goes into the SIP Trunk Inventory (allowed by IP), which opens it on the call server too.
      const codes = [...kept]
      const digits = number.replace(/\D/g, '')
      for (const ip of [...new Set(typed)]) {
        const known = trunks.find((t) => t.host === ip)
        if (known) { if (!codes.includes(known.code)) codes.push(known.code); continue }
        const code = 'TRK-' + crypto.randomUUID().slice(0, 12).toUpperCase()
        await apiRequest(orgBase + '/carrier-assets', { method: 'POST', body: JSON.stringify({ name: (dname.trim() || digits ? (dname.trim() || digits) + ' · ' : '') + ip, code, kind: 'carrier', provider_key: null, profile: {
          group_id: 1, driver: 'PJSIP', peer: 'Other SIP peer', host: ip, port: 5060, transport: 'UDP', auth: 'IP allowlist', codec: 'PCMU',
          dtmf: 'RFC4733', media: 'RTP', three_way: 'disabled', channel_limit: 1, status: 'ready' } }) })
        codes.push(code)
      }
      if (edit) return apiRequest(orgBase + '/campaign-dids/' + edit.id, { method: 'PATCH', body: JSON.stringify({ did: number.trim(), name: dname.trim() || null, carrier_codes: codes }) })
      // Every number gets the same type and the same allowed IPs. A number that fails stays in the form; the IPs just saved are kept for the retry.
      const failed: { name: string; number: string }[] = []
      let firstError: unknown = null
      for (const { name: didName, number: did } of [{ name: dname.trim(), number: number.trim() }, ...extra]) {
        try {
          await apiRequest(orgBase + '/campaign-dids', { method: 'POST', body: JSON.stringify({ did, ...(didName ? { name: didName } : {}), scope, ...(scope === 'campaign' && campaign ? { campaign_id: campaign.id } : {}), carrier_codes: codes }) })
        } catch (error) { failed.push({ name: didName, number: did }); firstError ??= error }
      }
      if (failed.length > 0) {
        setKept(codes); setIps(['']); setDname(failed[0]!.name); setNumber(failed[0]!.number); setMore(failed.slice(1))
        await Promise.all([cache.invalidateQueries({ queryKey: ['campaign-dids', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-assets', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-profiles', orgBase] })])
        throw new ApiError(0, failed.length + ' number(s) were not added (' + failed.map((x) => x.number).join(', ') + '): ' + errorText(firstError))
      }
      return null
    },
    onSuccess: async () => {
      await Promise.all([cache.invalidateQueries({ queryKey: ['campaign-dids', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-assets', orgBase] }), cache.invalidateQueries({ queryKey: ['did-trunk-profiles', orgBase] }),
        cache.invalidateQueries({ queryKey: ['registry'] })])
      notify(edit ? 'Number saved' : extra.length > 0 ? extra.length + 1 + ' numbers added' : 'Number added'); onClose()
    },
  })
  const name = campaign?.name ?? edit?.campaign_name ?? 'every campaign'
  return (
    <Modal title={(edit ? 'Edit DID · ' : 'Add a DID · ') + name} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="vc-didform" onSubmit={(e) => { e.preventDefault(); if (bad.length === 0 && badMore.length === 0) save.mutate() }}>
        {!edit && <div className="vc-choice" role="radiogroup" aria-label="Type of number">
          <label className={scope === 'campaign' ? 'on' : ''}><input type="radio" name="scope" checked={scope === 'campaign'} onChange={() => setScope('campaign')} />
            <PhoneCall size={18} aria-hidden="true" /><b>Campaign DID</b><small>Calls to this number reach only {name}'s agents.</small></label>
          <label className={scope === 'inbound' ? 'on' : ''}><input type="radio" name="scope" checked={scope === 'inbound'} onChange={() => setScope('inbound')} />
            <PhoneIncoming size={18} aria-hidden="true" /><b>Inbound DID</b><small>Calls to this number reach the agents of every campaign.</small></label>
        </div>}
        {edit && <p className="vc-muted">{edit.scope === 'inbound' ? 'Inbound DID: reaches the agents of every campaign.' : 'Campaign DID: reaches only ' + name + "'s agents."}</p>}
        <label className="vc-row"><span className="vc-label">Name</span>
          <input aria-label="Name" required autoFocus maxLength={80} placeholder="e.g. Medicare main line" value={dname} onChange={(e) => setDname(e.target.value)} /></label>
        <label className="vc-row"><span className="vc-label">Phone number</span>
          <input aria-label="Phone number" required inputMode="tel" maxLength={24} placeholder="e.g. +1 555 010 0100" value={number} onChange={(e) => setNumber(e.target.value)} /></label>
        {!edit && more.map((value, index) => (
          <div className="vc-ipin" key={index}>
            <div className="vc-didpair">
              <label className="vc-row"><span className="vc-label">Name {index + 2}</span>
                <input aria-label={'Name ' + (index + 2)} maxLength={80} placeholder="e.g. Medicare second line" value={value.name}
                  onChange={(e) => setMore(more.map((v, k) => (k === index ? { ...v, name: e.target.value } : v)))} /></label>
              <label className="vc-row"><span className="vc-label">Phone number {index + 2}</span>
                <input aria-label={'Phone number ' + (index + 2)} inputMode="tel" maxLength={24} placeholder="e.g. +1 555 010 0101" value={value.number}
                  onChange={(e) => setMore(more.map((v, k) => (k === index ? { ...v, number: e.target.value } : v)))} /></label>
            </div>
            <button type="button" className="vc-ipremove" aria-label={'Remove phone number ' + (index + 2)} onClick={() => setMore(more.filter((_, k) => k !== index))}><X size={14} /></button>
          </div>
        ))}
        {!edit && <Button type="button" onClick={() => setMore([...more, { name: '', number: '' }])}>+ Add another number</Button>}
        {badMore.length > 0 && <p className="vc-error" role="alert">Give every extra number a name and 7 to 24 digits, like +1 555 010 0100.</p>}
        <fieldset className="vc-trunk">
          <legend>Allow the carrier's IPs (whitelist)</legend>
          {kept.length > 0 && <ul className="vc-iplist" aria-label="Allowed IPs">
            {kept.map((code) => <li key={code}><span>{lineOf(code)}</span>
              <button type="button" aria-label={'Remove ' + lineOf(code)} onClick={() => setKept(kept.filter((c) => c !== code))}><X size={12} /></button></li>)}
          </ul>}
          {ips.map((value, index) => (
            <div className="vc-ipin" key={index}>
              <label className="vc-row"><span className="vc-label">IP address{ips.length > 1 ? ' ' + (index + 1) : ''}</span>
                <input aria-label={'IP address ' + (index + 1)} maxLength={15} inputMode="decimal" placeholder="e.g. 203.0.113.10" value={value}
                  onChange={(e) => setIps(ips.map((v, k) => (k === index ? e.target.value.replace(/[^0-9.]/g, '') : v)))} /></label>
              {ips.length > 1 && <button type="button" className="vc-ipremove" aria-label={'Remove IP address ' + (index + 1)} onClick={() => setIps(ips.filter((_, k) => k !== index))}><X size={14} /></button>}
            </div>
          ))}
          <Button type="button" onClick={() => setIps([...ips, ''])}>+ Add another IP</Button>
          {bad.length > 0 && <p className="vc-error" role="alert">Enter each IP as four numbers up to 255, like 203.0.113.10.</p>}
          <small className="vc-muted">Each IP is saved in the SIP Trunk Inventory (port 5060, UDP, "IP allowlist") and allowed on the call server. A number can have as many IPs as you need.</small>
        </fieldset>
        <p className="vc-muted">Either way the agent who has been free the longest is rung first. Agents who are paused, on a call or in Manual mode are skipped.</p>
        {save.isError && <p className="vc-error" role="alert">{errorText(save.error)}</p>}
        <div className="actions"><Button type="submit" variant="primary" disabled={save.isPending || !number.trim() || bad.length > 0 || badMore.length > 0}>{save.isPending ? 'Saving…' : edit ? 'Save changes' : extra.length > 0 ? 'Add ' + (extra.length + 1) + ' numbers' : 'Add number'}</Button><Button type="button" onClick={onClose} disabled={save.isPending}>Cancel</Button></div>
      </form>
    </Modal>
  )
}

/** Local Call Time as on VICIdial: a drop-down of the call times made on Admin > Call Times ("code - name"). */
function CallTimeSelect({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  const { orgId } = useWorkspace()
  const url = '/api/v1/organizations/' + orgId + '/call-times'
  const times = useQuery({ queryKey: ['call-time-choices', url], enabled: !!orgId, staleTime: 60_000,
    queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(url, signal) })
  const list = times.data ?? []
  return (
    <select aria-label={field.label} value={value} disabled={disabled || times.isPending} onChange={(e) => onChange(e.target.value)}>
      {value !== '' && !list.some((t) => t.code === value) && <option value={value}>{value}</option>}
      {list.map((t) => <option key={t.code} value={t.code}>{t.code} - {t.name}</option>)}
    </select>
  )
}

/**
 * Safe Harbor Audio or Answering Machine Message: a built-in message ("We're sorry, all of our representatives are busy..." or "this is a
 * courtesy call...") or a clip of the Audio Library.
 */
function SafeHarborSelect({ field, value, onChange, disabled, builtIn = 'safe-harbor', builtInLabel = 'Built-in message (all agents busy)' }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean; builtIn?: string; builtInLabel?: string }) {
  const { orgId } = useWorkspace()
  const url = '/api/v1/organizations/' + orgId + '/configuration-references/audio-library'
  const clips = useQuery({ queryKey: ['safe-harbor-clips', url], enabled: !!orgId, staleTime: 60_000, retry: false,
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(url, signal) })
  const list = clips.data ?? []
  const known = (value === builtIn && builtIn !== '') || list.some((c) => String(c.id) === value)
  return (
    <select aria-label={field.label} value={known ? value : builtIn} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
      <option value={builtIn}>{builtInLabel}</option>
      {list.map((c) => <option key={c.id} value={String(c.id)}>Audio Library: {c.name}</option>)}
    </select>
  )
}

/** Drop Transfer Group or AMD Inbound Group: another campaign whose agents take the call (Drop Action IN_GROUP, AMD action INGROUP). */
function DropGroupSelect({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  const { orgId } = useWorkspace()
  const base = '/api/v1/organizations/' + orgId + '/campaigns'
  const registry = useQuery({ queryKey: ['registry', base], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<CampaignRow>(base, signal) })
  const list = (registry.data ?? []).filter((c) => !c.archived_at && !c.parent_id)
  return (
    <select aria-label={field.label} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
      <option value="---NONE---">---NONE---</option>
      {value !== '---NONE---' && value !== '' && !list.some((c) => c.code === value) && <option value={value}>{value}</option>}
      {list.map((c) => <option key={c.id} value={c.code}>{c.code} - {c.name}</option>)}
    </select>
  )
}

/** The workspace's in-groups (VICIdial In-Groups), for Allowed Transfer Groups and Default Transfer Group. */
function useInGroups() {
  const { orgId } = useWorkspace()
  const url = '/api/v1/organizations/' + orgId + '/inbound-groups'
  return useQuery({ queryKey: ['campaign-ingroups', url], enabled: !!orgId, staleTime: 60_000, retry: false,
    queryFn: ({ signal }) => readDirectory<{ code: string; name: string; active: string }>(url, signal) })
}

/** Allowed Transfer Groups: the in-groups this campaign's agents may transfer to, saved as their IDs separated by spaces (as VICIdial keeps them). */
function TransferGroupsPick({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  const groups = useInGroups()
  const chosen = new Set(value.split(/[\s,]+/).filter(Boolean))
  const toggle = (code: string) => {
    const next = new Set(chosen)
    if (next.has(code)) next.delete(code); else next.add(code)
    onChange([...next].join(' '))
  }
  const list = groups.data ?? []
  if (groups.isPending) return <span className="vc-muted">Loading in-groups…</span>
  if (list.length === 0) return <span className="vc-muted">No in-groups yet. Add one under Inbound &gt; In-Groups.</span>
  return (
    <span className="vc-checks" role="group" aria-label={field.label}>
      {list.map((g) => (
        <label key={g.code}><input type="checkbox" checked={chosen.has(g.code)} disabled={disabled} onChange={() => toggle(g.code)} />{g.code} - {g.name}{g.active === 'N' ? ' (inactive)' : ''}</label>
      ))}
    </span>
  )
}

function DefaultTransferGroupSelect({ field, value, onChange, disabled }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean }) {
  const list = useInGroups().data ?? []
  return (
    <select aria-label={field.label} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
      <option value="---NONE---">---NONE---</option>
      {value !== '---NONE---' && value !== '' && !list.some((g) => g.code === value) && <option value={value}>{value}</option>}
      {list.map((g) => <option key={g.code} value={g.code}>{g.code} - {g.name}</option>)}
    </select>
  )
}

function Control({ field, value, onChange, disabled, choices }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean; choices?: string[] }) {
  if (field.key === 'local_call_time' && !choices) return <CallTimeSelect field={field} value={value} onChange={onChange} disabled={disabled} />
  if (field.key === 'safe_harbor_audio' && !choices) return <SafeHarborSelect field={field} value={value} onChange={onChange} disabled={disabled} />
  if (field.key === 'xfer_groups' && !choices) return <TransferGroupsPick field={field} value={value} onChange={onChange} disabled={disabled} />
  if (field.key === 'default_xfer_group' && !choices) return <DefaultTransferGroupSelect field={field} value={value} onChange={onChange} disabled={disabled} />
  if (field.key === 'dead_trigger_filename' && !choices) return <SafeHarborSelect field={field} value={value} onChange={onChange} disabled={disabled} builtIn="" builtInLabel="None (alert tone)" />
  if (field.key === 'am_message_exten' && !choices) return <SafeHarborSelect field={field} value={value} onChange={onChange} disabled={disabled} builtIn="am-message" builtInLabel="Built-in message (courtesy call)" />
  if ((field.key === 'drop_inbound_group' || field.key === 'amd_inbound_group') && !choices) return <DropGroupSelect field={field} value={value} onChange={onChange} disabled={disabled} />
  if (field.type === 'choice' || choices) {
    const options = choices ?? field.options ?? []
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

/** A new (top-level) campaign. User groups inside a campaign are added on the User Groups page. */
function AddCampaign({ base, onDone }: { base: string; onDone: (id: number) => void }) {
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [kind, setKind] = useState('outreach')
  const [values, setValues] = useState(defaultSettings)
  const create = useCreate(base, onDone)
  const submit = (event: FormEvent) => {
    event.preventDefault()
    create.mutate({ code: code.trim().toUpperCase(), name: name.trim(), kind, options: writeSettings({}, values) })
  }
  return (
    <form className="vc-card vc-form vc-addform" onSubmit={submit}>
      <div className="vc-card-head"><h2>Add a new campaign</h2></div>
      <div className="vc-grid">
        <label className="vc-row"><span className="vc-label">Campaign ID</span>
          <input aria-label="Campaign ID" required maxLength={48} value={code} placeholder="e.g. MEDICARE" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,47}" onChange={(e) => setCode(e.target.value)} />
          <small>Letters, digits, - and _. Saved in capitals.</small></label>
        <label className="vc-row"><span className="vc-label">Campaign Name</span><input aria-label="Campaign Name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} /></label>
        <label className="vc-row"><span className="vc-label">Campaign Type</span>
          <select aria-label="Campaign Type" value={kind} onChange={(e) => setKind(e.target.value)}><option value="outreach">Outbound</option><option value="service">Inbound / service</option></select></label>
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

const systemStatuses = (tablesCatalog as { system_statuses: { status: string; status_name: string }[] }).system_statuses

/** VICIdial's Basic View of a campaign, in its order; '#statuses' is the Dial Status list. */
const BASIC_VIEW = ['campaign_description', 'active', 'user_group', 'park_file_name', 'web_form_address', 'allow_closers', 'default_xfer_group', 'campaign_allow_inbound',
  '#statuses', 'lead_order', 'list_order_mix', 'lead_filter_id', 'hopper_level', 'dial_method', 'auto_dial_level', 'adaptive_intensity', 'script_id', 'get_call_launch']
/** Settings shown by the Dial Status list instead of as fields of their own. */
const STATUS_KEYS = new Set(['dial_status', 'dial_statuses'])

/** The campaign's Dial Statuses, in order: the codes before the closing "-". */
const parseStatuses = (value: string) => {
  const list: string[] = []
  for (const token of value.trim().split(/\s+/)) {
    if (token === '-') break
    if (token !== '' && !list.includes(token.toUpperCase())) list.push(token.toUpperCase())
  }
  return list
}
const writeStatuses = (list: string[]) => (list.length ? list.join(' ') + ' -' : '-')
/** A status code as the dialer stores it on a lead: capitals, digits and _ only. */
const statusCode = (code: string) => code.toUpperCase().replace(/[^A-Z0-9_]/g, '').slice(0, 32)
/** The web phone's own dispositions, saved as the lead's status in capitals. */
const BUILT_IN_DISPOSITIONS: [string, string][] = [['INFORMATION_PROVIDED', 'Information provided'], ['CALLBACK_REQUESTED', 'Callback requested'],
  ['NOT_INTERESTED', 'Not interested'], ['WRONG_NUMBER', 'Wrong number'], ['VOICEMAIL_LEFT', 'Voicemail left']]

/** One "Label: value" line of the campaign screen, with the setting's help on the question mark. */
function ViewRow({ label, help, bound, children }: { label: string; help?: string; bound?: boolean; children: ReactNode }) {
  return (
    <div className="vd-row">
      <span className="vd-label">{label}:{bound && <i title="Used by this dialer now">●</i>}</span>
      <span className="vd-value">{children}{help && <span className="vd-help" title={help} aria-label={'About ' + label}><HelpCircle size={14} /></span>}</span>
    </div>
  )
}

function FieldRow({ field, value, onChange, disabled, choices }: { field: ViciField; value: string; onChange: (value: string) => void; disabled?: boolean; choices?: string[] }) {
  return (
    <ViewRow label={field.label} help={field.note ?? 'VICIdial setting ' + field.key} bound={!!field.bind}>
      <Control field={field} value={value} onChange={onChange} disabled={disabled} choices={choices} />
    </ViewRow>
  )
}

/** Dial Status 1, 2, ... with Remove, then "Add A Dial Status to Call". Saved with the campaign (Submit). */
function DialStatuses({ value, names, onChange, disabled }: { value: string; names: Map<string, string>; onChange: (value: string) => void; disabled?: boolean }) {
  const list = parseStatuses(value)
  const [pick, setPick] = useState('')
  const free = [...names.keys()].filter((code) => !list.includes(code)).sort()
  return (
    <>
      {list.map((code, index) => (
        <ViewRow key={code} label={'Dial Status ' + (index + 1)}>
          <span className="vd-status"><b>{code}</b> - {names.get(code) ?? ''}</span>
          {!disabled && <button type="button" className="vc-link vd-remove" onClick={() => onChange(writeStatuses(list.filter((c) => c !== code)))}>Remove</button>}
        </ViewRow>
      ))}
      {list.length === 0 && <ViewRow label="Dial Statuses"><span className="vc-muted vd-inline">None: the dialer calls NEW leads only.</span></ViewRow>}
      {!disabled && (
        <ViewRow label="Add A Dial Status to Call" help="The lead statuses this campaign dials">
          <select aria-label="Add A Dial Status to Call" value={pick} onChange={(e) => setPick(e.target.value)}>
            <option value="">Choose a status</option>
            {free.map((code) => <option key={code} value={code}>{code} - {names.get(code)}</option>)}
          </select>
          <Button type="button" disabled={!pick} onClick={() => { onChange(writeStatuses([...list, pick])); setPick('') }}>Add</Button>
        </ViewRow>
      )}
    </>
  )
}

function ModifyCampaign({ base, row, rows, canEdit, go }: { base: string; row: CampaignRow; rows: CampaignRow[]; canEdit: boolean; go: (next: Record<string, string>) => void }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const initial = useMemo(() => readSettings(optionsOf(row)), [row])
  const [values, setValues] = useState(initial)
  const [name, setName] = useState(row.name)
  const [view, setView] = useState<'basic' | 'detail'>('basic')
  const [filter, setFilter] = useState('')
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
  // The workspace's dispositions: an agent's disposition becomes the lead's status, so it can be dialed again like any status.
  const dispositions = useQuery({ queryKey: ['campaign-dispositions', base], retry: false, staleTime: 60_000,
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string; fields: Record<string, unknown> }>(base.replace(/\/campaigns$/, '') + '/configuration/disposition-codes', signal) })
  // Status names: VICIdial's system statuses, the campaign's own (Statuses screen), then the dispositions agents give.
  const statusNames = useMemo(() => {
    const map = new Map<string, string>(systemStatuses.map((s) => [s.status, s.status_name]))
    const own = ((optionsOf(row) as Record<string, unknown>).vicidial_tables as Record<string, { status?: string; status_name?: string }[]> | undefined)?.statuses ?? []
    for (const s of own) if (s.status) map.set(String(s.status).toUpperCase(), String(s.status_name ?? ''))
    for (const [code, label] of BUILT_IN_DISPOSITIONS) if (!map.has(code)) map.set(code, label)
    for (const d of dispositions.data ?? []) {
      const code = statusCode(String(d.fields.code ?? ''))
      if (code && !map.has(code)) map.set(code, d.name)
    }
    return map
  }, [row, dispositions.data])
  // The search belongs to the Detail View; the Basic View always shows its whole list.
  const needle = view === 'detail' ? filter.trim().toLowerCase() : ''
  const groups = rows.filter((r) => r.parent_id === row.id)
  const parent = rows.find((r) => r.id === row.parent_id)
  const set = (key: string) => (v: string) => setValues((s) => ({ ...s, [key]: v }))
  // Lead Filter: NONE or one of the workspace's filters (Filters page), as VICIdial's select offers them.
  const filters = useQuery({ queryKey: ['filters', base], retry: false, staleTime: 60_000,
    queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(base.replace(/\/campaigns$/, '') + '/filters', signal) })
  const choicesOf = (f: ViciField) => f.key === 'lead_filter_id' && filters.data ? ['NONE', ...filters.data.map((x) => x.code)] : undefined
  const field = (f: ViciField) => <FieldRow key={f.key} field={f} value={values[f.key] ?? ''} disabled={!canEdit} onChange={set(f.key)} choices={choicesOf(f)} />
  const statuses = <DialStatuses key="#statuses" value={values.dial_statuses ?? ''} names={statusNames} disabled={!canEdit} onChange={set('dial_statuses')} />
  const matches = (f: ViciField) => !needle || f.label.toLowerCase().includes(needle) || f.key.includes(needle)

  return (
    <form className="vc-modify" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="vc-card">
        <div className="vc-card-head">
          <h2>Modify a campaign: <b>{row.code}</b>{parent && <span className="vc-sub"> · group of {parent.code}</span>}</h2>
          <div className="vc-tools">
            {view === 'detail' && <label className="vc-search"><Search size={14} /><input aria-label="Find a setting" placeholder="Find a setting…" value={filter} onChange={(e) => setFilter(e.target.value)} /></label>}
            <div className="vc-nav" role="tablist" aria-label="Campaign view">
              <button type="button" role="tab" aria-selected={view === 'basic'} className={view === 'basic' ? 'on' : ''} onClick={() => setView('basic')}>Basic View</button>
              <button type="button" role="tab" aria-selected={view === 'detail'} className={view === 'detail' ? 'on' : ''} onClick={() => setView('detail')}>Detail View</button>
            </div>
          </div>
        </div>
        <div className="vd-list">
          {!needle && <>
            <ViewRow label="Campaign ID"><b className="vd-static">{row.code}</b></ViewRow>
            <ViewRow label="Campaign Name"><input aria-label="Campaign Name" required maxLength={100} value={name} disabled={!canEdit} onChange={(e) => setName(e.target.value)} /></ViewRow>
          </>}
          {view === 'basic'
            ? BASIC_VIEW.map((key) => key === '#statuses' ? statuses : fieldByKey.get(key) ? field(fieldByKey.get(key)!) : null)
            : sections.map((section) => {
              const list = section.fields.filter((f) => !STATUS_KEYS.has(f.key) && matches(f))
              const withStatuses = !needle && section.fields.some((f) => STATUS_KEYS.has(f.key))
              if (list.length === 0 && !withStatuses) return null
              return [
                <div key={'h-' + section.name} className="vd-heading">{section.name}</div>,
                withStatuses ? statuses : null,
                ...list.map(field),
              ]
            })}
        </div>
      </div>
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
          {!save.isError && dirty && <span className="vc-sub vd-unsaved">Unsaved changes</span>}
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
