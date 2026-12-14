import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, ErrorState, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

interface ActiveSession { id: string; current: boolean; ip_address: string | null; device: string; last_active_at: string }
const endpoint = '/api/v1/auth/sessions'

/** Shows where the signed-in user is signed in and lets them end the other sessions. */
export function SessionsPanel() {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const sessions = useQuery({ queryKey: ['my-sessions'], queryFn: async ({ signal }) => (await apiRequest<ActiveSession[]>(endpoint, { signal })).data })
  const refresh = () => cache.invalidateQueries({ queryKey: ['my-sessions'] })
  const end = useMutation({
    mutationFn: (id: string) => apiRequest(`${endpoint}/${id}`, { method: 'DELETE' }),
    onSuccess: async () => { notify('That session was signed out.'); await refresh() },
  })
  const endOthers = useMutation({
    mutationFn: () => apiRequest(`${endpoint}/revoke-others`, { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: async () => { notify('All other sessions were signed out.'); await refresh() },
  })
  const error = end.error ?? endOthers.error
  const others = sessions.data?.filter(item => !item.current).length ?? 0
  return <section className="panel space-y-3 p-4" aria-labelledby="sessions-title">
    <div className="flex flex-wrap items-center gap-3"><h2 id="sessions-title">Active sessions</h2>
      <Button variant="danger" disabled={endOthers.isPending || others === 0} onClick={() => endOthers.mutate()}>Sign out all other sessions</Button></div>
    {sessions.isError ? <ErrorState message={sessions.error.message} retry={() => void sessions.refetch()} /> : !sessions.data ? <Skeleton label="Loading sessions" /> : sessions.data.length ? (
      <table>
        <thead><tr><th>Device</th><th>Address</th><th>Last active</th><th><span className="sr-only">Actions</span></th></tr></thead>
        <tbody>{sessions.data.map(item => <tr key={item.id}>
          <td>{item.device} {item.current && <Status tone="good">This device</Status>}</td>
          <td>{item.ip_address ?? '—'}</td>
          <td>{new Date(item.last_active_at).toLocaleString()}</td>
          <td>{!item.current && <Button variant="danger" disabled={end.isPending} onClick={() => end.mutate(item.id)}>Sign out</Button>}</td>
        </tr>)}</tbody>
      </table>
    ) : <p>No other active sessions.</p>}
    {error && <ErrorState message={error.message} />}
  </section>
}
