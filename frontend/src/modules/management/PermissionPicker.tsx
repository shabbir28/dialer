import { useQuery } from '@tanstack/react-query'
import { ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'

interface Grantable { key: string; label: string; group: string; sensitive: boolean }

/** Checkbox list of what a custom role may be given, grouped, with the sensitive ones marked. */
export function PermissionPicker({ value, onChange }: { value: string[]; onChange: (next: string[]) => void }) {
  const catalog = useQuery({ queryKey: ['identity', 'permission-catalog'], staleTime: 300_000, queryFn: async ({ signal }) => (await apiRequest<Grantable[]>('/api/v1/identity/permissions', { signal })).data })
  if (catalog.isError) return <ErrorState message={catalog.error.message} retry={() => void catalog.refetch()} />
  if (!catalog.data) return <Skeleton label="Loading permissions" />
  const groups = [...new Set(catalog.data.map(item => item.group))]
  const toggle = (key: string, on: boolean) => onChange(on ? [...value, key] : value.filter(item => item !== key))
  return <div className="space-y-3">
    <p className="text-muted">Every role can use the Softphone. Pick anything more it needs. User management, settings, billing and system access cannot be given to a custom role.</p>
    {groups.map(group => <fieldset key={group}><legend>{group}</legend>
      {catalog.data.filter(item => item.group === group).map(item => <label key={item.key} className="flex items-center gap-2">
        <input type="checkbox" checked={value.includes(item.key)} onChange={event => toggle(item.key, event.target.checked)} />
        <span>{item.label}{item.sensitive && <small className="text-muted"> · sensitive</small>}</span>
      </label>)}
    </fieldset>)}
  </div>
}
