import { useQuery } from '@tanstack/react-query'
import { useWorkspace } from '../../workspace-context'
import type { CustomRole } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

export const platformRolesPath = '/api/v1/identity/roles'

export interface CustomPlatformRole {
  role: CustomRole
  name: string
  active_users: number
  can_delete: boolean
  permissions: string[]
}

export function usePlatformRoles(enabled = true) {
  const { session } = useWorkspace()
  return useQuery({
    queryKey: ['identity', 'platform-roles', session?.id],
    enabled: enabled && !!session?.permissions.includes('identity.roles.read'),
    queryFn: ({ signal }) => readDirectory<CustomPlatformRole>(platformRolesPath, signal),
  })
}
