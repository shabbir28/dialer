import type { WorkspacePage } from './workspace-types'

const modules = import.meta.glob<{ default: WorkspacePage[] }>('./modules/*/workspace.tsx', { eager: true })
export const modulePages = Object.values(modules).flatMap((module) => module.default)
