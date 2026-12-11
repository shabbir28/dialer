import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Button, Select } from '../../ui'
import { readDirectory, type DirectoryRow } from '../organizations/directory'

export interface UserFilters { search: string; role: string; level: string; status: string; twoFactor: string; organization: string; team: string }
export const noFilters: UserFilters = { search: '', role: '', level: '', status: '', twoFactor: '', organization: '', team: '' }

/** The query string the users endpoint understands; empty choices are left out. */
export function filterQuery(filters: UserFilters) {
  const params = new URLSearchParams()
  const map: [keyof UserFilters, string][] = [['search', 'search'], ['role', 'role'], ['level', 'level'], ['status', 'status'], ['twoFactor', 'two_factor'], ['organization', 'organization_id'], ['team', 'team_id']]
  for (const [key, name] of map) if (filters[key].trim()) params.set(name, filters[key].trim())
  return params
}

const any = (label: string) => ({ value: '', label })
const roles = [any('Any role'), { value: 'super_admin', label: 'Super Admin' }, { value: 'admin', label: 'Admin' }, { value: 'auditor', label: 'Auditor' }, { value: 'agent', label: 'Agent' }, { value: 'custom', label: 'Custom role' }]
const levels = [any('Any level'), ...Array.from({ length: 9 }, (_, index) => ({ value: String(index + 1), label: 'Level ' + (index + 1) }))]
const statuses = [any('Any status'), { value: 'active', label: 'Active' }, { value: 'suspended', label: 'Suspended' }, { value: 'inactive', label: 'Not active' }]
const factors = [any('Any two-factor'), { value: 'yes', label: 'Two-factor on' }, { value: 'no', label: 'Two-factor off' }]

/** Filters for the users list. Every choice is applied by the server, so paging stays correct. */
export function UserFilterBar({ value, onChange }: { value: UserFilters; onChange: (next: UserFilters) => void }) {
  const [text, setText] = useState(value.search)
  const set = (patch: Partial<UserFilters>) => onChange({ ...value, ...patch })
  const organizations = useQuery({ queryKey: ['identity', 'filter-organizations'], queryFn: ({ signal }) => readDirectory<DirectoryRow>('/api/v1/organizations', signal) })
  const teams = useQuery({
    queryKey: ['identity', 'filter-teams', value.organization], enabled: value.organization !== '',
    queryFn: ({ signal }) => readDirectory<DirectoryRow>('/api/v1/organizations/' + value.organization + '/teams', signal),
  })
  const active = Object.values(value).some(Boolean)
  return <form className="flex flex-wrap items-end gap-2" role="search" aria-label="Filter users" onSubmit={event => { event.preventDefault(); set({ search: text }) }}>
    <input type="search" aria-label="Search name or email" placeholder="Search name or email" value={text} maxLength={100} onChange={event => setText(event.target.value)} />
    <Button type="submit">Search</Button>
    <Select label="Role" value={value.role} items={roles} onChange={role => set({ role })} />
    <Select label="Level" value={value.level} items={levels} onChange={level => set({ level })} />
    <Select label="Status" value={value.status} items={statuses} onChange={status => set({ status })} />
    <Select label="Two-factor" value={value.twoFactor} items={factors} onChange={twoFactor => set({ twoFactor })} />
    <Select label="Workspace" value={value.organization} items={[any('Any workspace'), ...(organizations.data ?? []).map(row => ({ value: String(row.id), label: row.name }))]}
      onChange={organization => set({ organization, team: '' })} />
    {value.organization !== '' && <Select label="User group" value={value.team} items={[any('Any user group'), ...(teams.data ?? []).map(row => ({ value: String(row.id), label: row.name }))]}
      onChange={team => set({ team })} />}
    {active && <Button onClick={() => { setText(''); onChange(noFilters) }}>Clear filters</Button>}
  </form>
}
