import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest, initializeCsrf } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState, Skeleton, Status, Tabs } from '../../ui'
import { useCampaignAssignments } from '../management/CampaignAccess'
import { LoginHistoryRows } from './LoginHistory'

export interface DirectoryUser {
  id: number
  name: string
  email: string
  role: string
  role_name?: string
  active: boolean
  status?: 'active' | 'inactive' | 'suspended'
  level?: number
  level_name?: string
  restricted_access: boolean
  two_factor?: boolean
  last_login_at?: string | null
  memberships?: { organization_id: number; organization: string; team_id: number | null; team: string | null }[]
}
type Detail = DirectoryUser & { permissions: string[] }
type Session = { id: string; current: boolean; ip_address: string | null; device: string; last_active_at: string }
type AuditRow = { id: number; actor_id: number | null; action: string; created_at: string; details: Record<string, string> | null }
type TabId = 'overview' | 'roles' | 'workspaces' | 'campaigns' | 'security' | 'sessions' | 'history' | 'audit'

const stamp = (value: string | null | undefined) => (value ? new Date(value).toLocaleString() : 'Never')
const base = (id: number) => '/api/v1/identity/users/' + id

function Sessions({ id, canRevoke }: { id: number; canRevoke: boolean }) {
  const cache = useQueryClient()
  const sessions = useQuery({ queryKey: ['identity', 'user-sessions', id], queryFn: async ({ signal }) => (await apiRequest<Session[]>(base(id) + '/sessions', { signal })).data })
  const end = useMutation({
    mutationFn: async (handle: string) => { await initializeCsrf(); return apiRequest(base(id) + '/sessions/' + handle, { method: 'DELETE' }) },
    onSuccess: () => cache.invalidateQueries({ queryKey: ['identity', 'user-sessions', id] }),
  })
  if (sessions.isError) return <ErrorState message={sessions.error.message} retry={() => void sessions.refetch()} />
  if (!sessions.data) return <Skeleton label="Loading sessions" />
  return <>
    {sessions.data.length ? <table>
      <thead><tr><th>Device</th><th>Address</th><th>Last active</th><th><span className="sr-only">Actions</span></th></tr></thead>
      <tbody>{sessions.data.map(item => <tr key={item.id}><td>{item.device}</td><td>{item.ip_address ?? '—'}</td><td>{stamp(item.last_active_at)}</td>
        <td>{canRevoke && <Button variant="danger" disabled={end.isPending} onClick={() => end.mutate(item.id)}>Sign out</Button>}</td></tr>)}</tbody>
    </table> : <p>No active sessions.</p>}
    {end.error && <ErrorState message={end.error.message} />}
  </>
}

function Trail({ id }: { id: number }) {
  const rows = useQuery({ queryKey: ['identity', 'user-audit', id], queryFn: async ({ signal }) => (await apiRequest<AuditRow[]>('/api/v1/identity/audit?per_page=50&resource_id=' + id, { signal })).data })
  if (rows.isError) return <ErrorState message={rows.error.message} retry={() => void rows.refetch()} />
  if (!rows.data) return <Skeleton label="Loading audit trail" />
  return rows.data.length ? <table>
    <thead><tr><th>When</th><th>Change</th><th>Before → after</th><th>By</th></tr></thead>
    <tbody>{rows.data.map(row => <tr key={row.id}><td>{stamp(row.created_at)}</td><td>{row.action}</td>
      <td>{row.details?.from !== undefined || row.details?.to !== undefined ? `${row.details.from ?? '—'} → ${row.details.to ?? '—'}` : '—'}</td>
      <td>{row.actor_id ?? 'System'}</td></tr>)}</tbody>
  </table> : <p>No recorded changes.</p>
}

/** Everything about one account in one place. Each tab reads its own endpoint and each action is permission-checked on the server. */
export function UserDetail({ id, onBack }: { id: number; onBack: () => void }) {
  const { session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [tab, setTab] = useState<TabId>('overview')
  const user = useQuery({ queryKey: ['identity', 'user', id], queryFn: async ({ signal }) => (await apiRequest<Detail>(base(id), { signal })).data })
  const assignments = useCampaignAssignments()
  const can = (permission: string) => !!session?.permissions.includes(permission)
  const act = useMutation({
    mutationFn: async (path: string) => { await initializeCsrf(); return apiRequest(base(id) + path, { method: 'POST', body: '{}' }) },
    onSuccess: async () => { notify('Done.'); await cache.invalidateQueries({ queryKey: ['identity'] }) },
  })
  const tabs: { id: TabId; label: string }[] = [
    { id: 'overview', label: 'Overview' }, { id: 'roles', label: 'Roles & permissions' }, { id: 'workspaces', label: 'Workspaces & groups' },
    { id: 'campaigns', label: 'Campaigns' }, { id: 'security', label: 'Security' },
    ...(can('identity.sessions.revoke') ? [{ id: 'sessions' as const, label: 'Active sessions' }] : []),
    { id: 'history', label: 'Login history' },
    ...(can('identity.audit.read') ? [{ id: 'audit' as const, label: 'Audit trail' }] : []),
  ]
  const data = user.data
  const status = data?.status ?? (data?.active ? 'active' : 'inactive')
  const others = !!data && data.id !== session?.id && data.role !== 'super_admin'
  const manageable = others && can('identity.users.manage')
  const mayModerate = others && (can('identity.users.manage') || can('identity.users.suspend'))
  const mayResetFactor = others && (can('identity.users.manage') || can('identity.users.reset_two_factor'))
  return <section className="space-y-4" aria-label="User detail">
    <div className="flex flex-wrap items-center gap-3">
      <Button onClick={onBack}>← All users</Button>
      <h2>{data?.name ?? 'User'}</h2>
      {data && <Status tone={status === 'active' ? 'good' : 'neutral'}>{{ active: 'Active', inactive: 'Inactive', suspended: 'Suspended' }[status]}</Status>}
    </div>
    {user.isError ? <ErrorState message={user.error.message} retry={() => void user.refetch()} /> : !data ? <Skeleton label="Loading user" /> : <>
      <Tabs label="User sections" tabs={tabs} value={tab} onChange={setTab} />
      <div className="panel space-y-3 p-4">
        {tab === 'overview' && <dl className="grid gap-2 sm:grid-cols-2">
          <div><dt>Email</dt><dd>{data.email}</dd></div>
          <div><dt>Role</dt><dd>{data.role_name ?? data.role.replace('_', ' ')}</dd></div>
          <div><dt>Level</dt><dd>{data.level ? `${data.level} · ${data.level_name}` : '—'}</dd></div>
          <div><dt>Two-factor</dt><dd>{data.two_factor ? 'On' : 'Off'}</dd></div>
          <div><dt>Last sign-in</dt><dd>{stamp(data.last_login_at)}</dd></div>
          <div><dt>Workspaces</dt><dd>{data.memberships?.length ? data.memberships.map(m => m.organization).join(', ') : '—'}</dd></div>
        </dl>}
        {tab === 'roles' && <>
          <p>A level is a label and an authority limit. What this account can do comes from its role and these effective permissions:</p>
          {data.permissions.length ? <ul className="font-mono columns-2">{[...data.permissions].sort().map(item => <li key={item}>{item}</li>)}</ul> : <p>No permissions (the account is not active).</p>}
        </>}
        {tab === 'workspaces' && (data.memberships?.length ? <table><thead><tr><th>Workspace</th><th>User group</th></tr></thead>
          <tbody>{data.memberships.map(m => <tr key={m.organization_id}><td>{m.organization}</td><td>{m.team ?? '—'}</td></tr>)}</tbody></table> : <p>Not a member of a workspace you can see.</p>)}
        {tab === 'campaigns' && (data.role === 'super_admin' ? <p>All campaigns.</p> : !assignments.data ? <Skeleton label="Loading campaigns" /> : (() => {
          const mine = assignments.data.filter(item => item.user_id === data.id)
          return mine.length ? <ul>{mine.map(item => <li key={item.campaign_id}>{item.campaign_name}</li>)}</ul> : <p>No campaign assigned in the selected workspace. Change it from Users → Edit → Access.</p>
        })())}
        {tab === 'security' && <>
          <p>Two-factor authentication is <strong>{data.two_factor ? 'on' : 'off'}</strong>. Last sign-in: {stamp(data.last_login_at)}.</p>
          <div className="flex flex-wrap gap-2">
            {mayModerate && status === 'active' && <Button variant="danger" disabled={act.isPending} onClick={() => act.mutate('/suspend')}>Suspend</Button>}
            {mayModerate && status === 'suspended' && <Button disabled={act.isPending} onClick={() => act.mutate('/resume')}>Resume</Button>}
            {mayResetFactor && data.two_factor && <Button disabled={act.isPending} onClick={() => act.mutate('/two-factor/reset')}>Reset two-factor</Button>}
            {can('identity.sessions.revoke') && data.active && <Button disabled={act.isPending} onClick={() => act.mutate('/revoke-sessions')}>Sign out everywhere</Button>}
          </div>
          <p className="text-sm">Suspending also ends this account's sessions and API keys. Passwords are set when the account is created; there is no email reset yet.</p>
          {act.error && <ErrorState message={act.error.message} />}
        </>}
        {tab === 'sessions' && <Sessions id={id} canRevoke />}
        {tab === 'history' && <LoginHistoryRows path={base(id) + '/login-history'} />}
        {tab === 'audit' && <Trail id={id} />}
      </div>
    </>}
  </section>
}
