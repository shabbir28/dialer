import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Building2, Layers, Plus } from 'lucide-react'
import { DataTable, type Column } from '../../DataTable'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { labels, readDirectory, type DirectoryRow, type DirectoryTab } from './directory'
import { OrganizationSettings } from './settings'
import { AgentGroupEditor, callRouting, type CampaignChoice, type NumberChoice, type UserGroup } from './AgentGroupEditor'
import { BulkGroupChange } from './BulkGroupChange'
import { CampaignUserGroups } from '../campaigns/CampaignsModule'

type Section = 'branches' | 'teams' | 'memberships' | 'settings'
interface Edit {
  kind: 'create' | 'edit' | 'delete'
  row?: DirectoryRow
}
const titles = {
  organizations: 'Organizations',
  branches: 'Branches',
  teams: 'Teams',
  memberships: 'Members',
}
const sections: { id: Section; label: string }[] = [
  { id: 'branches', label: 'Branches' },
  { id: 'teams', label: 'Teams' },
  { id: 'memberships', label: 'Members' },
  { id: 'settings', label: 'Settings' },
]

function StructurePage() {
  const [tab, setTab] = useState<Section>('branches')
  const { orgId, organizations, session } = useWorkspace()
  const canReadSettings = session?.permissions.includes('settings.read') === true
  const selectedTab = tab === 'settings' && !canReadSettings ? 'branches' : tab
  const active = organizations.find((row) => row.id === orgId)
  if (!active)
    return (
      <EmptyState title="Select an organization">Choose a workspace to inspect its structure.</EmptyState>
    )
  return (
    <>
      <PageHeader title="Organization structure" description={active.name} />
      <Tabs label="Organization structure" tabs={sections.filter(section => section.id !== 'settings' || canReadSettings)} value={selectedTab} onChange={setTab} />
      {selectedTab === 'settings' ? (
        <OrganizationSettings
          key={active.id}
          id={active.id}
          canEdit={session?.permissions.includes('organizations.manage') === true && active.role !== 'viewer'}
        />
      ) : (
        <Directory key={active.id + selectedTab} tab={selectedTab} parent={active.id} role={active.role} />
      )}
    </>
  )
}

function OrganizationPage() {
  return (
    <>
      <PageHeader title="Organizations" description="Manage the workspaces you belong to" />
      <Directory tab="organizations" />
    </>
  )
}

function UserGroups() {
  const {orgId,organizations}=useWorkspace()
  const scope=organizations.find(item=>item.id===orgId)
  const [bulk,setBulk]=useState(false)
  const {session}=useWorkspace()
  return scope?<>
    <PageHeader title="User Groups" description="The user groups made inside each campaign. Pick a campaign to see only its user groups." />
    {session?.permissions.includes('campaigns.read')&&<CampaignUserGroups key={'groups:'+scope.id} orgId={scope.id}/>}
    <Directory key={scope.id} tab="teams" parent={scope.id} role={scope.role} groups/>
    <div className="mt-4"><Button onClick={()=>setBulk(!bulk)} aria-expanded={bulk}>Bulk Group Change</Button></div>
    {bulk&&<BulkGroupChange orgId={scope.id} canChange={scope.role==='owner'}/>}
  </>:
    <EmptyState title="Select an organization">Choose a workspace to see its user groups.</EmptyState>
}

function Directory({ tab, parent, role, groups=false }: { tab: DirectoryTab; parent?: number; role?: string; groups?:boolean }) {
  const { session, refreshOrganizations, notify, selectOrganization } = useWorkspace()
  const queryClient = useQueryClient()
  const [editing, setEditing] = useState<Edit | null>(null)
  const base = '/api/v1/organizations' + (parent ? '/' + parent + '/' + tab : '')
  const list = useQuery({
    queryKey: ['directory', base],
    queryFn: ({ signal }) => readDirectory<UserGroup>(base, signal),
  })
  const secondary = tab === 'teams' ? 'branches' : tab === 'memberships' ? 'teams' : null
  const choicesPath = '/api/v1/organizations/' + parent + '/' + secondary
  const choices = useQuery({
    queryKey: ['directory', choicesPath],
    enabled: secondary !== null && !groups,
    queryFn: ({ signal }) => readDirectory<DirectoryRow>(choicesPath, signal),
  })
  const membersPath='/api/v1/organizations/'+parent+'/memberships'
  const members=useQuery({queryKey:['directory',membersPath],enabled:groups,
    queryFn:({signal})=>readDirectory<DirectoryRow>(membersPath,signal)})
  const campaignsPath='/api/v1/organizations/'+parent+'/campaigns'
  const campaigns=useQuery({queryKey:['directory',campaignsPath],enabled:groups&&session?.permissions.includes('campaigns.read')===true,
    queryFn:({signal})=>readDirectory<CampaignChoice>(campaignsPath,signal)})
  const numbersPath='/api/v1/organizations/'+parent+'/team-numbers'
  const numbers=useQuery({queryKey:['directory',numbersPath],enabled:groups,
    queryFn:({signal})=>apiRequest<NumberChoice[]>(numbersPath,{signal}).then(result=>result.data)})
  const canManage = session?.permissions.includes('organizations.manage') === true
  const canCreate =
    tab === 'organizations'
      ? session?.permissions.includes('organizations.create')
      : canManage && (role === 'owner' || (tab !== 'memberships' && role === 'manager'))
  const editable = (row: DirectoryRow) => (tab === 'organizations' ? canManage && row.role === 'owner' : canCreate)
  const columns: Column<UserGroup>[] = [{ id: 'name', label: groups?'Team':'Name', value: (row) => row.name }]
  const activeAgents = members.data?.filter(member => member.is_agent && member.active) ?? []
  if (groups) columns.push(
    { id: 'description', label: 'What it is for', value: row => row.description ?? '—' },
    { id: 'users', label: 'Users', value: row => members.data ? members.data.filter(member => member.team_id === row.id).length : '—' },
    { id: 'active', label: 'Active', value: row => members.data ? members.data.filter(member => member.team_id === row.id && member.active).length : '—' },
    { id: 'members', label: 'Agents', value: row => members.data ? activeAgents.filter(member => member.team_id === row.id).length : '—' },
    { id: 'campaign', label: 'Campaign', value: row => campaigns.data?.find(item => item.id === row.campaign_id)?.name ?? (row.campaign_id ? '#' + row.campaign_id : '—') },
    { id: 'numbers', label: 'Numbers', value: row => (row.dids ?? []).map(item => item.name + ' ' + item.number).join(', ') || '—',
      render: row => row.dids?.length ? <span>{row.dids.map(item => <span key={item.id} className="block"><strong>{item.name}</strong> <span className="text-muted">{item.number}</span></span>)}</span> : <span>—</span> },
    { id: 'routing', label: 'Routing', value: row => callRouting.find(([value]) => value === row.call_routing)?.[1] ?? '—' },
    { id: 'status', label: 'Status', value: row => row.active === false ? 'Inactive' : 'Active',
      render: row => <Status tone={row.active === false ? 'neutral' : 'good'}>{row.active === false ? 'Inactive' : 'Active'}</Status> },
  )
  if (tab === 'memberships' || tab === 'organizations')
    columns.push({
      id: 'role',
      label: 'Role',
      value: (row) => row.role ?? '',
      render: (row) => <Status>{row.role}</Status>,
    })
  if (secondary && !groups)
    columns.push({
      id: 'parent',
      label: secondary === 'branches' ? 'Branch' : 'Team',
      value: (row) => {
        const id = tab === 'teams' ? row.branch_id : row.team_id
        return id ? (choices.data?.find((option) => option.id === id)?.name ?? String(id)) : 'Unassigned'
      },
    })
  async function saved(kind: Edit['kind'], id: number) {
    setEditing(null)
    await queryClient.invalidateQueries({ queryKey: ['directory'] })
    if (tab === 'organizations' || tab === 'memberships') await refreshOrganizations()
    if (tab === 'organizations' && kind === 'create') selectOrganization(id)
    notify(labels[tab] + (kind === 'create' ? ' added' : kind === 'delete' ? ' removed' : ' updated'))
  }
  return (
    <section className={groups?'outbound-register':'space-y-4'}>
      {groups&&<div className="mt-6 flex flex-wrap items-end justify-between gap-3">
        <div><h2 className="text-lg font-semibold">Agent teams</h2><p className="text-muted">Assign agents to teams and control their dialer actions.</p></div>
        <div className="flex gap-2">
          <Button onClick={()=>{void list.refetch();void members.refetch()}} disabled={list.isFetching||members.isFetching}>Refresh</Button>
          {canCreate&&<Button variant="primary" onClick={()=>setEditing({kind:'create'})}>New team</Button>}
        </div>
      </div>}
      {groups && list.isSuccess && <RegisterSummary metrics={[
        { label: 'Teams', value: list.data.length },
        { label: 'Agents in a team', value: members.data ? activeAgents.filter(member => member.team_id !== null).length : '—' },
        { label: 'Active teams', value: list.data.filter(group => group.active !== false).length },
      ]} />}
      {!groups&&canCreate && (
        <div className="flex justify-end">
          <Button variant="primary" onClick={() => setEditing({ kind: 'create' })}>
            <Plus size={16} />
            Add {labels[tab].toLowerCase()}
          </Button>
        </div>
      )}
      {list.isLoading ? (
        <Skeleton label={'Loading ' + titles[tab]} />
      ) : list.isError ? (
        <ErrorState message={list.error.message} retry={() => void list.refetch()} />
      ) : (
        <DataTable
          title={groups?'Agent teams':titles[tab]} className={groups?'outbound-table':undefined}
          searchPlaceholder={groups?'Search group name or purpose':undefined}
          searchValue={groups ? row => `${row.name} ${row.description ?? ''}` : undefined}
          actionLabel={groups?row=>row.name:undefined}
          register={groups?{recordName:'group',emptyDescription:'Create a group, pick its campaign and numbers, then add its agents.',
            emptyAction:canCreate&&<Button onClick={()=>setEditing({kind:'create'})}>Add the first group</Button>}:undefined}
          rows={list.data ?? []}
          rowId={(row) => row.id}
          columns={columns}
          empty={groups?'No user groups':'No ' + titles[tab].toLowerCase() + ' in this directory'}
          actions={(row) => (
            <>
              {tab === 'organizations' && <Button onClick={() => selectOrganization(row.id)}>Select</Button>}
              {((tab==='teams'&&!groups)||tab==='memberships') && role==='owner' && session?.permissions.includes('identity.users.manage') &&
                <Link className="btn btn-secondary" to={'/admin/roles?'+(tab==='teams'?'group':'member')+'='+row.id}>Dialer permissions</Link>}
              {groups && !editable(row) && <Button onClick={() => setEditing({ kind: 'edit', row })}>View group</Button>}
              {editable(row) && (
                <>
                  <Button onClick={() => setEditing({ kind: 'edit', row })}>Edit</Button>
                  <Button disabled={groups && !!members.data?.some(member => member.team_id === row.id)}
                    title={groups ? 'Remove group after reassigning its members' : undefined}
                    onClick={() => setEditing({ kind: 'delete', row })}>Remove</Button>
                </>
              )}
            </>
          )}
        />
      )}
      {choices.isError && <ErrorState message={choices.error.message} retry={() => void choices.refetch()} />}
      {groups&&members.isError&&<ErrorState message={members.error.message} retry={()=>void members.refetch()}/>}
      {editing && (groups && editing.kind !== 'delete' ? (
        <AgentGroupEditor base={base} row={editing.row} campaigns={session?.permissions.includes('campaigns.read') ? (campaigns.data ?? []) : null} numbers={numbers.data ?? []} members={members.data ?? []}
          membersLoading={members.isPending} membersError={members.error?.message} canManage={!!canCreate}
          close={() => setEditing(null)} saved={saved} />
      ) : (
        <Editor
          tab={tab}
          groups={groups}
          base={base}
          edit={editing}
          choices={choices.data ?? []}
          close={() => setEditing(null)}
          saved={saved}
        />
      ))}
    </section>
  )
}

interface FormFields {
  name: string
  role: string
  team: string
  user: string
  branch: string
}
const orgName = z.string().trim().min(1).max(100)
const positiveId = z.coerce.number().int().positive().max(Number.MAX_SAFE_INTEGER)
const roleType = z.enum(['owner', 'manager', 'viewer'])

function Editor({
  tab,
  groups=false,
  base,
  edit,
  choices,
  close,
  saved,
}: {
  tab: DirectoryTab
  groups?:boolean
  base: string
  edit: Edit
  choices: DirectoryRow[]
  close: () => void
  saved: (kind: Edit['kind'], id: number) => Promise<void>
}) {
  const [error, setError] = useState('')
  const { register, handleSubmit } = useForm<FormFields>({
    defaultValues: {
      name: edit.row?.name ?? '',
      role: edit.row?.role ?? 'viewer',
      user: '',
      team: edit.row?.team_id?.toString() ?? '',
      branch: edit.row?.branch_id?.toString() ?? '',
    },
  })
  const mutation = useMutation({
    mutationFn: async (values: FormFields) => {
      let body: Record<string, unknown> = {}
      if (edit.kind !== 'delete') {
        if (tab === 'memberships') {
          body = {
            role: roleType.parse(values.role),
            team_id: values.team ? positiveId.parse(values.team) : null,
          }
          if (edit.kind === 'create') body.user_id = positiveId.parse(values.user)
        } else {
          body = { name: orgName.parse(values.name) }
          if (tab === 'teams') body.branch_id = positiveId.parse(values.branch)
        }
      }
      return apiRequest<DirectoryRow>(base + (edit.row ? '/' + edit.row.id : ''), {
        method: edit.kind === 'delete' ? 'DELETE' : edit.kind === 'edit' ? 'PATCH' : 'POST',
        ...(edit.kind === 'delete' ? {} : { body: JSON.stringify(body) }),
      })
    },
    onSuccess: (res) => saved(edit.kind, res.data.id),
    onError: (e) =>
      setError(e instanceof z.ZodError ? 'Check the required fields and selected values.' : e.message),
  })
  const action = edit.kind === 'create' ? 'Add' : edit.kind === 'edit' ? 'Edit' : 'Remove'
  return (
    <Modal
      title={groups?(edit.kind==='create'?'New user group':action+' user group'):action + ' ' + labels[tab].toLowerCase()}
      editor={groups&&edit.kind!=='delete'}
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form
        className="space-y-4"
        onSubmit={handleSubmit((data) => {
          setError('')
          mutation.mutate(data)
        })}
      >
        {edit.kind === 'delete' ? (
          <p>{'Remove ' + edit.row?.name + ' from this directory?'}</p>
        ) : (
          <>
            {tab !== 'memberships' && (
              <Field label="Name">
                <input required maxLength={100} {...register('name')} />
              </Field>
            )}
            {tab === 'teams' && (
              <Field label="Branch">
                <select {...register('branch')} required>
                  <option value="">Select a branch</option>
                  {choices.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
            )}
            {tab === 'memberships' && (
              <>
                {edit.kind === 'create' && (
                  <Field label="User ID">
                    <input type="number" min={1} required {...register('user')} />
                  </Field>
                )}
                <Field label="Role">
                  <select {...register('role')}>
                    {['viewer', 'manager', 'owner'].map((r) => (
                      <option key={r} value={r}>
                        {r}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Team">
                  <select {...register('team')}>
                    <option value="">Unassigned</option>
                    {choices.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                </Field>
              </>
            )}
          </>
        )}
        {error && <ErrorState message={error} />}
        <div className="flex justify-end gap-2">
          <Button onClick={close} disabled={mutation.isPending}>
            Cancel
          </Button>
          <Button
            variant={edit.kind === 'delete' ? 'danger' : 'primary'}
            type="submit"
            disabled={mutation.isPending}
          >
            {mutation.isPending ? 'Saving…' : edit.kind === 'delete' ? 'Remove' : groups&&edit.kind==='create'?'Create group':'Save'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

export default [
  {path:'/user-groups',title:'User Groups',group:'Access',icon:Layers,authenticated:true,requiresOrg:true,
    permission:'organizations.read',Component:UserGroups},
  {
    path: '/organizations',
    title: 'Organizations',
    group: 'Administration',
    icon: Building2,
    authenticated: true,
    permission: 'organizations.read',
    Component: OrganizationPage,
  },
  {
    path: '/organization-structure',
    title: 'Organization structure',
    group: 'Administration',
    icon: Layers,
    authenticated: true,
    permission: 'organizations.read',
    requiresOrg: true,
    Component: StructurePage,
  },
] satisfies WorkspacePage[]
