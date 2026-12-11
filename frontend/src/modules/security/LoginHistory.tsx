import { useQuery } from '@tanstack/react-query'
import { ErrorState } from '../../ui'
import { readDirectory } from '../organizations/directory'

type LoginEvent = { id: number; outcome: string; ip: string | null; user_agent: string | null; created_at: string }
const outcomeLabels: Record<string, string> = { success: 'Signed in', failed: 'Wrong password or blocked', code_requested: 'Asked for a code', code_failed: 'Wrong code' }
export function LoginHistoryRows({ path }: { path: string }) {
  const events = useQuery({ queryKey: ['identity', 'login-history', path], queryFn: ({ signal }) => readDirectory<LoginEvent>(path + '?per_page=25', signal) })
  if (events.isError) return <ErrorState message={events.error.message} retry={() => void events.refetch()} />
  if (!events.data) return <p role="status">Loading sign-in history…</p>
  return events.data.length ? (
    <table>
      <thead><tr><th>When</th><th>Result</th><th>Address</th></tr></thead>
      <tbody>{events.data.map(event => <tr key={event.id}><td>{new Date(event.created_at).toLocaleString()}</td><td>{outcomeLabels[event.outcome] ?? event.outcome}</td><td>{event.ip ?? '—'}</td></tr>)}</tbody>
    </table>
  ) : <p>No sign-ins recorded yet.</p>
}
