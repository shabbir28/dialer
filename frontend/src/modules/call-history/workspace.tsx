import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { History, PhoneIncoming, PhoneOutgoing } from 'lucide-react'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { todayChoice, windowUrl, type DateChoice } from '../../date-range'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import type { WorkspacePage } from '../../workspace-types'
import './call-history.css'

interface Entry {
  id: number; direction: 'inbound' | 'outbound'; number: string; extension: string | null; outcome: string; duration_seconds: number
  disposition_label: string | null; notes: string | null; transferred_to: string | null; started_at: string
  agent: string; relation: 'own' | 'agent' | 'transferred_in'
}
const outcomes: Record<string, string> = { completed: 'Completed', missed: 'Missed', declined: 'Declined', cancelled: 'Cancelled', busy: 'Busy', no_answer: 'No answer' }
const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')

/** What happened to the call after it was answered: handed to another extension, or received from another agent. */
export function transferText(row: Pick<Entry, 'relation' | 'transferred_to' | 'agent'>) {
  if (row.relation === 'transferred_in') return 'Transferred in from ' + row.agent
  return row.transferred_to ? 'Transferred to ext ' + row.transferred_to : '—'
}

export function CallHistory() {
  const { orgId, session } = useWorkspace()
  const [date, setDate] = useState<DateChoice>(todayChoice)
  const url = windowUrl('/api/v1/organizations/' + orgId + '/call-history', date)
  const history = useQuery({ queryKey: ['call-history', orgId, session?.id, url], enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Entry>(url, signal) })
  const rows = history.data ?? []
  const everyone = rows.some(row => row.relation === 'agent') || (session?.role !== 'agent' && session?.role !== undefined && !String(session.role).startsWith('custom:'))
  return <div className="page-stack">
    <PageHeader title="Call history" description={everyone ? 'Every agent’s calls in this workspace.' : 'Your calls, and calls other agents transferred to you.'}>
      <Button disabled={history.isFetching} onClick={() => void history.refetch()}>{history.isFetching ? 'Refreshing…' : 'Refresh'}</Button>
    </PageHeader>
    {history.isPending ? <Skeleton /> : history.isError ? <ErrorState message={history.error.message} retry={() => void history.refetch()} /> :
      <DataTable
        title="Calls" serverDate={{ value: date, change: setDate }} rows={rows} rowId={row => row.id} empty="No calls in this period"
        searchPlaceholder="Search agent, number, notes or transfer"
        searchValue={row => [row.agent, row.number, row.notes, transferText(row), outcomes[row.outcome]].join(' ')}
        actionLabel={row => row.number}
        columns={[
          { id: 'agent', label: 'Agent', value: row => row.agent, render: row => <>{row.agent}{row.extension && <small className="text-muted"> · ext {row.extension}</small>}</> },
          { id: 'number', label: 'Number', value: row => row.number, render: row => <span className="phone-row" data-dir={row.direction}>{row.direction === 'inbound' ? <PhoneIncoming size={15} /> : <PhoneOutgoing size={15} />} {row.number}</span> },
          { id: 'outcome', label: 'Outcome', value: row => outcomes[row.outcome] ?? row.outcome },
          { id: 'duration', label: 'Duration', value: row => row.duration_seconds, render: row => clock(row.duration_seconds) },
          { id: 'transfer', label: 'Transfer', value: transferText, render: row => row.relation === 'transferred_in' || row.transferred_to
            ? <Status tone={row.relation === 'transferred_in' ? 'good' : 'neutral'}>{transferText(row)}</Status> : '—' },
          { id: 'disposition', label: 'Disposition', value: row => row.disposition_label ?? '—' },
          { id: 'notes', label: 'Notes', value: row => row.notes ?? '—' },
          { id: 'started', label: 'When', value: row => row.started_at, render: row => new Date(row.started_at).toLocaleString() },
        ]} />}
  </div>
}

export default [
  { path: '/call-history', title: 'Call History', group: 'Reports', icon: History, authenticated: true, permission: 'softphone.read', requiresOrg: true, Component: CallHistory },
] satisfies WorkspacePage[]
