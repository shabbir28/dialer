import { useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Filter, List, ListChecks, ScrollText, UserCog, Users, UsersRound, type LucideIcon } from 'lucide-react'
import { ErrorState, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import type { NativeView } from './menu'

/** Where a MODIFY / STATS / STATUS / TIME link goes: a page of this app, or nothing when the page does not exist. */
export type Go = (target: { label: string; path?: string }) => void

interface Member { id: number; name: string; role?: string; team_id?: number | null; active?: boolean; is_agent?: boolean }
interface Team { id: number; name: string }
interface Register { id: number; name: string; version?: number; fields: Record<string, string | number | boolean | null | undefined> }
interface Campaign {
  id: number; name: string; parent_id?: number | null; archived_at?: string | null; current_version?: unknown
  configuration?: { options?: Record<string, unknown>; published_options?: Record<string, unknown>; published_state?: 'active' | 'paused' | null }
}
interface LeadList { id: number; name: string; summary?: { leads: number; active: boolean | null; archived?: boolean; description?: string | null; timezone?: string | null; campaign?: string | null } }

const base = (org: number | string) => '/api/v1/organizations/' + org
const yn = (value: unknown) => (value === false || value === 'No' || value === 'no' ? 'N' : 'Y')
const dash = (value: unknown) => (value === undefined || value === null || value === '' ? '—' : String(value))
/** User levels run 1-8 (1 Agent, 2-3 Team Lead, 4 QA, 5 Campaign Admin, 6 Operations Admin, 7 Admin, 8 Super Admin); the app's roles map onto them. */
const level = (member: Member & { level?: number }) => member.level ?? (member.role === 'owner' ? 7 : member.role === 'manager' ? 6 : member.is_agent ? 1 : 2)

function useRows<T>(key: string, path: string) {
  const { orgId } = useWorkspace()
  return useQuery({ queryKey: ['vd', key, orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<T>(base(orgId!) + path, signal) })
}

function Head({ icon: Icon, title, extra }: { icon: LucideIcon; title: string; extra?: ReactNode }) {
  return <h1 className="vd-head vd-listhead"><Icon size={40} aria-hidden="true" /><span>{title}:{extra}</span></h1>
}

interface Column<T> { head: string; cell: (row: T) => ReactNode; align?: 'center' }

function Table<T extends { id: number }>({ rows, columns, empty }: { rows: T[]; columns: Column<T>[]; empty: string }) {
  return <table className="vd-table">
    <thead><tr>{columns.map(column => <th key={column.head} className={column.align}>{column.head}</th>)}</tr></thead>
    <tbody>
      {rows.length === 0 && <tr className="vd-empty"><td colSpan={columns.length}>{empty}</td></tr>}
      {rows.map(row => <tr key={row.id}>{columns.map(column => <td key={column.head} className={column.align}>{column.cell(row)}</td>)}</tr>)}
    </tbody>
  </table>
}

function Link({ go, label, path, children }: { go: Go; label: string; path?: string; children: ReactNode }) {
  return <button type="button" className="vd-link" onClick={() => go({ label, path })}>{children}</button>
}

function State({ query, children }: { query: { isPending: boolean; isError: boolean; error: Error | null; refetch: () => unknown }; children: ReactNode }) {
  if (query.isPending) return <Skeleton variant="table" />
  if (query.isError) return <ErrorState message={query.error?.message ?? 'This list could not be loaded.'} retry={() => void query.refetch()} />
  return <>{children}</>
}

function UsersListing({ go }: { go: Go }) {
  const members = useRows<Member>('members', '/memberships')
  const teams = useRows<Team>('teams', '/teams')
  const group = new Map((teams.data ?? []).map(team => [team.id, team.name]))
  const [all, setAll] = useState(true)
  const rows = (members.data ?? []).filter(member => all || member.active !== false)
  return <>
    <Head icon={Users} title="USER LISTINGS" extra={<button type="button" className="vd-mini" onClick={() => setAll(value => !value)}>{all ? 'show only active users' : 'show all users'}</button>} />
    <State query={members}>
      <Table rows={rows} empty="No users found." columns={[
        { head: 'USER ID', cell: row => <Link go={go} label="Add A New User" path="/identity/users">{row.id}</Link> },
        { head: 'FULL NAME', cell: row => row.name },
        { head: 'LEVEL', cell: level },
        { head: 'GROUP', cell: row => (row.team_id ? group.get(row.team_id) ?? '—' : '---ALL---') },
        { head: 'ACTIVE', cell: row => yn(row.active) },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New User" path="/identity/users">MODIFY</Link> },
        { head: 'STATS', cell: () => <Link go={go} label="User Stats" path="report:agent-calls">STATS</Link> },
        { head: 'STATUS', cell: () => <Link go={go} label="User Status" path="/monitoring">STATUS</Link> },
        { head: 'TIME', cell: () => <Link go={go} label="Time Sheet">TIME</Link> },
      ]} />
    </State>
  </>
}

function campaignState(row: Campaign) {
  const published = row.configuration?.published_state
  return published === 'active' ? 'Y' : 'N'
}
const options = (row: Campaign) => (row.current_version ? row.configuration?.published_options : row.configuration?.options) ?? {}

function CampaignsListing({ go }: { go: Go }) {
  const campaigns = useRows<Campaign>('campaigns', '/campaigns')
  const [active, setActive] = useState(false)
  const rows = (campaigns.data ?? []).filter(row => !row.archived_at && (!active || campaignState(row) === 'Y'))
  return <>
    <Head icon={ListChecks} title="CAMPAIGN LISTINGS" extra={<button type="button" className="vd-mini" onClick={() => setActive(value => !value)}>{active ? 'show all campaigns' : 'show only active campaigns'}</button>} />
    <State query={campaigns}>
      <Table rows={rows} empty="No campaigns found." columns={[
        { head: 'CAMPAIGN ID', cell: row => <Link go={go} label="Add A New Campaign" path="/campaigns">{row.id}</Link> },
        { head: 'NAME', cell: row => row.name },
        { head: 'ACTIVE', cell: campaignState },
        { head: 'GROUP', cell: () => '---ALL---' },
        { head: 'DIAL METHOD', cell: row => dash(options(row).dial_mode) },
        { head: 'LEVEL', cell: row => dash(options(row).dial_level) },
        { head: 'LEAD ORDER', cell: row => dash(options(row).lead_order) },
        { head: 'HOPPER', cell: row => dash(options(row).hopper_target) },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New Campaign" path="/campaigns">MODIFY</Link> },
      ]} />
    </State>
  </>
}

function ListsListing({ go }: { go: Go }) {
  const lists = useRows<LeadList>('lists', '/lead-lists')
  return <>
    <Head icon={List} title="LIST LISTINGS" />
    <State query={lists}>
      <Table rows={(lists.data ?? []).filter(row => !row.summary?.archived)} empty="No lists found." columns={[
        { head: 'LIST ID', cell: row => <Link go={go} label="Add A New List" path="/leads">{row.id}</Link> },
        { head: 'LIST NAME', cell: row => row.name },
        { head: 'DESCRIPTION', cell: row => dash(row.summary?.description) },
        { head: 'LEADS COUNT', cell: row => row.summary?.leads ?? 0 },
        { head: 'CALL TIME', cell: row => dash(row.summary?.timezone) },
        { head: 'ACTIVE', cell: row => yn(row.summary?.active) },
        { head: 'CAMPAIGN', cell: row => dash(row.summary?.campaign) },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New List" path="/leads">MODIFY</Link> },
      ]} />
    </State>
  </>
}

function ScriptsListing({ go }: { go: Go }) {
  const scripts = useRows<Register>('scripts', '/configuration/agent-scripts')
  return <>
    <Head icon={ScrollText} title="SCRIPTS LISTINGS" />
    <State query={scripts}>
      <Table rows={scripts.data ?? []} empty="No scripts found." columns={[
        { head: 'SCRIPT ID', cell: row => <Link go={go} label="Add A New Script" path="/agent-scripts">{row.id}</Link> },
        { head: 'SCRIPT NAME', cell: row => row.name },
        { head: 'ACTIVE', cell: row => yn(row.fields.offered) },
        { head: 'ADMIN GROUP', cell: () => '---ALL---' },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New Script" path="/agent-scripts">MODIFY</Link> },
      ]} />
    </State>
  </>
}

function FiltersListing({ go }: { go: Go }) {
  const filters = useRows<Register>('filters', '/configuration/lead-filters')
  return <>
    <Head icon={Filter} title="LEAD FILTER LISTINGS" />
    <State query={filters}>
      <Table rows={filters.data ?? []} empty="No filters found." columns={[
        { head: 'FILTER ID', cell: row => <Link go={go} label="Add A New Filter" path="/lead-filters">{row.id}</Link> },
        { head: 'FILTER NAME', cell: row => row.name },
        { head: 'DESCRIPTION', cell: row => dash(row.fields.description) },
        { head: 'ACTIVE', cell: row => yn(row.fields.active) },
        { head: 'ADMIN GROUP', cell: () => '---ALL---' },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New Filter" path="/lead-filters">MODIFY</Link> },
      ]} />
    </State>
  </>
}

function GroupsListing({ go }: { go: Go }) {
  const teams = useRows<Team>('teams', '/teams')
  const members = useRows<Member>('members', '/memberships')
  const count = (team: Team, onlyActive: boolean) => (members.data ?? []).filter(member => member.team_id === team.id && (!onlyActive || member.active !== false)).length
  return <>
    <Head icon={UsersRound} title="USER GROUPS LISTINGS" />
    <State query={teams}>
      <Table rows={teams.data ?? []} empty="No user groups found." columns={[
        { head: 'USER GROUP', cell: row => <Link go={go} label="Add A New User Group" path="/user-groups">{row.name}</Link> },
        { head: 'GROUP NAME', cell: row => row.name },
        { head: 'USERS', cell: row => count(row, false) },
        { head: 'ACTIVE', cell: row => count(row, true) },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add A New User Group" path="/user-groups">MODIFY</Link> },
      ]} />
    </State>
  </>
}

function RemoteListing({ go }: { go: Go }) {
  const agents = useRows<Register>('remote', '/configuration/remote-agents')
  return <>
    <Head icon={UserCog} title="REMOTE AGENTS LISTINGS" />
    <State query={agents}>
      <Table rows={agents.data ?? []} empty="No remote agents found." columns={[
        { head: 'USER', cell: row => <Link go={go} label="Add New Remote Agents" path="/remote-agents">{row.name}</Link> },
        { head: 'LINES', cell: row => dash(row.fields.lines) },
        { head: 'SERVER', cell: row => dash(row.fields.endpoint) },
        { head: 'CONF-EXTEN', cell: row => dash(row.fields.answer_target) },
        { head: 'GROUP', cell: () => 'NONE' },
        { head: 'STATUS', cell: row => (yn(row.fields.active) === 'Y' ? 'ACTIVE' : 'INACTIVE') },
        { head: 'CAMPAIGN', cell: row => dash(row.fields.campaign_id) },
        { head: 'MODIFY', cell: () => <Link go={go} label="Add New Remote Agents" path="/remote-agents">MODIFY</Link> },
      ]} />
    </State>
  </>
}

const views: Record<NativeView, (props: { go: Go }) => ReactNode> = {
  users: UsersListing, campaigns: CampaignsListing, lists: ListsListing, scripts: ScriptsListing, filters: FiltersListing, groups: GroupsListing, remote: RemoteListing,
}

export function NativeListing({ view, go }: { view: NativeView; go: Go }) {
  const Listing = views[view]
  return <Listing go={go} />
}
