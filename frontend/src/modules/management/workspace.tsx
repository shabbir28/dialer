import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Phone, Search, Settings, ShieldCheck } from 'lucide-react'
import { PageHeader, ErrorState, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { catalogPages, CallDefaults } from './catalog'
import { SearchLead } from '../leads/SearchLead'
import { OrganizationSettings } from '../organizations/settings'
import { OrganizationRoles } from './OrganizationRoles'
import { Softphone } from './Softphone'
import { platformRoles, platformRoleLabels, type WorkspacePage } from '../../workspace-types'

function Roles() {
  const {orgId,organizations}=useWorkspace()
  const [params] = useSearchParams()
  const owner=organizations.some(item=>item.id===orgId&&item.role==='owner')
  const organizationPermissions = owner && (params.get('scope') === 'organization' || params.has('group') || params.has('member'))
  const users = useQuery({
    queryKey: ['platform-role-users'],
    staleTime: 0,
    enabled: !organizationPermissions,
    queryFn: ({ signal }) =>
      readDirectory<{ role: string; active: boolean }>('/api/v1/identity/users', signal),
  })
  if (organizationPermissions) return <OrganizationRoles />
  return (
    <div className="page-stack">
      <PageHeader title="Roles" description="View platform roles and manage user assignments.">
        {owner && <Link className="btn btn-secondary" to="/admin/roles?scope=organization">Organization permissions</Link>}
        <Link className="btn btn-primary" to="/admin/identity/users">
          Manage assignments
        </Link>
      </PageHeader>
      {users.isLoading ? (
        <Skeleton />
      ) : users.isError ? (
        <ErrorState message={users.error.message} retry={() => void users.refetch()} />
      ) : (
        <DataTable
          title="Platform roles"
          rows={platformRoles.map((role) => ({
            role,
            assigned: users.data?.filter((u) => u.active && u.role === role).length ?? 0,
          }))}
          rowId={(r) => r.role}
          columns={[
            { id: 'role', label: 'Role', value: (r) => platformRoleLabels[r.role] },
            { id: 'assigned', label: 'Active users', value: (r) => r.assigned },
          ]}
        />
      )}
    </div>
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
    permission: 'identity.users.read',
    Component: Roles,
  },
  {
    path: '/softphone',
    title: 'Softphone',
    group: 'Settings',
    icon: Phone,
    permission: 'agents.read',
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
