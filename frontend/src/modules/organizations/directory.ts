import { apiRequest } from '../../workspace-api'

export type DirectoryTab = 'organizations' | 'branches' | 'teams' | 'memberships'
export type Role = 'owner' | 'manager' | 'viewer'
export interface DirectoryRow {
  id: number
  name: string
  role?: Role
  branch_id?: number
  team_id?: number | null
  active?: boolean
  is_agent?: boolean
}
export interface OrgSettings {
  version: number
  timezone: string
  week_start: 'monday' | 'sunday'
  changed_at: string | null
}

export async function readDirectory<T>(path: string, signal: AbortSignal): Promise<T[]> {
  const records: T[] = []
  let page = 1
  while (true) {
    const result = await apiRequest<T[]>(path + (path.includes('?') ? '&' : '?') + 'per_page=100&page=' + page, { signal })
    if (!Array.isArray(result.data) || result.meta.page !== page || typeof result.meta.total !== 'number') {
      throw new Error('The directory returned an unexpected page.')
    }
    records.push(...result.data)
    if (result.data.length === 0 || page * 100 >= result.meta.total) return records
    page++
  }
}

export const labels: Record<DirectoryTab, string> = {
  organizations: 'Organization',
  branches: 'Branch',
  teams: 'Team',
  memberships: 'Member',
}
