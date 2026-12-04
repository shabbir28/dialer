import type { ComponentType } from 'react'
import type { LucideIcon } from 'lucide-react'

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
  role: string
  permissions: string[]
}

export interface Organization {
  permissions?: string[]
  id: number
  name: string
  role: string
}
