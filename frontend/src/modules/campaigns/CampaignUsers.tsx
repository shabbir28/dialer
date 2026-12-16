import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Eye } from 'lucide-react'
import { Modal, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { useCampaignAssignments } from '../management/CampaignAccess'
import type { CampaignRow } from '../configuration-review/CampaignWorkspace'
import './campaign-users.css'

type Person = { id: number; name: string; email: string; role: string; active: boolean }

const ROLE: Record<string, string> = { super_admin: 'Super Admin', admin: 'Admin', team_lead: 'Team Lead', agent: 'Agent' }
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join('') || '?'

/** The eye button of a campaign row: opens the list of members this campaign (or group) is assigned to. */
export function CampaignUsersButton({ row, rows }: { row: CampaignRow; rows: CampaignRow[] }) {
  const { session } = useWorkspace()
  const [open, setOpen] = useState(false)
  if (!session?.permissions.includes('identity.users.read')) return <span className="cu-none" aria-hidden="true">—</span>
  return (
    <>
      <button type="button" className="cu-eye" aria-label={'View users of ' + row.name} title="View users" onClick={() => setOpen(true)}><Eye size={15} aria-hidden="true" /></button>
      {open && <CampaignUsersDialog row={row} rows={rows} onClose={() => setOpen(false)} />}
    </>
  )
}

function CampaignUsersDialog({ row, rows, onClose }: { row: CampaignRow; rows: CampaignRow[]; onClose: () => void }) {
  const assignments = useCampaignAssignments()
  const users = useQuery({ queryKey: ['identity', 'users-vici', 'campaign-users'], queryFn: ({ signal }) => readDirectory<Person>('/api/v1/identity/users', signal) })
  const groups = rows.filter((r) => r.parent_id === row.id)
  const parent = rows.find((r) => r.id === row.parent_id)
  const everyone = users.data ?? []
  const idsOf = (campaign: number) => new Set((assignments.data ?? []).filter((a) => a.campaign_id === campaign).map((a) => a.user_id))
  const direct = idsOf(row.id)
  const people = (ids: Set<number>) => everyone.filter((u) => ids.has(u.id) && u.role !== 'super_admin')
  const admins = everyone.filter((u) => u.role === 'super_admin' && u.active)
  const loading = assignments.isPending || users.isPending
  // A member assigned to a group is listed under that group, unless the whole campaign is already theirs.
  const viaGroups = groups.map((g) => ({ group: g, list: people(idsOf(g.id)).filter((u) => !direct.has(u.id)) })).filter((x) => x.list.length > 0)
  const count = people(direct).length + viaGroups.reduce((n, x) => n + x.list.length, 0)
  return (
    <Modal title={'Users · ' + row.name} onClose={onClose}>
      <div className="cu">
        <p className="cu-sub">{parent ? 'Group of ' + parent.name : groups.length ? 'Campaign with ' + groups.length + ' group' + (groups.length === 1 ? '' : 's') : 'Campaign'}
          <span className="cu-count">{loading ? '…' : count + (count === 1 ? ' user' : ' users')}</span></p>
        {loading ? <Skeleton /> : assignments.isError || users.isError ? <p className="cu-empty" role="alert">The users could not be loaded.</p> : (
          <>
            <UserList title={parent ? 'Assigned to this group' : 'Assigned to this campaign'} list={people(direct)} empty={parent ? 'Nobody is assigned to this group yet.' : 'Nobody is assigned to this campaign yet.'} />
            {viaGroups.map(({ group, list }) => <UserList key={group.id} title={'Through group · ' + group.name} list={list} />)}
            {admins.length > 0 && <p className="cu-note">{admins.map((a) => a.name).join(', ')} {admins.length === 1 ? 'is a Super Admin and sees' : 'are Super Admins and see'} every campaign.</p>}
          </>
        )}
      </div>
    </Modal>
  )
}

function UserList({ title, list, empty }: { title: string; list: Person[]; empty?: string }) {
  if (!list.length && !empty) return null
  return (
    <section className="cu-block">
      <h3>{title}<span>{list.length}</span></h3>
      {list.length === 0 ? <p className="cu-empty">{empty}</p> : (
        <ul>{list.map((u) => (
          <li key={u.id} className={u.active ? '' : 'off'}>
            <i aria-hidden="true">{initials(u.name)}</i>
            <span className="cu-who"><b>{u.name}</b><small>{u.email}</small></span>
            <em>{ROLE[u.role] ?? u.role}</em>
          </li>
        ))}</ul>
      )}
    </section>
  )
}
