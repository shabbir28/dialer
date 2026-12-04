import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Phone, Search, Settings, ShieldCheck } from 'lucide-react'
import { Button, Field, PageHeader, EmptyState, ErrorState, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { apiRequest } from '../../workspace-api'
import { catalogPages, CallDefaults } from './catalog'
import { SearchLead } from '../leads/SearchLead'
import { OrganizationSettings } from '../organizations/settings'
import { OrganizationRoles } from './OrganizationRoles'
import type { WorkspacePage } from '../../workspace-types'

function Roles() {
  const {orgId,organizations}=useWorkspace()
  const owner=organizations.some(item=>item.id===orgId&&item.role==='owner')
  const users = useQuery({
    queryKey: ['platform-role-users'],
    staleTime: 0,
    enabled: !owner,
    queryFn: ({ signal }) =>
      readDirectory<{ role: string; active: boolean }>('/api/v1/identity/users', signal),
  })
  if(owner)return <OrganizationRoles/>
  return (
    <div className="page-stack">
      <PageHeader title="Roles" description="Manage organization roles, group permissions and platform assignments.">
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
          rows={['admin', 'auditor', 'operator'].map((role) => ({
            role,
            assigned: users.data?.filter((u) => u.active && u.role === role).length ?? 0,
          }))}
          rowId={(r) => r.role}
          columns={[
            { id: 'role', label: 'Role', value: (r) => r.role },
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
function Softphone() {
  const { orgId, session } = useWorkspace()
  const [target, setTarget] = useState('')
  const [connected, setConnected] = useState(false)
  const [training, setTraining] = useState(false)
  const [digits, setDigits] = useState('')
  const [testCall, setTestCall] = useState('')
  const assignment = useQuery({
    queryKey: ['softphone', orgId, session?.id],
    queryFn: ({ signal }) => apiRequest<{extension: {name:string;number:string} | null}>(
      '/api/v1/organizations/' + orgId + '/softphone/extension', { signal }),
  })
  const extension = assignment.data?.data.extension
  return <div className="page-stack">
    <PageHeader title="Softphone" description="Rehearse with your assigned extension. Audio and signaling are simulated." />
    {assignment.isPending ? <Skeleton /> : assignment.isError ?
      <ErrorState message={assignment.error.message} retry={() => void assignment.refetch()} /> :
      !extension && !training ? <section className="panel p-4">
        <EmptyState title="No extension is linked to your account">Assign an active extension to this user and enable softphone rehearsal in Extension Settings.</EmptyState>
        <div className="flex flex-wrap gap-2">
          {session?.permissions.includes('carriers.read') && <Link className="btn btn-secondary" to="/admin/phones">Open Extensions</Link>}
          <Button onClick={() => setTraining(true)}>Open training keypad</Button>
        </div>
      </section> : <form className="panel p-4 grid gap-3 max-w-md" onSubmit={event=>{
        event.preventDefault()
        setConnected(!connected)
        setTestCall('')
        setDigits('')
      }}>
        {extension ? <p>{extension.name} · {extension.number}</p> :
          <Field label="Synthetic extension"><input value={target} onChange={e=>setTarget(e.target.value)} disabled={connected}
            placeholder="ext_training" required pattern="ext_[a-zA-Z0-9_]{1,32}" maxLength={36}/></Field>}
        <span role="status">{connected ? 'Simulated connection to ' + (extension?.number ?? target) : 'Not connected'}</span>
        {connected && <>
          <Field label="Rehearsal digits"><input value={digits} inputMode="tel" maxLength={24} disabled={!!testCall}
            onChange={event=>setDigits(event.target.value.replace(/[^0-9*#]/g,''))}/></Field>
          <div className="softphone-keys" aria-label="Rehearsal keypad">
            {'123456789*0#'.split('').map(key=><Button key={key} aria-label={'Key '+key}
              disabled={!!testCall || digits.length>=24} onClick={()=>setDigits(digits+key)}>{key}</Button>)}
          </div>
          {testCall && <p role="status" className="settings-output">Simulated call to {testCall}</p>}
          <div className="flex flex-wrap gap-2">
            <Button disabled={!digits || !!testCall} onClick={()=>setDigits(digits.slice(0,-1))}>Erase</Button>
            <Button disabled={!digits} onClick={()=>setTestCall(testCall?'':digits)}>{testCall?'End simulated call':'Simulate call'}</Button>
          </div>
        </>}
        <div className="flex flex-wrap gap-2">
          <Button type="submit" variant="primary">{connected ? 'End rehearsal' : 'Simulate connection'}</Button>
          {training && !extension && !connected && <Button onClick={()=>setTraining(false)}>Close keypad</Button>}
        </div>
      </form>}
  </div>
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
