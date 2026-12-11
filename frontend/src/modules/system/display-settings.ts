import { useQuery } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

export interface DisplaySettings { admin_records_per_page: number; hide_label_in_call_logs: boolean; callback_time_24hour: boolean; labels: Record<string, string> }
const none: DisplaySettings = { admin_records_per_page: 0, hide_label_in_call_logs: true, callback_time_24hour: false, labels: {} }

/** The few system settings every signed-in screen may use (page size, renamed fields). Falls back to the defaults while loading. */
export function useDisplaySettings(): DisplaySettings {
  const { session } = useWorkspace()
  const query = useQuery({
    queryKey: ['display-settings', session?.id], enabled: !!session, staleTime: 60_000,
    queryFn: async ({ signal }) => (await apiRequest<DisplaySettings>('/api/v1/auth/display-settings', { signal })).data,
  })
  return query.data ?? none
}

/** The screen's own name for a field unless the system settings renamed it. */
export const relabel = (settings: DisplaySettings, key: string, fallback: string) => settings.labels[key] ?? fallback
