import { lazy, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { Eye, Pencil, Phone, Plus, Search, Settings, ShieldCheck, Trash2 } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest, initializeCsrf } from '../../workspace-api'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { catalogPages, CallDefaults } from './catalog'
import { SearchLead } from '../leads/SearchLead'
import { OrganizationSettings } from '../organizations/settings'
import { PermissionPicker } from './PermissionPicker'
import PlatformSettings from '../system/PlatformSettings'
import { OrganizationRoles } from './OrganizationRoles'
import { isCustomRole, platformRoles, platformRoleLabels, type WorkspacePage } from '../../workspace-types'
import { platformRolesPath, usePlatformRoles } from './platform-roles'
import { PlatformRoleDetails, displayRole, portalName, type RoleRecord } from './PlatformRoleDetails'

type RoleAction = { type: 'create' } | { type: 'edit' | 'delete'; record: RoleRecord }
const Softphone = lazy(() => import('./Softphone').then(module => ({ default: module.Softphone })))

function Roles() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [action, setAction] = useState<RoleAction | null>(null)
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
    can_delete: false,
    active_users: (canManage || role === 'agent') && users.data
      ? users.data.filter(u => u.active && !u.restricted_access && u.role === role).length : null,
  })), ...(roles.data ?? [])]
  const roleUrl = (row: RoleRecord) => '?' + new URLSearchParams({ role: row.role })
  function changeActions(record: RoleRecord) {
    if (!canManage) return null
    const builtIn = !isCustomRole(record.role)
    const reason = builtIn ? 'Built-in roles are protected.' : 'Reassign all accounts, including inactive ones, before deleting.'
    return <>
      <Button disabled={builtIn} title={builtIn ? reason : undefined} onClick={() => setAction({ type: 'edit', record })}><Pencil />Edit</Button>
      <Button disabled={!record.can_delete} title={!record.can_delete ? reason : undefined} onClick={() => setAction({ type: 'delete', record })}><Trash2 />Delete</Button>
    </>
  }
  const dialog = action && <RoleActionDialog action={action} onClose={() => setAction(null)} onSaved={() => {
    setAction(null)
    if (action.type === 'delete' && params.get('role') === action.record.role) navigate({ search: '' }, { replace: true })
    void cache.invalidateQueries({ queryKey: ['identity'] })
    notify({ create: 'Role added', edit: 'Role updated', delete: 'Role deleted' }[action.type])
  }} />
  if (params.has('role')) {
    const selected = records.find(row => row.role === params.get('role'))
    if (selected) return <><PlatformRoleDetails record={selected} canReadGroups={!!session?.permissions.includes('organizations.read') && orgId !== null}
      actions={isCustomRole(selected.role) && changeActions(selected)} />{dialog}</>
    if (roles.isPending) return <Skeleton label="Loading role" />
    if (roles.isError) return <ErrorState message="Could not load this role." retry={() => void roles.refetch()} />
    return <EmptyState title="Role unavailable"><Link className="text-link" to={{ search: '' }}>All roles</Link></EmptyState>
  }
  return (
    <div className="page-stack">
      <PageHeader title="Roles" description="View platform roles and manage user assignments.">
        {canManage && owner && <Link className="btn btn-secondary" to="/admin/roles?scope=organization">Organization permissions</Link>}
        <Link className="btn btn-secondary" to="/admin/identity/users">Manage assignments</Link>
        {canManage && <Button variant="primary" onClick={() => setAction({ type: 'create' })}><Plus />Add role</Button>}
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
          actionLabel={displayRole}
          actions={r => <>
            <Link className="btn btn-secondary" to={roleUrl(r)}><Eye />View</Link>
            {changeActions(r)}
            {canManage && !r.can_delete && <small className="px-2 py-1 text-muted">{isCustomRole(r.role) ? 'Assigned to users' : 'Protected built-in role'}</small>}
          </>}
          columns={[
            { id: 'role', label: 'Role', value: displayRole, render: r => <Link className="text-link" to={roleUrl(r)}>{displayRole(r)}</Link> },
            { id: 'portal', label: 'Portal', value: r => portalName(r.role) },
            { id: 'permissions', label: 'Access', value: r => r.role === 'agent' ? 'Own workspace activity' : isCustomRole(r.role) ? (r.permissions?.length ? 'Softphone + ' + r.permissions.length + ' permissions' : 'Softphone only') : 'Administration' },
            { id: 'assigned', label: 'Active users', value: (r) => r.active_users ?? '—' },
          ]}
        />
      )}
      {dialog}
    </div>
  )
}

function RoleActionDialog({ action, onClose, onSaved }: { action: RoleAction; onClose: () => void; onSaved: () => void }) {
  const record = action.type === 'create' ? undefined : action.record
  const deleting = action.type === 'delete'
  const title = { create: 'Add role', edit: 'Edit role', delete: 'Delete role' }[action.type]
  const [name, setName] = useState(record?.name ?? '')
  const [permissions, setPermissions] = useState<string[]>(record?.permissions ?? [])
  const cache = useQueryClient()
  const permissionsChanged = [...permissions].sort().join() !== [...(record?.permissions ?? [])].sort().join()
  const save = useMutation({
    mutationFn: async () => {
      await initializeCsrf()
      const url = record ? platformRolesPath + '/' + record.role.slice('custom:'.length) : platformRolesPath
      return apiRequest(url, {
        method: { create: 'POST', edit: 'PATCH', delete: 'DELETE' }[action.type],
        body: JSON.stringify({ ...(!deleting && { name: name.trim(), permissions }), ...(record && { expected_name: record.name }) }),
      })
    },
    onSuccess: onSaved,
    onError: () => void cache.invalidateQueries({ queryKey: ['identity', 'platform-roles'] }),
  })
  const fieldError = save.error instanceof ApiError ? save.error.fields.name : undefined
  const close = () => { if (!save.isPending) onClose() }
  return (
    <Modal title={title} onClose={close}>
      <form className="form-stack" onSubmit={(event) => { event.preventDefault(); save.mutate() }}>
        {deleting ? <p>Delete <strong>{name}</strong>? It will be removed from the role list and from user assignment options.</p> : <Field label="Role name" error={fieldError}>
          <input value={name} onChange={event => { setName(event.target.value); save.reset() }} required maxLength={80} aria-invalid={!!fieldError} />
        </Field>}
        {!deleting && <PermissionPicker value={permissions} onChange={next => { setPermissions(next); save.reset() }} />}
        {save.isError && !fieldError && <ErrorState message={save.error instanceof ApiError && save.error.status === 409
          ? (deleting ? 'The role was renamed or assigned to a user. Close and review the updated list.' : 'The role was renamed. Close and reopen it to edit the latest name.')
          : save.error.message} />}
        <div className="actions">
          <Button type="submit" variant={deleting ? 'danger' : 'primary'} disabled={!name.trim() || save.isPending || (action.type === 'edit' && name.trim() === record?.name && !permissionsChanged)}>
            {save.isPending ? 'Saving…' : action.type === 'edit' ? 'Save changes' : title}
          </Button>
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
    path: '/platform-settings',
    title: 'System Settings',
    group: 'Settings',
    icon: Settings,
    permission: 'settings.read',
    Component: PlatformSettings,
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
