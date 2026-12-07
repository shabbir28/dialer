import type { ComponentType } from 'react'
import type { LucideIcon } from 'lucide-react'

export const platformRoles = ['admin', 'super_admin'] as const
export type PlatformRole = (typeof platformRoles)[number]
export const platformRoleLabels: Record<PlatformRole, string> = { admin: 'Admin', super_admin: 'Super Admin' }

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
  restricted_access: boolean
  permissions: string[]
}

export interface Organization {
  permissions?: string[]
  id: number
  name: string
  role: string
}
