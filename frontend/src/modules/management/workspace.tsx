import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Phone, Plus, Search, Settings, ShieldCheck } from 'lucide-react'
import { Button, ErrorState, Field, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest, initializeCsrf } from '../../workspace-api'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { catalogPages, CallDefaults } from './catalog'
import { SearchLead } from '../leads/SearchLead'
import { OrganizationSettings } from '../organizations/settings'
import { OrganizationRoles } from './OrganizationRoles'
import { Softphone } from './Softphone'
import { platformRoles, platformRoleLabels, type WorkspacePage } from '../../workspace-types'
import { platformRolesPath, usePlatformRoles } from './platform-roles'

function Roles() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [adding, setAdding] = useState(false)
  const [params] = useSearchParams()
  const owner=organizations.some(item=>item.id===orgId&&item.role==='owner')
  const canManage = session?.permissions.includes('identity.roles.manage') === true
  const organizationPermissions = canManage && owner && (params.get('scope') === 'organization' || params.has('group') || params.has('member'))
  const roles = usePlatformRoles(!organizationPermissions)
  const users = useQuery({
    queryKey: ['identity', 'platform-role-users', session?.id],
    staleTime: 0,
    enabled: canManage && !organizationPermissions,
    queryFn: ({ signal }) =>
      readDirectory<{ role: string; active: boolean }>('/api/v1/identity/users', signal),
  })
  if (organizationPermissions) return <OrganizationRoles />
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
        <ErrorState message="Could not load platform roles." retry={() => { void roles.refetch(); if (canManage) void users.refetch() }} />
      ) : (
        <DataTable
          title="Platform roles"
          rows={[...platformRoles.map((role) => ({
            role,
            name: platformRoleLabels[role],
            active_users: canManage ? (users.data?.filter((u) => u.active && u.role === role).length ?? 0) : null,
          })), ...(roles.data ?? [])]}
          rowId={(r) => r.role}
          columns={[
            { id: 'role', label: 'Role', value: (r) => r.name },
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
