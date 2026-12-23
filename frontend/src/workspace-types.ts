import type { ComponentType } from 'react'
import type { LucideIcon } from 'lucide-react'

export const platformRoles = ['admin', 'super_admin', 'agent', 'team_lead'] as const
type BuiltInRole = (typeof platformRoles)[number]
export type CustomRole = `custom:${number}`
export type PlatformRole = BuiltInRole | CustomRole
export const platformRoleLabels: Record<BuiltInRole, string> = { admin: 'Admin', super_admin: 'Super Admin', agent: 'Agent', team_lead: 'Team Lead' }

/** A Team Lead opens only these pages (in their own campaigns): dashboard, live monitoring, users, call history and the timeclock. */
export const teamLeadPages = ['/', '/monitoring', '/identity/users', '/call-history', '/time-clock']

/**
 * The three working roles only show their own modules, even where a page would open on a broad permission.
 * QA lists what it may open; Campaign Admin and Operations Admin list the pages that stay hidden from them.
 */
const roleOnly: Record<string, (path: string) => boolean> = {
  qa: (path) => ['/', '/access', '/agents', '/qa-reviews', '/recordings', '/call-history', '/reports', '/callbacks'].includes(path) || path.startsWith('/report-'),
}
const roleHidden: Record<string, string[]> = {
  'campaign admin': ['/phones', '/carriers', '/organizations', '/organization-structure', '/time-clock', '/administration', '/settings', '/foundation', '/roles', '/api-keys', '/security'],
  'operations admin': ['/organizations', '/organization-structure', '/administration', '/settings', '/foundation'],
}
export function roleAllowsPage(user: { role: string; role_name?: string } | null | undefined, path: string) {
  if (!user || !user.role.startsWith('custom:')) return true
  const key = (user.role_name ?? '').trim().toLowerCase()
  if (roleOnly[key]) return roleOnly[key](path)
  if (key === 'campaign admin' && path.startsWith('/admin-')) return false   // the telephony admin screens (carriers.read is only for the campaign screens)
  return !(roleHidden[key] ?? []).includes(path)
}

export function isCustomRole(role: string): role is CustomRole {
  return role.startsWith('custom:')
}

export function customRoleLabel(name: string) {
  const key = name.toLowerCase().replace(/[ ._-]+/g, '')
  return platformRoles.some(role => role.replace('_', '') === key) ? name + ' (custom Softphone)' : name
}

export function platformRoleLabel(user: Pick<SessionUser, 'role' | 'role_name'>) {
  return isCustomRole(user.role) ? customRoleLabel(user.role_name ?? 'Custom role') : platformRoleLabels[user.role]
}

export interface WorkspacePage {
  path: string
  title: string
  group: string
  icon: LucideIcon
  authenticated?: boolean
  permission?: string
  requiresOrg?: boolean
  Component: ComponentType
}

export interface SessionUser {
  id: number
  name: string
  email: string
  role: PlatformRole
  role_name?: string
  restricted_access: boolean
  status?: 'active' | 'inactive' | 'suspended'
  level?: number
  level_name?: string
  permissions: string[]
}

export interface Organization {
  permissions?: string[]
  id: number
  name: string
  role: string
}
