import type { ComponentType } from 'react'
import type { LucideIcon } from 'lucide-react'

export const platformRoles = ['admin', 'super_admin', 'agent', 'team_lead'] as const
type BuiltInRole = (typeof platformRoles)[number]
export type CustomRole = `custom:${number}`
export type PlatformRole = BuiltInRole | CustomRole
export const platformRoleLabels: Record<BuiltInRole, string> = { admin: 'Admin', super_admin: 'Super Admin', agent: 'Agent', team_lead: 'Team Lead' }

/** A Team Lead opens only these pages (in their own campaigns): dashboard, live monitoring, users, call history and the timeclock. */
export const teamLeadPages = ['/', '/monitoring', '/identity/users', '/call-history', '/time-clock']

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
