import { usePlatformRoles } from '../management/platform-roles'
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { ArrowLeft, ArrowRightLeft, ChevronDown, ChevronRight, Copy, Eye, EyeOff, Info, KeyRound, MoreHorizontal, Phone, Plus, Trash2 } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { usePaging } from '../../usePaging'
import { UserEditor, type PlatformUser } from '../../identity'
import catalog from '../../../../backend/resources/user-vicidial.json'
import { UserActivity } from './UserActivity'
import '../campaigns/campaigns.css'
import './users.css'

type Field = { key: string; label: string; type: 'choice' | 'text'; options?: string[]; max?: number; default: string; note?: string }
type Section = { name: string; fields: Field[]; min_level?: number; note?: string }
type Row = PlatformUser & { user_level?: number }
type Settings = { id: number; user_level: number; vicidial: Record<string, string>; campaign_ranks: Record<string, number> }
type Team = { id: number; name: string }
type Member = { id: number; team_id: number | null }
type Campaign = { id: number; code: string; name: string; parent_id?: number | null; archived_at?: string | null }

const sections = (catalog as { sections: Section[] }).sections
const LEVELS = ['1', '2', '3', '4', '5', '6', '7', '8']
/** The level decides what the account may do: 1 Agent, 2-3 Team Lead, 4 QA, 5 Campaign Admin, 6 Operations Admin, 7 Admin, 8 Super Admin. */
const BUILT_IN_ROLE: Record<number, string> = { 1: 'agent', 2: 'team_lead', 3: 'team_lead', 7: 'admin', 8: 'super_admin' }
/** Levels 4-6 are custom roles, found by their name. */
const NAMED_ROLE: Record<number, string> = { 4: 'qa', 5: 'campaign admin', 6: 'operations admin' }
const BUILT_IN_LEVEL: Record<string, number> = { agent: 1, team_lead: 2, admin: 7, super_admin: 8 }
const LEVEL_NAMES = ['Agent', 'Team Lead', 'Team Lead', 'QA', 'Campaign Admin', 'Operations Admin', 'Admin', 'Super Admin']
const levelRole = (level: number) => BUILT_IN_ROLE[level] ?? ''
const levelName = (level: number) => LEVEL_NAMES[level - 1] ?? 'Agent'
/** The level a custom role stands for, from its name (QA, Campaign Admin, Operations Admin); undefined for any other role. */
const customLevel = (name: string) => Number(Object.entries(NAMED_ROLE).find(([, key]) => key === name.trim().toLowerCase())?.[0]) || undefined
/** One Add button per role, in the role cards' order: each opens the Add form with that role chosen. */
const ADD_ROLES = [
  { key: 'agent', label: 'Agent', level: 1 },
  { key: 'team_lead', label: 'Team Lead', level: 2 },
  { key: 'validator', label: 'Validator', level: 1 },
  { key: 'qa', label: 'QA', level: 4 },
  { key: 'campaign_admin', label: 'Campaign Admin', level: 5 },
  { key: 'operations_admin', label: 'Operations Admin', level: 6 },
  { key: 'admin', label: 'Admin', level: 7 },
  { key: 'super_admin', label: 'Super Admin', level: 8 },
] as const
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function UsersModule() {
  const { session, orgId, notify } = useWorkspace()
  const cache = useQueryClient()
  const [params, setParams] = useSearchParams()
  const view = params.get('view') ?? ''
  const go = (next: Record<string, string>) => setParams(next, { replace: false })
  const perms = session?.permissions ?? []
  // A Campaign Admin adds and manages only the Team Leads and agents of their own campaign.
  const isCampaignAdmin = perms.includes('identity.users.manage_campaign')
  const canCreate = perms.includes('identity.users.manage') || isCampaignAdmin
  const canEdit = canCreate || perms.includes('identity.users.manage_team')
  const users = useQuery({ queryKey: ['identity', 'users-vici', session?.id], queryFn: ({ signal }) => readDirectory<Row>('/api/v1/identity/users', signal) })
  const org = orgId ? '/api/v1/organizations/' + orgId : null
  const teams = useQuery({ queryKey: ['identity', 'teams', orgId], enabled: !!org && perms.includes('organizations.read'), queryFn: ({ signal }) => readDirectory<Team>(org + '/teams', signal) })
  const members = useQuery({ queryKey: ['identity', 'members', orgId], enabled: !!org && perms.includes('organizations.read'), queryFn: ({ signal }) => readDirectory<Member>(org + '/memberships', signal) })
  const groupOf = (id: number) => { const team = members.data?.find((m) => m.id === id)?.team_id; return teams.data?.find((t) => t.id === team)?.name ?? '' }
  const rows = users.data ?? []
  const selected = rows.find((r) => String(r.id) === params.get('user'))
  const refresh = () => cache.invalidateQueries({ queryKey: ['identity'] })
  const platformRoles = usePlatformRoles(canCreate)
  // QA, Campaign Admin and Operations Admin are roles made under Roles: their Add button shows once the role exists.
  const addRoles = ADD_ROLES.filter((r) => isCampaignAdmin ? r.key === 'agent' || r.key === 'team_lead' || r.key === 'validator' : r.key === 'super_admin' ? session?.role === 'super_admin'
    : r.level >= 4 && r.level <= 6 ? (platformRoles.data ?? []).some((role) => customLevel(role.name) === r.level) : true)
  const preset = ADD_ROLES.find((r) => r.key === params.get('role')) ?? ADD_ROLES[0]
  const people = usePeople(rows)

  return (
    <section className="vc-page" aria-label="Users">
      <header className="vc-head users-head">
        <h1>Users</h1>
        <div className="users-toolbar">
          <nav className="vc-nav" aria-label="User screens">
            <button type="button" className={view === '' ? 'on' : ''} onClick={() => go({})}>Show Users</button>
            <button type="button" className={view === 'transfer' ? 'on' : ''} onClick={() => go({ view: 'transfer' })}><ArrowRightLeft aria-hidden="true" size={14} />Transfer</button>
          </nav>
          {canCreate && (
            <div className="users-add" role="group" aria-label="Add a user">
              {addRoles.map((r) => (
                <button key={r.key} type="button" className={'users-add-btn is-' + r.key} aria-pressed={view === 'add' && preset.key === r.key} onClick={() => go({ view: 'add', role: r.key })} title={'Add a new ' + r.label}>
                  {r.label}
                </button>
              ))}
            </div>
          )}
        </div>
      </header>
      {users.isPending ? <Skeleton label="Loading users" />
        : users.isError ? <ErrorState message="Users could not be loaded." retry={() => void users.refetch()} />
        : (view === 'activity' || view === 'stats' || view === 'status' || view === 'time') && selected ? <UserActivity key={selected.id} id={selected.id} name={selected.name} onBack={() => go({})} />
        : view === 'transfer' ? <UserTransfer onBack={() => go({})} />
        : <UserList rows={rows} groupOf={groupOf} canDelete={canCreate} selfId={session?.id} onDeleted={refresh} onOpen={(id, screen) => go({ view: screen, user: String(id) })} />}
      {/* Edit opens as a pop-up over the list: the same form that created the person, filled in with their details. */}
      {view === 'modify' && selected && users.isSuccess && (
        <Modal title={'Edit ' + selected.name} editor onClose={() => go({})}>
          <AddUser key={selected.id} editing={selected} preset={ADD_ROLES.find((r) => r.key === people.roleOf(selected)) ?? ADD_ROLES[0]} rows={rows} onDone={() => go({})} />
          <p className="au-more"><button type="button" className="vc-link" onClick={() => go({ view: 'more', user: String(selected.id) })}>More settings (user level, agent options, limits, ranks)</button></p>
        </Modal>
      )}
      {view === 'more' && selected && users.isSuccess && (
        <Modal title={'Settings of ' + selected.name} editor onClose={() => go({})}>
          <ModifyUser key={selected.id} user={selected} canEdit={canEdit} canLevel={perms.includes('identity.users.manage')} group={groupOf(selected.id)} onChanged={refresh} go={go} />
        </Modal>
      )}
      {view === 'add' && canCreate && (
        <Modal title={'Add a new ' + preset.label} editor onClose={() => go({})}>
          <AddUser key={preset.key} preset={preset} rows={rows} onDone={async () => { await refresh(); go({}); notify(preset.label + ' created') }} />
        </Modal>
      )}
    </section>
  )
}

type Open = (id: number, screen: 'modify' | 'activity') => void

/** The Password column: every cell is blurred until a Super Admin types the one viewing password, which unblurs all of them for a minute. */
function usePasswordViewing() {
  const [open, setOpen] = useState(false)
  const [code, setCode] = useState('')
  const [passwords, setPasswords] = useState<Record<string, string | null> | null>(null)
  const [left, setLeft] = useState(0)
  const reveal = useMutation({
    mutationFn: () => apiRequest<{ passwords: Record<string, string | null> }>('/api/v1/identity/users/passwords', { method: 'POST', body: JSON.stringify({ code }) }).then((r) => r.data.passwords),
    onSuccess: (data) => { setPasswords(data); setLeft(60); setCode(''); setOpen(false) },
  })
  useEffect(() => {
    if (!passwords) return
    if (left <= 0) { setPasswords(null); return }
    const timer = window.setTimeout(() => setLeft((value) => value - 1), 1000)
    return () => window.clearTimeout(timer)
  }, [passwords, left])
  const closeAsk = () => { setOpen(false); setCode(''); reveal.reset() }
  const hide = () => { setPasswords(null); setLeft(0) }
  const modal = open ? (
    <Modal title="Unblur passwords" onClose={closeAsk}>
      <form onSubmit={(e) => { e.preventDefault(); reveal.mutate() }} autoComplete="off">
        <p className="au-note">Type the viewing password to unblur every password in the table. Every look is written to the audit trail.</p>
        <label className="au-field"><span className="au-label">Viewing password</span>
          <input type="password" required autoFocus maxLength={72} value={code} autoComplete="off" onChange={(e) => setCode(e.target.value)} /></label>
        {reveal.isError && <p className="vc-error" role="alert">{errorText(reveal.error)}</p>}
        <div className="actions"><Button type="button" onClick={closeAsk}>Cancel</Button><Button type="submit" variant="primary" disabled={reveal.isPending || code === ''}>{reveal.isPending ? 'Checking…' : 'Unblur all'}</Button></div>
      </form>
    </Modal>
  ) : null
  return { passwords, left, hide, ask: () => setOpen(true), modal }
}

function PasswordCell({ value, unlocked }: { value: string | null | undefined; unlocked: boolean }) {
  if (!unlocked) return <span className="user-pw-blur" aria-label="Password hidden" title="Hidden: unblur from the Password column heading">{'\u2022\u2022\u2022\u2022\u2022\u2022\u2022\u2022'}</span>
  if (value === null || value === undefined) return <span className="vc-muted" title="Made before passwords were kept, or the person chose their own. Set a new one with Edit.">Not saved</span>
  return <code className="user-pw-value is-cell" title="Click to copy" onClick={() => void navigator.clipboard?.writeText(value)}>{value}</code>
}

function UserTable({ rows, all, groupOf, onOpen, canDelete, selfId, onDeleted }: { rows: Row[]; all: Row[]; groupOf: (id: number) => string; onOpen: Open; canDelete: boolean; selfId?: number; onDeleted: () => Promise<unknown> | void }) {
  const people = usePeople(all)
  const { orgId, session, notify } = useWorkspace()
  const sorted = useMemo(() => people.ordered(rows), [people, rows])
  const paging = usePaging(sorted, 10, 'users', true)
  const didOf = useUserDids()
  const cache = useQueryClient()
  // Passwords are shown to a Super Admin only, and only after the shared viewing password is typed.
  const canReveal = session?.role === 'super_admin'
  const viewing = usePasswordViewing()
  const canMove = !!session?.permissions.includes('identity.users.manage') || !!session?.permissions.includes('identity.users.manage_campaign')
  const campaignsQ = useQuery({ queryKey: ['identity', 'rank-campaigns', orgId], enabled: !!orgId, retry: false,
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  const assignQ = useQuery({ queryKey: ['identity', 'campaign-assignments', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ user_id: number; campaign_id: number }[]>('/api/v1/organizations/' + orgId + '/campaign-assignments', { signal })).data })
  const live = (campaignsQ.data ?? []).filter((c) => !c.archived_at)
  const byId = new Map(live.map((c) => [c.id, c]))
  const placement = (id: number) => {
    const ids = (assignQ.data ?? []).filter((a) => a.user_id === id).map((a) => a.campaign_id).filter((c) => byId.has(c))
    if (ids.length === 0) return ''
    return ids.map((c) => { const x = byId.get(c)!; const parent = x.parent_id ? byId.get(x.parent_id) : undefined; return parent ? parent.name + ' › ' + x.name : x.name + ' (whole campaign)' }).join(', ')
  }
  const currentTarget = (id: number) => { const ids = (assignQ.data ?? []).filter((a) => a.user_id === id).map((a) => a.campaign_id).filter((c) => byId.has(c)); const pick = ids.find((c) => byId.get(c)?.parent_id) ?? ids[0]; return pick ? String(pick) : '' }
  const move = useMutation({
    mutationFn: ({ user, campaign }: { user: number; campaign: number }) => apiRequest('/api/v1/organizations/' + orgId + '/campaign-assignments/' + user, { method: 'PUT', body: JSON.stringify({ campaign_ids: [campaign] }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['identity', 'campaign-assignments'] }); await cache.invalidateQueries({ queryKey: ['campaign-assignments'] }); notify('Moved to the new group') },
    onError: (error) => notify(errorText(error)),
  })
  const answer = useMutation({
    mutationFn: ({ user, value }: { user: number; value: 'direct' | 'ring' }) => apiRequest('/api/v1/identity/users/' + user, { method: 'PATCH', body: JSON.stringify({ inbound_answer: value }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['identity'] }); notify('Inbound call setting saved') },
    onError: (error) => notify(errorText(error)),
  })
  const parents = live.filter((c) => !c.parent_id)
  if (rows.length === 0) return <EmptyState title="No users found" />
  return (
    <>
      <div className="vc-scroll">
        <table className="vc-table">
          <thead><tr><th>User ID</th><th>Full name</th><th>Level</th><th>Current group</th><th>Team Lead</th>{canMove && <th>Inbound calls</th>}{canMove && <th>Move to group</th>}<th>Active</th><th>Email</th><th>DIDs</th>{canReveal && <th>Password {viewing.passwords
            ? <button type="button" className="user-pw-btn" onClick={viewing.hide} title="Blur the passwords again"><EyeOff size={13} aria-hidden="true" />Hide ({viewing.left}s)</button>
            : <button type="button" className="user-pw-btn" onClick={viewing.ask} title="Type the viewing password to unblur all"><KeyRound size={13} aria-hidden="true" />Unblur</button>}</th>}<th className="user-actions-col">Actions</th></tr></thead>
          <tbody>
            {paging.rows.map((r) => (
              <tr key={r.id}>
                <td className="vc-code">{r.id}</td>
                <td>{r.name}{people.isValidator(r) && <span className="user-badge is-validator">Validator</span>}</td>
                <td title={levelName(r.user_level ?? 1)}>{r.user_level ?? '—'}</td>
                <td>{placement(r.id) || groupOf(r.id) || '---ALL---'}</td>
                <td>{people.teamLeadsOf(r) || <span className="vc-muted">—</span>}</td>
                {canMove && <td>{r.role === 'agent'
                  ? <select className="user-move" aria-label={'How ' + r.name + ' gets inbound calls'} title="Direct: a call connects at once. Ring first: the agent presses Accept or Reject." value={r.inbound_answer ?? 'direct'} disabled={answer.isPending}
                    onChange={(e) => answer.mutate({ user: r.id, value: e.target.value as 'direct' | 'ring' })}>
                    <option value="direct">Direct connect</option><option value="ring">Ring first</option>
                  </select>
                  : <span className="vc-muted">—</span>}</td>}
                {canMove && <td>{r.role === 'agent'
                  ? <select className="user-move" aria-label={'Move ' + r.name + ' to group'} value={currentTarget(r.id)} disabled={move.isPending || !assignQ.data} onChange={(e) => { if (e.target.value) move.mutate({ user: r.id, campaign: Number(e.target.value) }) }}>
                    <option value="" disabled>Choose a group</option>
                    {parents.map((c) => (
                      <optgroup key={c.id} label={c.name}>
                        <option value={c.id}>{c.name} (whole campaign)</option>
                        {live.filter((g) => g.parent_id === c.id).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
                      </optgroup>
                    ))}
                  </select>
                  : <span className="vc-muted">—</span>}</td>}
                <td><span className={'vc-yn ' + (r.active ? 'y' : 'n')}>{r.active ? 'Y' : 'N'}</span></td>
                <td className="vc-statuses">{r.email}</td>
                <td className="user-dids">{(() => { const d = didOf.get(r.id); return d && (d.inbound.length > 0 || d.outbound)
                  ? <>{d.inbound.length > 0 && <span title="Inbound: customers call this number"><b>In</b> {d.inbound.join(', ')}</span>}{d.outbound && <span title="Outbound caller ID"><b>Out</b> {d.outbound}</span>}</>
                  : <span className="vc-muted">—</span> })()}</td>
                {canReveal && <td><PasswordCell unlocked={!!viewing.passwords} value={viewing.passwords?.[String(r.id)]} /></td>}
                <td className="user-actions-col"><UserActions row={r} onOpen={onOpen} canDelete={canDelete} selfId={selfId} onDeleted={onDeleted} /></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {paging.pager}
      {viewing.modal}
    </>
  )
}

/**
 * The Transfer page: every campaign and user group is a source, and its "Transfers to" cell holds the campaign or user group
 * its calls go to. A source with a destination shows it as text (Remove to change it); several sources may use the same
 * destination (Validators, say). "Add transfer" keeps named phone numbers for each source: the agents of that campaign or
 * user group see them by name in the web phone's transfer panel and transfer to one without typing the number.
 */
type TransferContact = { name: string; number: string }

/** The "Add transfer" popup: named phone numbers of one campaign or user group. Save replaces the whole list. */
function TransferNumbers({ orgId, source, title, initial, onClose }: { orgId: number; source: number; title: string; initial: TransferContact[]; onClose: () => void }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [rows, setRows] = useState<TransferContact[]>(initial.length ? initial : [{ name: '', number: '' }])
  const clean = rows.map((row) => ({ name: row.name.trim(), number: row.number.replace(/[\s().-]/g, '') })).filter((row) => row.name || row.number)
  const bad = clean.findIndex((row) => !row.name || !/^\+?[0-9]{7,20}$/.test(row.number))
  const repeated = clean.findIndex((row, i) => clean.findIndex((other) => other.number === row.number) !== i)
  const problem = bad >= 0 ? 'Give every row a name and a phone number of 7 to 20 digits.' : repeated >= 0 ? clean[repeated]!.number + ' is added twice.' : ''
  const save = useMutation({
    mutationFn: () => apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfer-contacts/' + source, { method: 'PUT', body: JSON.stringify({ contacts: clean }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['campaign-transfer-contacts'] }); notify('Transfer numbers saved'); onClose() },
  })
  const set = (index: number, field: keyof TransferContact, value: string) => setRows((list) => list.map((row, i) => i === index ? { ...row, [field]: value } : row))
  return (
    <Modal title={'Transfer numbers · ' + title} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="xf-form" onSubmit={(e) => { e.preventDefault(); if (!problem) save.mutate() }} autoComplete="off">
        <p className="au-note">Agents of {title} see these names in the transfer panel and transfer a call to one with a click.</p>
        <div className="xf-rows">
          <span className="au-label">Name</span><span className="au-label">Number</span><span />
          {rows.map((row, i) => (
            <div className="xf-row" key={i}>
              <input aria-label={'Name ' + (i + 1)} placeholder="Name" maxLength={60} value={row.name} onChange={(e) => set(i, 'name', e.target.value)} />
              <input aria-label={'Number ' + (i + 1)} placeholder="Phone number" inputMode="tel" maxLength={28} value={row.number} onChange={(e) => set(i, 'number', e.target.value.replace(/[^0-9+\s().-]/g, ''))} />
              <button type="button" className="xf-row-remove" aria-label={'Remove row ' + (i + 1)} title="Remove" onClick={() => setRows((list) => list.length === 1 ? [{ name: '', number: '' }] : list.filter((_, j) => j !== i))}><Trash2 aria-hidden="true" size={14} /></button>
            </div>
          ))}
        </div>
        <button type="button" className="xf-add" disabled={rows.length >= 50} onClick={() => setRows((list) => [...list, { name: '', number: '' }])}><Plus aria-hidden="true" size={14} />Add another number</button>
        {(problem || save.isError) && <p className="vc-error" role="alert">{problem || errorText(save.error)}</p>}
        <div className="actions"><Button type="button" onClick={onClose} disabled={save.isPending}>Cancel</Button><Button type="submit" variant="primary" disabled={save.isPending || !!problem}>{save.isPending ? 'Saving…' : 'Save'}</Button></div>
      </form>
    </Modal>
  )
}

function UserTransfer({ onBack }: { onBack: () => void }) {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const canMove = !!session?.permissions.includes('identity.users.manage') || !!session?.permissions.includes('identity.users.manage_campaign')
  const campaignsQ = useQuery({ queryKey: ['identity', 'rank-campaigns', orgId], enabled: !!orgId, retry: false,
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  const routesQ = useQuery({ queryKey: ['campaign-transfers', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ source_campaign_id: number; target_campaign_id: number }[]>('/api/v1/organizations/' + orgId + '/campaign-transfers', { signal })).data })
  const live = (campaignsQ.data ?? []).filter((c) => !c.archived_at)
  const byId = new Map(live.map((c) => [c.id, c]))
  const label = (c: Campaign) => { const parent = c.parent_id ? byId.get(c.parent_id) : undefined; return parent ? parent.name + ' › ' + c.name : c.name + ' (whole campaign)' }
  const ordered = live.filter((c) => !c.parent_id).flatMap((c) => [c, ...live.filter((g) => g.parent_id === c.id)])
  const routes = routesQ.data ?? []
  const contactsQ = useQuery({ queryKey: ['campaign-transfer-contacts', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ campaign_id: number; name: string; number: string }[]>('/api/v1/organizations/' + orgId + '/campaign-transfer-contacts', { signal })).data })
  const contactsOf = (source: number) => (contactsQ.data ?? []).filter((row) => row.campaign_id === source).map(({ name, number }) => ({ name, number }))
  const [numbersFor, setNumbersFor] = useState<Campaign | null>(null)
  const targetOf = (source: number) => routes.find((r) => r.source_campaign_id === source)?.target_campaign_id
  const save = useMutation({
    mutationFn: ({ source, target }: { source: number; target: number | null }) => target === null
      ? apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfers/' + source, { method: 'DELETE' })
      : apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfers/' + source, { method: 'PUT', body: JSON.stringify({ target_campaign_id: target }) }),
    onSuccess: async (_data, v) => { await cache.invalidateQueries({ queryKey: ['campaign-transfers'] }); notify(v.target === null ? 'Transfer removed' : 'Transfer saved') },
    onError: async (error) => { await cache.invalidateQueries({ queryKey: ['campaign-transfers'] }); notify(errorText(error)) },
  })
  return (
    <div className="vc-modify ua-page">
      <div className="vc-card">
        <div className="vc-card-head ua-head">
          <div className="ua-title">
            <button type="button" className="ua-back" onClick={onBack} aria-label="Back to users" title="Back to users"><ArrowLeft aria-hidden="true" size={16} /></button>
            <h2>Transfer</h2>
          </div>
        </div>
        {!canMove ? <EmptyState title="Transfer is not available" />
          : campaignsQ.isPending || routesQ.isPending ? <Skeleton label="Loading campaigns" />
          : campaignsQ.isError || routesQ.isError ? <ErrorState message="Transfers could not be loaded." retry={() => { void campaignsQ.refetch(); void routesQ.refetch() }} />
          : ordered.length === 0 ? <EmptyState title="No campaigns yet" />
          : (
            <div className="vc-scroll">
              <table className="vc-table xf-table">
                <thead><tr><th>Source campaign</th><th>Type</th><th>Transfers to</th><th>Add transfer</th></tr></thead>
                <tbody>
                  {ordered.map((c) => {
                    const target = targetOf(c.id)
                    const to = target ? byId.get(target) : undefined
                    return (
                      <tr key={c.id}>
                        <td className={c.parent_id ? 'xf-group' : undefined}><b>{c.name}</b></td>
                        <td>{c.parent_id ? 'User group' : 'Campaign'}</td>
                        <td>
                          {to ? (
                            <span className="xf-set"><b>{label(to)}</b><button type="button" className="xf-remove" disabled={save.isPending} onClick={() => save.mutate({ source: c.id, target: null })}>Remove</button></span>
                          ) : (
                            <select className="user-move" aria-label={'Where ' + c.name + ' transfers to (None: nobody is offered)'} value="" disabled={save.isPending} onChange={(e) => { if (e.target.value) save.mutate({ source: c.id, target: Number(e.target.value) }) }}>
                              <option value="">None</option>
                              {ordered.filter((d) => d.id !== c.id).map((d) => <option key={d.id} value={d.id}>{label(d)}</option>)}
                            </select>
                          )}
                        </td>
                        <td>
                          {(() => {
                            const count = contactsOf(c.id).length
                            return (
                              <button type="button" className={'xf-numbers' + (count ? ' has' : '')} disabled={contactsQ.isPending || contactsQ.isError} onClick={() => setNumbersFor(c)}
                                aria-label={'Transfer numbers of ' + c.name}>
                                {count ? <Phone aria-hidden="true" size={13} /> : <Plus aria-hidden="true" size={13} />}{count ? count + (count === 1 ? ' number' : ' numbers') : 'Add transfer'}
                              </button>
                            )
                          })()}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
      </div>
      {numbersFor && orgId && (
        <TransferNumbers orgId={orgId} source={numbersFor.id} title={numbersFor.parent_id ? (byId.get(numbersFor.parent_id)?.name ?? '') + ' › ' + numbersFor.name : numbersFor.name}
          initial={contactsOf(numbersFor.id)} onClose={() => setNumbersFor(null)} />
      )}
    </div>
  )
}

/** The (i) beside a menu entry; hover it to read what the entry does. */
function MenuInfo({ text }: { text: string }) {
  return <span className="user-menu-info" title={text} aria-label={text} role="img"><Info aria-hidden="true" /></span>
}

/** One Actions button per row; its menu holds Edit, Stats, Status, Time sheet and Delete. A Super Admin can never be deleted. */
function UserActions({ row, onOpen, canDelete, selfId, onDeleted }: { row: Row; onOpen: Open; canDelete: boolean; selfId?: number; onDeleted: () => Promise<unknown> | void }) {
  const viewer = useWorkspace().session
  const { notify } = useWorkspace()
  const [at, setAt] = useState<{ top: number; right: number } | null>(null)
  const [confirm, setConfirm] = useState(false)
  const button = useRef<HTMLButtonElement>(null)
  const locked = row.role === 'super_admin'
  const mayDelete = canDelete && !locked && row.id !== selfId
  const remove = useMutation({
    mutationFn: () => apiRequest('/api/v1/identity/users/' + row.id + '/account', { method: 'DELETE' }),
    onSuccess: async () => { setConfirm(false); await onDeleted(); notify('User deleted') },
  })
  useEffect(() => {
    if (!at) return
    const close = () => setAt(null)
    const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') { close(); button.current?.focus() } }
    const away = (event: MouseEvent) => { if (!(event.target as Element).closest('.user-menu, .user-actions-btn')) close() }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', escape)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', escape); window.removeEventListener('scroll', close, true); window.removeEventListener('resize', close) }
  }, [at])
  const pick = (screen: Parameters<Open>[1]) => { setAt(null); onOpen(row.id, screen) }
  return (
    <>
      <button ref={button} type="button" className="user-actions-btn" aria-haspopup="menu" aria-expanded={!!at} aria-label={'Actions for ' + row.name}
        onClick={() => { const r = button.current?.getBoundingClientRect(); setAt(at || !r ? null : { top: r.bottom + 4, right: window.innerWidth - r.right }) }}>
        <MoreHorizontal aria-hidden="true" /><span>Actions</span>
      </button>
      {at && (
        <div className="user-menu" role="menu" style={{ top: at.top, right: at.right }}>
          {(row.role !== 'super_admin' || viewer?.role === 'super_admin') && <button type="button" role="menuitem" onClick={() => pick('modify')}>Edit<MenuInfo text="Change the name, user level, campaign ranks and the other settings of this user." /></button>}
          <button type="button" role="menuitem" onClick={() => pick('activity')}>Activity<MenuInfo text="Status, time sheet, total logins and logouts, talk time and calls for a date range, with CSV export." /></button>
          {canDelete && (
            <button type="button" role="menuitem" className="danger" disabled={!mayDelete} onClick={() => { setAt(null); setConfirm(true) }}
              title={locked ? 'Super Admin accounts are locked and cannot be deleted' : row.id === selfId ? 'You cannot delete your own account' : undefined}>
              {locked ? 'Delete (locked)' : 'Delete'}<MenuInfo text={locked ? 'Super Admin accounts are locked and can never be deleted.' : 'Removes the user: access, campaign assignments and workspace membership are released. Call history stays. You are asked to confirm first.'} />
            </button>
          )}
        </div>
      )}
      {confirm && (
        <Modal title="Delete user?" onClose={() => { if (!remove.isPending) setConfirm(false) }}>
          <p>Delete <strong>{row.name}</strong> ({row.email})? They lose access, their campaign assignments and workspace membership. Their call history stays.</p>
          {remove.isError && <p className="vc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="vc-actions">
            <Button type="button" onClick={() => setConfirm(false)} disabled={remove.isPending}>Cancel</Button>
            <Button type="button" variant="danger" onClick={() => remove.mutate()} disabled={remove.isPending}>{remove.isPending ? 'Deleting…' : 'Delete user'}</Button>
          </div>
        </Modal>
      )}
    </>
  )
}

/** The role a level stands for, as the role cards group users (levels 2 and 3 are both Team Lead). */
const ROLE_CARDS = [
  { key: 'super_admin', label: 'Super Admin', levels: [8] },
  { key: 'admin', label: 'Admin', levels: [7] },
  { key: 'operations_admin', label: 'Operations Admin', levels: [6] },
  { key: 'campaign_admin', label: 'Campaign Admin', levels: [5] },
  { key: 'qa', label: 'QA', levels: [4] },
  { key: 'team_lead', label: 'Team Lead', levels: [2, 3] },
  { key: 'validator', label: 'Validator', levels: [] },
  { key: 'agent', label: 'Agent', levels: [1] },
] as const
type RoleKey = (typeof ROLE_CARDS)[number]['key']
const roleOfLevel = (level: number | undefined): RoleKey => ROLE_CARDS.find((card) => (card.levels as readonly number[]).includes(level ?? 1))?.key ?? 'agent'

/** Where each person works, who their Team Leads are, and who is a validator (an agent of a Validators user group). */
function usePeople(rows: Row[]) {
  const { orgId } = useWorkspace()
  const campaignsQ = useQuery({ queryKey: ['identity', 'rank-campaigns', orgId], enabled: !!orgId, retry: false,
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  const assignQ = useQuery({ queryKey: ['identity', 'campaign-assignments', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ user_id: number; campaign_id: number }[]>('/api/v1/organizations/' + orgId + '/campaign-assignments', { signal })).data })
  return useMemo(() => {
    const byId = new Map((campaignsQ.data ?? []).filter((c) => !c.archived_at).map((c) => [c.id, c]))
    const of = (user: number) => (assignQ.data ?? []).filter((a) => a.user_id === user && byId.has(a.campaign_id)).map((a) => byId.get(a.campaign_id)!)
    const isValidator = (r: Row) => roleOfLevel(r.user_level) === 'agent' && of(r.id).some((c) => !!c.parent_id && /validator/i.test(c.name))
    const roleOf = (r: Row): RoleKey => isValidator(r) ? 'validator' : roleOfLevel(r.user_level)
    const leads = rows.filter((r) => r.active && roleOfLevel(r.user_level) === 'team_lead')
    /** The Team Leads who see this person: those given the person's user group, or the whole campaign it sits in. */
    const teamLeadsOf = (r: Row): string => {
      const mine = of(r.id)
      if (mine.length === 0) return ''
      const names = leads.filter((lead) => of(lead.id).some((c) => mine.some((m) => m.id === c.id || (!c.parent_id && m.parent_id === c.id)))).map((lead) => lead.name)
      return names.join(', ')
    }
    /** Super Admin, Admin, Operations Admin, Campaign Admin and QA first; then everyone else campaign by campaign (team leads, validators, agents), then by group and name. */
    const TOP: Record<number, number> = { 8: 0, 7: 1, 6: 2, 5: 3, 4: 4 }
    const SEAT: Record<string, number> = { team_lead: 0, validator: 1, agent: 2 }
    const key = (r: Row) => {
      const top = TOP[r.user_level ?? 1]
      if (top !== undefined) return [top, '', 0, '', r.name.toLowerCase()] as const
      const mine = of(r.id)
      const home = mine.find((c) => c.parent_id) ?? mine[0]
      const parent = home ? (home.parent_id ? byId.get(home.parent_id) ?? home : home) : undefined
      return [5, parent ? parent.name.toLowerCase() : '\uffff', SEAT[roleOf(r)] ?? 3, home?.parent_id ? home.name.toLowerCase() : '', r.name.toLowerCase()] as const
    }
    const ordered = (list: Row[]) => [...list].sort((a, b) => {
      const x = key(a), y = key(b)
      return x[0] - y[0] || x[1].localeCompare(y[1]) || x[2] - y[2] || x[3].localeCompare(y[3]) || x[4].localeCompare(y[4]) || a.id - b.id
    })
    return { roleOf, isValidator, teamLeadsOf, ordered }
  }, [campaignsQ.data, assignQ.data, rows])
}

type UserDid = { user_id: number; extension: string; inbound: string[]; outbound: string | null }
/** The numbers of every person (shared by the table column and the search box; one request for both). */
function useUserDids() {
  const { orgId } = useWorkspace()
  const query = useQuery({ queryKey: ['identity', 'user-dids', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<UserDid[]>('/api/v1/organizations/' + orgId + '/user-dids', { signal })).data })
  return new Map((query.data ?? []).map((d) => [d.user_id, d]))
}

function UserList({ rows, groupOf, onOpen, canDelete, selfId, onDeleted }: { rows: Row[]; groupOf: (id: number) => string; onOpen: Open; canDelete: boolean; selfId?: number; onDeleted: () => Promise<unknown> | void }) {
  const [all, setAll] = useState(false)
  const [role, setRole] = useState<RoleKey | ''>('')
  const [query, setQuery] = useState('')
  const needle = query.trim().toLowerCase()
  const dids = useUserDids()
  // A typed number matches any digits of a DID (so the last four digits work), in any spelling: +1 760 957 9605, 7609579605, (760) 957-9605.
  const digits = needle.replace(/\D/g, '')
  const didMatch = (r: Row) => { const d = dids.get(r.id); return digits.length >= 3 && !!d && [...d.inbound, d.outbound ?? ''].some((n) => n.replace(/\D/g, '').includes(digits)) }
  const matches = (r: Row) => !needle || String(r.id) === needle || r.name.toLowerCase().includes(needle) || r.email.toLowerCase().includes(needle) || groupOf(r.id).toLowerCase().includes(needle) || didMatch(r)
  const listed = rows.filter((r) => (all || r.active) && matches(r))
  const people = usePeople(rows)
  const counts: Partial<Record<RoleKey, number>> = {}
  for (const r of listed) { const key = people.roleOf(r); counts[key] = (counts[key] ?? 0) + 1 }
  const cards = ROLE_CARDS.filter((card) => (counts[card.key] ?? 0) > 0 || card.key === role)
  const shown = role ? listed.filter((r) => people.roleOf(r) === role) : listed
  const title = role ? ROLE_CARDS.find((card) => card.key === role)?.label : null
  return (
    <div className="vc-card">
      <div className="vc-card-head"><h2>User listings{title ? ' · ' + title : ''}</h2>
        <div className="user-list-tools">
          <input type="search" className="user-search" aria-label="Search users" placeholder="Search by name, email, ID, group or DID" value={query} onChange={(e) => setQuery(e.target.value)} />
          <label className="vc-check"><input type="checkbox" checked={all} onChange={(e) => setAll(e.target.checked)} />show all users (including inactive)</label>
        </div></div>
      <div className="user-roles" role="group" aria-label="Show users by role">
        <button type="button" className="user-role is-all" aria-pressed={role === ''} onClick={() => setRole('')}>
          <b>{listed.length}</b><span>All users</span>
        </button>
        {cards.map((card) => (
          <button key={card.key} type="button" className={'user-role is-' + card.key} aria-pressed={role === card.key} onClick={() => setRole(role === card.key ? '' : card.key)}>
            <b>{counts[card.key] ?? 0}</b><span>{card.label}</span>
          </button>
        ))}
      </div>
      <UserTable rows={shown} all={rows} groupOf={groupOf} onOpen={onOpen} canDelete={canDelete} selfId={selfId} onDeleted={onDeleted} />
    </div>
  )
}

function useCreateUser(onDone: (id: number) => void) {
  const { orgId } = useWorkspace()
  return useMutation({
    mutationFn: async ({ name, email, password, level, team, settings, campaigns, inboundDid, outboundDid, extensionNumber, teamLeadId, customRole, sendLevel }: { teamLeadId?: number; customRole?: string; sendLevel?: boolean; name: string; email: string; password: string; level: number; team?: string; settings?: Omit<Settings, 'id' | 'user_level'>; campaigns?: number[]; inboundDid?: string; outboundDid?: string; extensionNumber?: string }) => {
      // A custom role (Campaign Admin, QA, ...) is chosen by name; otherwise the User Level decides.
      const role = customRole || levelRole(level)
      if (!role) throw new Error('The ' + levelName(level) + ' role does not exist yet. Create it under Roles first.')
      const created = (await apiRequest<{ id: number }>('/api/v1/identity/users', { method: 'POST', body: JSON.stringify({
        name, email, password, role, ...(orgId && (role === 'agent' || role === 'team_lead' || customRole) ? { organization_id: orgId } : {}), ...(role === 'agent' && team ? { team_id: Number(team) } : {}), ...(role === 'agent' && teamLeadId ? { team_lead_id: teamLeadId } : {}), ...(orgId && (role === 'agent' || role === 'team_lead') ? { ...(inboundDid ? { inbound_did: inboundDid } : {}), ...(outboundDid ? { outbound_did: outboundDid } : {}), ...(extensionNumber ? { extension_number: extensionNumber } : {}) } : {}) }) })).data
      // An Admin joins the current workspace as a manager after the account exists.
      if (orgId && role === 'admin') {
        await apiRequest('/api/v1/organizations/' + orgId + '/memberships', { method: 'POST', body: JSON.stringify({ user_id: created.id, role: 'manager' }) })
      }
      const { user_level: _ignored, ...vicidial } = settings?.vicidial ?? {}
      await apiRequest('/api/v1/identity/users/' + created.id + '/settings', { method: 'PUT', body: JSON.stringify({ ...(sendLevel === false ? {} : { user_level: level }),
        ...(settings ? { vicidial, campaign_ranks: settings.campaign_ranks } : {}) }) })
      if (orgId && campaigns?.length && role !== 'super_admin') {
        await apiRequest('/api/v1/organizations/' + orgId + '/campaign-assignments/' + created.id, { method: 'PUT', body: JSON.stringify({ campaign_ids: campaigns }) })
      }
      return created.id
    },
    onSuccess: (id) => onDone(id),
  })
}

const EMAIL_DOMAIN = '@goconnectivo.com'

/** One labelled field of the Add form; the (i) icon next to the label explains it on hover or focus. */
function Field({ label, hint, wide, children }: { label: string; hint?: string; wide?: boolean; children: ReactNode }) {
  return (
    <label className={'au-field' + (wide ? ' wide' : '')}>
      <span className="au-label">{label}{hint && <span className="au-hint" tabIndex={0} role="img" aria-label={hint} data-hint={hint}><Info aria-hidden="true" /></span>}</span>
      {children}
    </label>
  )
}

function PasswordInput({ value, onChange, placeholder = 'Minimum 8 characters', ...rest }: { value: string; onChange: (value: string) => void; required?: boolean; minLength?: number; maxLength?: number; placeholder?: string }) {
  const [shown, setShown] = useState(false)
  return (
    <span className="au-password">
      <input {...rest} type={shown ? 'text' : 'password'} value={value} autoComplete="new-password" placeholder={placeholder} onChange={(e) => onChange(e.target.value)} />
      <button type="button" className="au-eye" aria-label={shown ? 'Hide password' : 'Show password'} aria-pressed={shown} title={shown ? 'Hide password' : 'Show password'} onClick={() => setShown(!shown)}>
        {shown ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}
      </button>
    </span>
  )
}

/** A dropdown with a tick box per user group: none ticked covers the whole campaign. */
function GroupPicker({ groups, chosen, onChange, campaign, who }: { groups: Campaign[]; chosen: number[]; onChange: (ids: number[]) => void; campaign: boolean; who: string }) {
  const [open, setOpen] = useState(false)
  const disabled = !campaign || groups.length === 0
  const names = groups.filter((g) => chosen.includes(g.id)).map((g) => g.name)
  const text = !campaign ? 'Choose a campaign first' : groups.length === 0 ? 'No groups: ' + who + ' covers the whole campaign' : names.length ? names.join(', ') : 'Whole campaign (no group)'
  return (
    <div className="au-multi">
      <button type="button" className="au-multi-btn" disabled={disabled} aria-expanded={open && !disabled} aria-haspopup="listbox" onClick={() => setOpen(!open)}>
        <span>{text}</span><ChevronDown aria-hidden="true" size={14} />
      </button>
      {open && !disabled && (
        <div className="au-multi-list" role="listbox" aria-multiselectable="true">
          {groups.map((c) => (
            <label key={c.id} className="au-check"><input type="checkbox" checked={chosen.includes(c.id)} onChange={(e) => onChange(e.target.checked ? [...chosen, c.id] : chosen.filter((id) => id !== c.id))} />{c.name}</label>
          ))}
        </div>
      )}
    </div>
  )
}

/** The form that creates a person; with `editing` it is the same form filled in with that person, and saving changes them instead. */
function AddUser({ rows, onDone, preset, editing }: { rows: Row[]; onDone: (id: number) => void; preset: (typeof ADD_ROLES)[number]; editing?: Row }) {
  const [email, setEmail] = useState(editing?.email ?? '')
  const [password, setPassword] = useState('')
  const [name, setName] = useState(editing?.name ?? '')
  const [level, setLevel] = useState(String(editing?.user_level ?? preset.level))
  const [campaign, setCampaign] = useState('')
  const [group, setGroup] = useState('')
  const [leadGroups, setLeadGroups] = useState<number[]>([])
  const [teamLead, setTeamLead] = useState('')
  const [inboundDid, setInboundDid] = useState('')
  const [outboundDid, setOutboundDid] = useState('')
  const [extension, setExtension] = useState('')
  const myDids = useUserDids().get(editing?.id ?? 0)
  // Editing: the person's own numbers are filled in once, as digits; only a changed box is sent.
  const [didsLoaded, setDidsLoaded] = useState<{ inbound: string; outbound: string } | null>(null)
  useEffect(() => {
    if (!editing || !myDids || didsLoaded) return
    const first = { inbound: (myDids.inbound[0] ?? '').replace(/\D/g, ''), outbound: (myDids.outbound ?? '').replace(/\D/g, '') }
    setDidsLoaded(first); setInboundDid(first.inbound); setOutboundDid(first.outbound)
  }, [editing, myDids, didsLoaded])
  const [extensionTouched, setExtensionTouched] = useState(false)
  const [customRole, setCustomRole] = useState(editing?.role.startsWith('custom:') ? editing.role : '')
  const customRoles = usePlatformRoles()
  const { orgId, session } = useWorkspace()
  const campaigns = useQuery({ queryKey: ['identity', 'rank-campaigns', orgId], enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  // Numbers nobody uses yet: not an extension's caller ID, not routed anywhere, not added to a campaign.
  const freeDids = useQuery({ queryKey: ['unassigned-dids', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ number: string; display: string; label: string }[]>('/api/v1/organizations/' + orgId + '/unassigned-dids', { signal })).data })
  // The next free extension number is offered in the box; typing another one replaces it.
  const nextExtension = useQuery({ queryKey: ['next-extension', orgId], enabled: !!orgId && !editing, retry: false, staleTime: 0, gcTime: 0,
    queryFn: async ({ signal }) => (await apiRequest<{ number: string }>('/api/v1/organizations/' + orgId + '/next-extension', { signal })).data.number })
  useEffect(() => { if (nextExtension.data && !extensionTouched) setExtension(nextExtension.data) }, [nextExtension.data, extensionTouched])
  const assignments = useQuery({ queryKey: ['identity', 'campaign-assignments', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ user_id: number; campaign_id: number }[]>('/api/v1/organizations/' + orgId + '/campaign-assignments', { signal })).data })
  const create = useCreateUser(onDone)
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  // The extension this person has now (shown, not changed here).
  const lines = useQuery({ queryKey: ['identity', 'edit-extension', orgId, editing?.id], enabled: !!orgId && !!editing, retry: false,
    queryFn: ({ signal }) => readDirectory<{ name: string; fields: Record<string, unknown> }>('/api/v1/organizations/' + orgId + '/configuration/extension-profiles', signal) })
  const ownLine = (lines.data ?? []).find((l) => Number(l.fields?.assigned_user_id) === editing?.id)
  // Where the person works now: the campaign, the group and the Team Lead who shares it.
  const filled = useRef(false)
  const mine = (assignments.data ?? []).filter((a) => a.user_id === editing?.id).map((a) => a.campaign_id)
  useEffect(() => {
    if (!editing || filled.current || !assignments.data || !campaigns.data) return
    filled.current = true
    const all = (campaigns.data ?? []).filter((c) => !c.archived_at)
    const child = all.filter((c) => mine.includes(c.id) && !!c.parent_id)
    const whole = all.find((c) => mine.includes(c.id) && !c.parent_id)
    const top = child[0]?.parent_id ?? whole?.id
    if (top) setCampaign(String(top))
    if (!child.length) return
    setLeadGroups(child.map((c) => c.id)); setGroup(String(child[0]!.id))
    const lead = rows.find((r) => r.active && roleOfLevel(r.user_level) === 'team_lead' && (assignments.data ?? []).some((a) => a.user_id === r.id && (child.some((c) => c.id === a.campaign_id) || a.campaign_id === top)))
    if (lead) setTeamLead(String(lead.id))
  }, [assignments.data, campaigns.data]) // eslint-disable-line react-hooks/exhaustive-deps
  const edit = useMutation({
    mutationFn: async (input: { targets: number[] | null }) => {
      const changes: Record<string, string> = {}
      if (name.trim() !== editing!.name) changes.name = name.trim()
      if (email.trim() !== editing!.email) changes.email = email.trim()
      if (password) changes.password = password
      if (Object.keys(changes).length) await apiRequest('/api/v1/identity/users/' + editing!.id, { method: 'PATCH', body: JSON.stringify(changes) })
      const numbers: Record<string, string> = {}
      if (didsLoaded && works && !isLead) {
        if (inboundDid.replace(/\D/g, '') !== didsLoaded.inbound) numbers.inbound_did = inboundDid.replace(/\D/g, '')
        if (outboundDid.replace(/\D/g, '') !== didsLoaded.outbound) numbers.outbound_did = outboundDid.replace(/\D/g, '')
      }
      if (orgId && Object.keys(numbers).length) await apiRequest('/api/v1/organizations/' + orgId + '/user-dids/' + editing!.id, { method: 'PUT', body: JSON.stringify(numbers) })
      if (input.targets && orgId) await apiRequest('/api/v1/organizations/' + orgId + '/campaign-assignments/' + editing!.id, { method: 'PUT', body: JSON.stringify({ campaign_ids: input.targets }) })
    },
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['identity'] }); await cache.invalidateQueries({ queryKey: ['unassigned-dids'] }); await cache.invalidateQueries({ queryKey: ['campaign-assignments'] }); notify('Saved ' + name.trim()); onDone(editing!.id) },
  })
  const busy = create.isPending || edit.isPending
  const roleName = (code: string) => customRoles.data?.find((r) => r.role === code)?.name ?? ''
  const ownLevel = customRole ? customLevel(roleName(customRole)) : Number(level)   // undefined: a role made by hand, which has no level of its own
  const works = !customRole && (levelRole(Number(level)) === 'agent' || levelRole(Number(level)) === 'team_lead')
  const roleForLevel = (value: number) => levelRole(value) ? '' : (customRoles.data ?? []).find((r) => customLevel(r.name) === value)?.role ?? ''
  // A QA, Campaign Admin or Operations Admin button: pick that role as soon as the roles are loaded.
  useEffect(() => { if (!customRole && !levelRole(Number(level))) setCustomRole(roleForLevel(Number(level))) }, [customRoles.data]) // eslint-disable-line react-hooks/exhaustive-deps
  const allCampaigns = (campaigns.data ?? []).filter((c) => !c.archived_at)
  const topCampaigns = allCampaigns.filter((c) => !c.parent_id)
  // A validator is an agent of the campaign's Validators user group: no leads are dialed to them, they only take transferred calls.
  const isValidator = preset.key === 'validator'
  const groups = allCampaigns.filter((c) => !!campaign && c.parent_id === Number(campaign) && (!isValidator || /validator/i.test(c.name)))
  const teamLeads = rows.filter((r) => r.active && roleOfLevel(r.user_level) === 'team_lead')
  const isLead = !customRole && levelRole(Number(level)) === 'team_lead'
  // QA is limited to the campaign, or to some of its user groups, chosen here.
  const isQa = !!customRole && ownLevel === 4
  // A Campaign Admin belongs to one whole campaign (not to its user groups), chosen here.
  const isCampaignAdmin = !!customRole && ownLevel === 5
  const picksGroups = isLead || isQa
  const groupHint = isQa ? 'QA sees only the agents, call history, recordings and dispositions of the groups ticked here. Tick none to cover the whole campaign.' : 'The Team Lead sees only the agents, calls and live status of the groups ticked here. Tick none to cover the whole campaign.'
  const pickCampaign = (value: string) => { setCampaign(value); setGroup(''); setLeadGroups([]) }
  // Choosing a Team Lead puts the agent in that lead's campaign and user group, which is what lets the lead see the agent.
  const pickTeamLead = (value: string) => {
    setTeamLead(value)
    const ids = (assignments.data ?? []).filter((a) => String(a.user_id) === value).map((a) => a.campaign_id)
    const child = allCampaigns.find((c) => ids.includes(c.id) && !!c.parent_id)
    const whole = allCampaigns.find((c) => ids.includes(c.id) && !c.parent_id)
    if (child) { setCampaign(String(child.parent_id)); setGroup(isValidator ? '' : String(child.id)) }  // a validator keeps its own Validators group else if (whole) { setCampaign(String(whole.id)); setGroup('') }
  }
  const submit = (event: FormEvent) => {
    event.preventDefault()
    // A Team Lead handles one or more groups of the campaign (none ticked: the whole campaign); an agent sits in one group.
    const targets = picksGroups ? (leadGroups.length ? leadGroups : campaign ? [Number(campaign)] : []) : (group || campaign) ? [Number(group || campaign)] : []
    if (editing) {
      const wanted = (works || isQa || isCampaignAdmin) && targets.length ? targets : null
      edit.mutate({ targets: wanted && JSON.stringify([...wanted].sort()) !== JSON.stringify([...mine].sort()) ? wanted : null })
      return
    }
    create.mutate({ name: name.trim(), email: email.trim(), password, level: Number(level), ...(works && !isLead && teamLead ? { teamLeadId: Number(teamLead) } : {}), ...(customRole ? { customRole, sendLevel: ownLevel !== undefined } : {}),
      ...((works || isQa || isCampaignAdmin) && targets.length ? { campaigns: targets } : {}), ...(works && !isLead && inboundDid.trim() ? { inboundDid: inboundDid.replace(/\D/g, '') } : {}),
      ...(works && !isLead && outboundDid.trim() ? { outboundDid: outboundDid.replace(/\D/g, '') } : {}), ...(works && extension.trim() ? { extensionNumber: extension.trim() } : {}) })
  }
  return (
    <form className="au-form" onSubmit={submit} autoComplete="off">
      <section className="au-section" aria-label="Account">
        <h3>Account</h3>
        <div className="au-grid">
          <Field label="Full name" wide><input required maxLength={100} value={name} placeholder="e.g. Ayesha Khan" autoComplete="off" onChange={(e) => setName(e.target.value)} /></Field>
          <Field label="Sign-in email" hint={'The address this person signs in with. It must end with ' + EMAIL_DOMAIN + '.'}>
            <input type="email" required maxLength={254} value={email} placeholder={'name' + EMAIL_DOMAIN} autoComplete="off" pattern={'[^@\\s]+' + EMAIL_DOMAIN.replace('.', '\\.')} title={'Use an address that ends with ' + EMAIL_DOMAIN}
              onChange={(e) => setEmail(e.target.value.trim().toLowerCase())} />
          </Field>
          <Field label="Password" hint={editing ? 'Type a new password only to change it. Changing it signs the person out everywhere.' : 'At least 8 characters. Share it with the user; they can change it after signing in.'}>
            <PasswordInput required={!editing} minLength={8} maxLength={72} value={password} onChange={setPassword} placeholder={editing ? 'Leave empty to keep it' : undefined} />
          </Field>
        </div>
        {customRole && ownLevel === undefined && <p className="au-note">This role decides what the account may do; it has no level number.</p>}
        {!customRole && !levelRole(Number(level)) && <p className="au-note warn">The {levelName(Number(level))} role does not exist yet. Create it under Roles first.</p>}
      </section>
      {(works || isQa || isCampaignAdmin) && (
        <section className="au-section" aria-label="Campaign">
          <h3>Campaign</h3>
          <div className="au-grid">
            {!customRole && levelRole(Number(level)) === 'agent' && (
              <Field label="Team Lead" hint="Picking a Team Lead puts the agent in that lead's campaign and user group, so the lead can see them.">
                <select value={teamLead} required={teamLeads.length > 0 && !editing} onChange={(e) => pickTeamLead(e.target.value)}><option value="">{teamLeads.length ? 'Choose a Team Lead' : 'No Team Lead yet'}</option>{teamLeads.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}</select>
              </Field>
            )}
            <Field label="Campaign" hint={isCampaignAdmin ? 'The Campaign Admin runs this campaign only: its Team Leads, agents, user groups, calls and live monitoring. Nothing outside it is shown.' : undefined}>
              <select value={campaign} required onChange={(e) => pickCampaign(e.target.value)}><option value="">None</option>{topCampaigns.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
            </Field>
            {picksGroups && (
              <div className="au-field wide">
                <span className="au-label">User groups to handle<span className="au-hint" tabIndex={0} role="img" aria-label={groupHint} data-hint={groupHint}><Info aria-hidden="true" /></span></span>
                <GroupPicker groups={groups} chosen={leadGroups} onChange={setLeadGroups} campaign={!!campaign} who={isQa ? 'QA' : 'the Team Lead'} />
              </div>
            )}
            {!picksGroups && !isCampaignAdmin && (
              <Field label="User group" hint={isValidator ? 'The Validators group of the campaign. A validator gets no leads from the list and only takes calls that agents transfer to them.' : 'User groups are made inside a campaign. Leave it on the whole campaign to give no group.'}>
                <select value={group} disabled={!campaign} required={isValidator} onChange={(e) => setGroup(e.target.value)}>
                  <option value="">{!campaign ? 'Choose a campaign first' : isValidator ? (groups.length ? 'Choose the Validators group' : 'This campaign has no Validators group') : groups.length ? 'Whole campaign (no group)' : 'No groups in this campaign'}</option>{groups.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              </Field>
            )}
          </div>
        </section>
      )}
      {works && !isLead && (
        <section className="au-section" aria-label="Phone">
          <h3>Phone</h3>
          <div className="au-grid">
            {editing && (
              <>
                <Field label="Extension" hint="The line this person calls with. Change it under Carriers → Extensions."><input disabled value={ownLine ? String(ownLine.fields.number ?? '') : lines.isPending ? 'Loading…' : 'None'} /></Field>
                <Field label="Inbound DID" hint={ownLine ? 'Calls to this number ring the extension. Choose a free number or type a new one (it joins the DID inventory). Empty removes it.' : 'This person has no extension yet.'}>
                  <input list="free-dids-in" inputMode="tel" maxLength={20} disabled={!ownLine} value={inboundDid} placeholder={myDids ? 'None' : 'Loading…'} autoComplete="off" onChange={(e) => setInboundDid(e.target.value)} />
                  <datalist id="free-dids-in">{(freeDids.data ?? []).map((d) => <option key={d.number} value={d.number}>{d.display}{d.label ? ' · ' + d.label : ''}</option>)}</datalist>
                </Field>
                <Field label="Outbound DID" hint="The caller ID shown when this extension dials out. Choose a free number or type a new one. Empty removes it.">
                  <input list="free-dids-out" inputMode="tel" maxLength={20} disabled={!ownLine} value={outboundDid} placeholder={myDids ? 'None' : 'Loading…'} autoComplete="off" onChange={(e) => setOutboundDid(e.target.value)} />
                  <datalist id="free-dids-out">{(freeDids.data ?? []).map((d) => <option key={d.number} value={d.number}>{d.display}{d.label ? ' · ' + d.label : ''}</option>)}</datalist>
                </Field>
              </>
            )}
            {!editing && <><Field label="Extension" hint="The next free extension is filled in. Type another number to use it; one that belongs to another user is refused.">
              <input required inputMode="numeric" pattern="[0-9]{3,8}" maxLength={8} value={extension} placeholder={nextExtension.isPending ? 'Loading…' : 'e.g. 1006'} autoComplete="off"
                onChange={(e) => { setExtensionTouched(true); setExtension(e.target.value.replace(/\D/g, '')) }} />
            </Field>
            <Field label="Inbound DID *" hint="Required. Calls to this number ring the extension. Choose a free number from the DID inventory, or type a new one: it is added to the inventory. The same number can be used for outbound.">
              <input required list="free-dids-in" inputMode="tel" maxLength={20} value={inboundDid} placeholder={freeDids.isPending ? 'Loading…' : 'Choose or type a number'} autoComplete="off" onChange={(e) => setInboundDid(e.target.value)} />
              <datalist id="free-dids-in">{(freeDids.data ?? []).map((d) => <option key={d.number} value={d.number}>{d.display}{d.label ? ' · ' + d.label : ''}</option>)}</datalist>
            </Field>
            <Field label="Outbound DID *" hint="Required. The caller ID shown when this extension dials out. Choose a free number from the DID inventory, or type a new one: it is added to the inventory.">
              <input required list="free-dids-out" inputMode="tel" maxLength={20} value={outboundDid} placeholder={freeDids.isPending ? 'Loading…' : 'Choose or type a number'} autoComplete="off" onChange={(e) => setOutboundDid(e.target.value)} />
              <datalist id="free-dids-out">{(freeDids.data ?? []).map((d) => <option key={d.number} value={d.number}>{d.display}{d.label ? ' · ' + d.label : ''}</option>)}</datalist>
            </Field></>}
          </div>
        </section>
      )}
      {isLead && !editing && (
        <section className="au-section" aria-label="Phone">
          <h3>Phone</h3>
          <div className="au-grid">
            <Field label="Extension" hint="The line this Team Lead listens to calls with on Live monitoring. The next free extension is given automatically; type another number to use it.">
              <input inputMode="numeric" pattern="[0-9]{3,8}" maxLength={8} value={extension} placeholder={nextExtension.isPending ? 'Loading…' : 'e.g. 1010'} autoComplete="off"
                onChange={(e) => { setExtensionTouched(true); setExtension(e.target.value.replace(/\D/g, '')) }} />
            </Field>
          </div>
        </section>
      )}
      {(create.isError || edit.isError) && <p className="vc-error" role="alert">{errorText(create.error ?? edit.error)}</p>}
      <div className="au-actions"><Button type="submit" variant="primary" disabled={busy}>{busy ? 'Saving…' : editing ? 'Save changes' : 'Create ' + preset.label}</Button></div>
    </form>
  )
}

function ModifyUser({ user, canEdit, canLevel, group, onChanged, go }: { user: Row; canEdit: boolean; canLevel: boolean; group: string; onChanged: () => Promise<unknown> | void; go: (next: Record<string, string>) => void }) {
  const { orgId, session, notify } = useWorkspace()
  const url = '/api/v1/identity/users/' + user.id + '/settings'
  const settings = useQuery({ queryKey: ['identity', 'user-settings', user.id], queryFn: async ({ signal }) => (await apiRequest<Settings>(url, { signal })).data })
  const campaigns = useQuery({ queryKey: ['identity', 'rank-campaigns', orgId], enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  if (settings.isPending) return <Skeleton label="Loading user" />
  if (settings.isError) return <ErrorState message="This user's settings could not be loaded." retry={() => void settings.refetch()} />
  return <ModifyForm key={JSON.stringify(settings.data)} user={user} data={settings.data} campaigns={(campaigns.data ?? []).filter((c) => !c.archived_at)} canEdit={canEdit}
    canLevel={canLevel && user.id !== session?.id} group={group} url={url} onSaved={async () => { await settings.refetch(); await onChanged(); notify('User saved'); go({}) }} onChanged={onChanged} go={go} />
}

function ModifyForm({ user, data, campaigns, canEdit, canLevel, group, url, onSaved, onChanged, go }: {
  user: Row; data: Settings; campaigns: Campaign[]; canEdit: boolean; canLevel: boolean; group: string; url: string
  onSaved: () => Promise<void>; onChanged: () => Promise<unknown> | void; go: (next: Record<string, string>) => void
}) {
  const { session, notify } = useWorkspace()
  const [name, setName] = useState(user.name)
  const [values, setValues] = useState(data.vicidial)
  const [ranks, setRanks] = useState<Record<string, number>>(data.campaign_ranks ?? {})
  const [closed, setClosed] = useState<Set<string>>(() => new Set(sections.slice(1).map((s) => s.name)))
  const [editor, setEditor] = useState(false)
  const [action, setAction] = useState<'revoke' | 'deactivate' | 'delete' | null>(null)
  const dirty = name !== user.name || JSON.stringify(values) !== JSON.stringify(data.vicidial) || JSON.stringify(ranks) !== JSON.stringify(data.campaign_ranks ?? {})
  const levelChanged = values.user_level !== String(data.user_level)
  const save = useMutation({
    mutationFn: async () => {
      if (name.trim() !== user.name) await apiRequest('/api/v1/identity/users/' + user.id, { method: 'PATCH', body: JSON.stringify({ name: name.trim() }) })
      const { user_level, ...vicidial } = values
      await apiRequest(url, { method: 'PUT', body: JSON.stringify({ ...(levelChanged ? { user_level: Number(user_level) } : {}), vicidial, campaign_ranks: ranks }) })
    },
    onSuccess: onSaved,
  })
  const perform = useMutation({
    mutationFn: () => apiRequest('/api/v1/identity/users/' + user.id + (action === 'revoke' ? '/revoke-sessions' : action === 'delete' ? '/account' : ''),
      { method: action === 'revoke' ? 'POST' : 'DELETE', body: action === 'revoke' ? '{}' : undefined }),
    onSuccess: async () => { notify(action === 'revoke' ? 'Sessions revoked' : action === 'delete' ? 'User deleted' : 'User deactivated'); const done = action; setAction(null); await onChanged(); if (done === 'delete') go({}) },
  })
  const toggle = (s: string) => setClosed((c) => { const n = new Set(c); n.has(s) ? n.delete(s) : n.add(s); return n })
  const self = user.id === session?.id
  const tops = useMemo(() => campaigns.filter((c) => !c.parent_id), [campaigns])

  return (
    <form className="vc-modify" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="vc-card">
        <div className="vc-card-head"><h2>Modify a user: <b>{user.id}</b> <span className="vc-sub">· {user.email}</span></h2>
          <div className="vc-tools">
            <button type="button" className="vc-link" onClick={() => go({ view: 'stats', user: String(user.id) })}>User Stats</button>
            <button type="button" className="vc-link" onClick={() => go({ view: 'status', user: String(user.id) })}>User Status</button>
            <button type="button" className="vc-link" onClick={() => go({ view: 'time', user: String(user.id) })}>Time Sheet</button>
            {canEdit && <button type="button" className="vc-link" onClick={() => setEditor(true)}>Profile, workspace and access</button>}
          </div></div>
        <div className="vc-grid">
          <label className="vc-row"><span className="vc-label">Full Name</span><input aria-label="Full Name" required maxLength={100} value={name} disabled={!canEdit || !user.active} onChange={(e) => setName(e.target.value)} /></label>
          <label className="vc-row"><span className="vc-label">User Level</span>
            <select aria-label="User Level" value={values.user_level} disabled={!canLevel || !user.active} onChange={(e) => setValues((v) => ({ ...v, user_level: e.target.value }))}>
              {LEVELS.map((l) => <option key={l} value={l}>{l} - {levelName(Number(l))}</option>)}
            </select>
            {levelChanged && <small>Saving changes the role to {levelName(Number(values.user_level))}.</small>}</label>
          <label className="vc-row"><span className="vc-label">User Group</span><input aria-label="User Group" value={group || '---ALL---'} disabled /></label>
          <label className="vc-row"><span className="vc-label">Active</span><input aria-label="Active" value={user.active ? 'Y' : 'N'} disabled /></label>
        </div>
      </div>
      {sections.filter((section) => !section.min_level || Number(values.user_level) >= section.min_level).map((section) => {
        const fields = section.fields.filter((f) => f.key !== 'user_level')
        // Admin Interface Options: only a Super Admin changes them, and never for their own account.
        const locked = !!section.min_level && (!canLevel || user.id === session?.id)
        const open = !closed.has(section.name)
        return (
          <div key={section.name} className="vc-card vc-section">
            <button type="button" className="vc-section-head" aria-expanded={open} onClick={() => toggle(section.name)}>
              {open ? <ChevronDown size={15} /> : <ChevronRight size={15} />}<span>{section.name}</span><em>{fields.length}</em></button>
            {open && section.note && <p className="vc-muted">{section.note}</p>}
            {open && <div className="vc-grid">{fields.map((f) => (
              <label key={f.key} className="vc-row"><span className="vc-label">{f.label}</span>
                {f.type === 'choice'
                  ? <select aria-label={f.label} value={values[f.key] ?? f.default} disabled={!canEdit || !user.active || locked} onChange={(e) => setValues((v) => ({ ...v, [f.key]: e.target.value }))}>
                      {(f.options ?? []).map((o) => <option key={o} value={o}>{o}</option>)}</select>
                  : <input aria-label={f.label} value={values[f.key] ?? ''} maxLength={f.max} disabled={!canEdit || !user.active || locked} onChange={(e) => setValues((v) => ({ ...v, [f.key]: e.target.value }))} />}
                {f.note && <small>{f.note}</small>}</label>
            ))}</div>}
          </div>
        )
      })}
      <div className="vc-card vc-section">
        <button type="button" className="vc-section-head" aria-expanded={!closed.has('ranks')} onClick={() => toggle('ranks')}>
          {!closed.has('ranks') ? <ChevronDown size={15} /> : <ChevronRight size={15} />}<span>Campaign ranks</span><em>{tops.length}</em></button>
        {!closed.has('ranks') && (tops.length === 0 ? <p className="vc-muted">No campaigns.</p> : (
          <div className="vc-grid">{tops.map((c) => (
            <label key={c.id} className="vc-row"><span className="vc-label">{c.code} - {c.name}</span>
              <select aria-label={'Rank ' + c.code} value={String(ranks[String(c.id)] ?? 0)} disabled={!canEdit || !user.active}
                onChange={(e) => setRanks((r) => ({ ...r, [String(c.id)]: Number(e.target.value) }))}>
                {Array.from({ length: 19 }, (_, i) => 9 - i).map((n) => <option key={n} value={n}>{n}</option>)}</select></label>
          ))}</div>
        ))}
      </div>
      {canEdit && (
        <div className="vc-savebar">
          {save.isError && <span className="vc-error" role="alert">{errorText(save.error)}</span>}
          {user.active && <Button type="button" onClick={() => { perform.reset(); setAction('revoke') }}>Revoke sessions</Button>}
          {user.active && !self && user.role !== 'super_admin' && <Button type="button" onClick={() => { perform.reset(); setAction('deactivate') }}>Deactivate</Button>}
          {!self && user.role !== 'super_admin' && <Button type="button" variant="danger" onClick={() => { perform.reset(); setAction('delete') }}>Delete this user</Button>}
          <Button type="submit" variant="primary" disabled={!dirty || save.isPending || !user.active}>{save.isPending ? 'Saving…' : 'Submit'}</Button>
        </div>
      )}
      {editor && <UserEditor user={user} onClose={() => setEditor(false)} onSaved={() => { setEditor(false); notify('User saved'); void onChanged() }} />}
      {action && (
        <Modal title={action === 'revoke' ? 'Revoke sessions?' : action === 'delete' ? 'Delete user?' : 'Deactivate account?'} onClose={() => { if (!perform.isPending) setAction(null) }}>
          <p>{user.name} {action === 'revoke' ? 'will need to sign in again.' : action === 'delete'
            ? 'will be removed from the user list and lose access, workspaces and campaigns. The email address can be used again. Call history keeps the name. This cannot be undone.'
            : 'will lose access to this workspace.'}</p>
          {perform.isError && <p className="vc-error" role="alert">{errorText(perform.error)}</p>}
          <div className="actions">
            <Button variant="danger" disabled={perform.isPending} onClick={() => perform.mutate()}>Confirm</Button>
            <Button onClick={() => setAction(null)} disabled={perform.isPending}>Cancel</Button>
          </div>
        </Modal>
      )}
    </form>
  )
}
