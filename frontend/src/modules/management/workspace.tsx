import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { Phone, Plus, Search, Settings, ShieldCheck } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest, initializeCsrf } from '../../workspace-api'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { catalogPages, CallDefaults } from './catalog'
import { SearchLead } from '../leads/SearchLead'
import { OrganizationSettings } from '../organizations/settings'
import { OrganizationRoles } from './OrganizationRoles'
import { Softphone } from './Softphone'
import { customRoleLabel, isCustomRole, platformRoles, platformRoleLabels, type WorkspacePage } from '../../workspace-types'
import { platformRolesPath, usePlatformRoles } from './platform-roles'
import { PlatformRoleDetails, portalName, type RoleRecord } from './PlatformRoleDetails'

function Roles() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [adding, setAdding] = useState(false)
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const owner=organizations.some(item=>item.id===orgId&&item.role==='owner')
  const canManage = session?.permissions.includes('identity.roles.manage') === true
  const organizationPermissions = canManage && owner && (params.get('scope') === 'organization' || params.has('group') || params.has('member'))
  const roles = usePlatformRoles(!organizationPermissions)
  const users = useQuery({
    queryKey: ['identity', 'platform-role-users', session?.id],
    staleTime: 0,
    enabled: !organizationPermissions,
    queryFn: ({ signal }) =>
      readDirectory<{ role: string; active: boolean; restricted_access: boolean }>('/api/v1/identity/users', signal),
  })
  if (organizationPermissions) return <OrganizationRoles />
  const records: RoleRecord[] = [...platformRoles.map(role => ({
    role,
    name: platformRoleLabels[role],
    active_users: (canManage || role === 'agent') && users.data
      ? users.data.filter(u => u.active && !u.restricted_access && u.role === role).length : null,
  })), ...(roles.data ?? []).map(role => ({ ...role, name: customRoleLabel(role.name) }))]
  const roleUrl = (row: RoleRecord) => '?' + new URLSearchParams({ role: row.role })
  if (params.has('role')) {
    const selected = records.find(row => row.role === params.get('role'))
    if (selected) return <PlatformRoleDetails record={selected} canReadGroups={!!session?.permissions.includes('organizations.read') && orgId !== null} />
    if (roles.isPending) return <Skeleton label="Loading role" />
    if (roles.isError) return <ErrorState message="Could not load this role." retry={() => void roles.refetch()} />
    return <EmptyState title="Role unavailable"><Link className="text-link" to={{ search: '' }}>All roles</Link></EmptyState>
  }
  return (
    <div className="page-stack">
      <PageHeader title="Roles" description="View platform roles and manage user assignments.">
        {canManage && owner && <Link className="btn btn-secondary" to="/admin/roles?scope=organization">Organization permissions</Link>}
        <Link className="btn btn-secondary" to="/admin/identity/users">Manage assignments</Link>
        {canManage && <Button variant="primary" onClick={() => setAdding(true)}><Plus />Add role</Button>}
      </PageHeader>
      {roles.isLoading || users.isLoading ? (
        <Skeleton />
      ) : roles.isError || users.isError ? (
        <ErrorState message="Could not load platform roles." retry={() => { void roles.refetch(); void users.refetch() }} />
      ) : (
        <DataTable
          title="Platform roles"
          rows={records}
          rowId={(r) => r.role}
          register={{ recordName: 'role', emptyDescription: 'No platform roles are available.' }}
          openRow={r => navigate(roleUrl(r))}
          actions={r => <Link className="btn btn-secondary" aria-label={'View ' + r.name + ' role'} to={roleUrl(r)}>View role</Link>}
          columns={[
            { id: 'role', label: 'Role', value: r => r.name, render: r => <Link className="text-link" to={roleUrl(r)}>{r.name}</Link> },
            { id: 'portal', label: 'Portal', value: r => portalName(r.role) },
            { id: 'permissions', label: 'Access', value: r => r.role === 'agent' ? 'Own workspace activity' : isCustomRole(r.role) ? 'Softphone only' : 'Administration' },
            { id: 'assigned', label: 'Active users', value: (r) => r.active_users ?? '—' },
          ]}
        />
      )}
      {adding && <AddRole onClose={() => setAdding(false)} onSaved={() => {
        setAdding(false)
        void cache.invalidateQueries({ queryKey: ['identity', 'platform-roles'] })
        notify('Role added')
      }} />}
    </div>
  )
}

function AddRole({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState('')
  const save = useMutation({
    mutationFn: async () => {
      await initializeCsrf()
      return apiRequest(platformRolesPath, { method: 'POST', body: JSON.stringify({ name: name.trim() }) })
    },
    onSuccess: onSaved,
  })
  const fieldError = save.error instanceof ApiError ? save.error.fields.name : undefined
  const close = () => { if (!save.isPending) onClose() }
  return (
    <Modal title="Add role" onClose={close}>
      <form className="form-stack" onSubmit={(event) => { event.preventDefault(); save.mutate() }}>
        <Field label="Role name" error={fieldError}>
          <input value={name} onChange={event => { setName(event.target.value); save.reset() }} required maxLength={80} aria-invalid={!!fieldError} />
        </Field>
        <p className="text-muted">Users with this role can use the simulated Softphone in their assigned workspace.</p>
        {save.isError && !fieldError && <ErrorState message={save.error.message} />}
        <div className="actions">
          <Button type="submit" variant="primary" disabled={!name.trim() || save.isPending}>{save.isPending ? 'Adding…' : 'Add role'}</Button>
          <Button disabled={save.isPending} onClick={close}>Cancel</Button>
        </div>
      </form>
    </Modal>
  )
}
function GlobalSettings() {
  const { orgId, organizations, session } = useWorkspace()
  const [params] = useSearchParams()
  const role = organizations.find((o) => o.id === orgId)?.role
  return (
    <div className="page-stack">
      <CallDefaults />
      {orgId && !params.has('new') && !params.has('edit') && (
        <OrganizationSettings
          id={orgId}
          canEdit={Boolean(
            session?.permissions.includes('organizations.manage') && (role === 'owner' || role === 'manager'),
          )}
        />
      )}
    </div>
  )
}
export default [
  ...catalogPages,
  {
    path: '/search-lead',
    title: 'Search Lead',
    group: 'Search Lead',
    icon: Search,
    permission: 'leads.read',
    requiresOrg: true,
    Component: SearchLead,
  },
  {
    path: '/roles',
    title: 'Roles',
    group: 'Access',
    icon: ShieldCheck,
    permission: 'identity.roles.read',
    Component: Roles,
  },
  {
    path: '/softphone',
    title: 'Softphone',
    group: 'Settings',
    icon: Phone,
    permission: 'softphone.read',
    requiresOrg: true,
    Component: Softphone,
  },
  {
    path: '/global-settings',
    title: 'Global Settings',
    group: 'Settings',
    icon: Settings,
    permission: 'system.read',
    requiresOrg: true,
    Component: GlobalSettings,
  },
] satisfies WorkspacePage[]
