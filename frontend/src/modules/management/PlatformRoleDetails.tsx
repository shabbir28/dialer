import type { ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import { PageHeader, Tabs } from '../../ui'
import { customRoleLabel, isCustomRole, type PlatformRole } from '../../workspace-types'
import { dialerPermissions } from '../agents/agent-permissions'

export interface RoleRecord {
  role: PlatformRole
  name: string
  active_users: number | null
  can_delete: boolean
  permissions?: string[]
}

export function displayRole(record: RoleRecord) {
  return isCustomRole(record.role) ? customRoleLabel(record.name) : record.name
}

export function portalName(role: PlatformRole) {
  if (role === 'agent') return 'Agent portal'
  return isCustomRole(role) ? 'Softphone' : 'Admin portal'
}

const sections = ['Overview', 'Pages & menu', 'Data', 'Reports', 'Campaigns'] as const
type Section = (typeof sections)[number]
type Policy = Record<Exclude<Section, 'Overview'>, [string, string][]>

function policyFor(role: PlatformRole, extras: string[] = []): Policy {
  if (role === 'agent') return {
    'Pages & menu': [['Agent portal', 'Allowed'], ['Administration and settings', 'Restricted']],
    Data: [['Extension', 'Own assigned extension'], ['Call history', 'Personal simulated calls, subject to user group permissions'],
      ['Users, leads, recordings and API keys', 'Restricted']],
    Reports: [['Personal activity', 'Available when the group allows call history'], ['Operations reports and exports', 'Restricted']],
    Campaigns: [['Campaign records and configuration', 'Restricted']],
  }
  if (isCustomRole(role)) return {
    'Pages & menu': [['Softphone', 'Allowed'], ['Agent portal and administration', 'Restricted']],
    Data: [['Extension and call history', 'Own records in assigned workspaces'], ['Extra permissions', extras.length ? extras.join(', ') : 'None']],
    Reports: [['Operations reports and exports', extras.includes('reports.read') ? 'View only' : 'Restricted']],
    Campaigns: [['Campaign records and configuration', extras.some(item => item.startsWith('campaigns.')) ? 'Per the extra permissions' : 'Restricted']],
  }
  const superAdmin = role === 'super_admin'
  return {
    'Pages & menu': [['Administration', 'Allowed'], ['Settings', superAdmin ? 'Full settings access' : 'Dispositions only']],
    Data: [['User management', superAdmin ? 'Manage platform accounts and roles' : 'Create Agents and custom-role users in managed workspaces'],
      ['Workspace records', 'Subject to organization membership and resource permissions']],
    Reports: [['Operational reports', 'Available within authorized workspaces']],
    Campaigns: [['Campaign records and configuration', 'Subject to workspace permissions']],
  }
}

export function PlatformRoleDetails({ record, canReadGroups, actions }: { record: RoleRecord; canReadGroups: boolean; actions?: ReactNode }) {
  const [params, setParams] = useSearchParams()
  const section = sections.find(value => value === params.get('tab')) ?? 'Overview'
  const custom = isCustomRole(record.role)
  const portal = portalName(record.role)
  const description = record.role === 'agent' ? 'Agents use their own extension. Their user group controls the available call actions.'
    : custom ? 'Assigned users sign in to the Softphone in their workspace, plus any extra permissions below.'
    : 'Platform access and workspace permissions for ' + record.name + ' accounts.'
  const rows: [string, string][] = section === 'Overview'
    ? [['Portal', portal], ['Role type', custom ? 'Custom Softphone role' : 'Built-in role'],
      ['Active users', record.active_users?.toLocaleString() ?? 'Unavailable'], ['Role key', record.role]]
    : policyFor(record.role, record.permissions)[section]
  return <div className="page-stack">
    <Link className="text-link inline-flex items-center gap-1 self-start" to={{ search: '' }}><ArrowLeft size={14} />All roles</Link>
    <PageHeader title={displayRole(record)} description={description}>
      {record.role === 'agent' && canReadGroups && <Link className="btn btn-secondary" to="/admin/user-groups">Manage user groups</Link>}
      {actions}
    </PageHeader>
    <Tabs label="Role sections" tabs={sections.map(id => ({ id, label: id }))} value={section}
      onChange={id => {
        const next = new URLSearchParams(params)
        if (id === 'Overview') next.delete('tab')
        else next.set('tab', id)
        setParams(next, { replace: true })
      }} />
    <section className="panel" aria-label={section + ' permissions'}>
      <div className="panel-heading"><h2>{section}</h2></div>
      <dl className="divide-y divide-[var(--line)] px-4">
        {rows.map(([label, value]) => <div key={label} className="grid gap-1 py-2 sm:grid-cols-[minmax(10rem,1fr)_2fr]">
          <dt className="text-muted">{label}</dt><dd>{value}</dd>
        </div>)}
      </dl>
    </section>
    {record.role === 'agent' && section === 'Data' && <p className="text-muted">User groups control {dialerPermissions.map(([, label]) => label.toLowerCase()).join(', ')}.</p>}
    {custom && section === 'Overview' && <Link className="text-link self-start" to="?role=agent">View built-in Agent role</Link>}
  </div>
}
