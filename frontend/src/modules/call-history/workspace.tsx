import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Eye, History, Mic, PhoneIncoming, PhoneOutgoing } from 'lucide-react'
import { useSearchParams } from 'react-router-dom'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { todayChoice, windowUrl, type DateChoice } from '../../date-range'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import type { WorkspacePage } from '../../workspace-types'
import './call-history.css'

export interface Entry {
  id: number; direction: 'inbound' | 'outbound'; number: string; extension: string | null; outcome: string; duration_seconds: number
  disposition_label: string | null; notes: string | null; transferred_to: string | null; started_at: string
  agent: string; relation: 'own' | 'agent' | 'transferred_in'; hangup_party?: 'agent' | 'customer' | null
  recording: { label: string; playable: boolean } | null
}
export const outcomes: Record<string, string> = { completed: 'Completed', missed: 'Missed', declined: 'Declined', cancelled: 'Cancelled', busy: 'Busy', no_answer: 'No answer' }
export const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')

/** What happened to the call after it was answered: handed to another extension, or received from another agent. */
export function transferText(row: Pick<Entry, 'relation' | 'transferred_to' | 'agent'>) {
  if (row.relation === 'transferred_in') return 'Transferred in from ' + row.agent
  return row.transferred_to ? 'Transferred to ext ' + row.transferred_to : '—'
}

const recordingUrl = (org: number | null, id: number) => '/api/v1/organizations/' + org + '/call-history/' + id + '/recording'

export function Player({ org, entry }: { org: number | null; entry: Entry }) {
  if (!entry.recording) return <span className="text-muted">No recording</span>
  if (!entry.recording.playable) return <span className="text-muted">Admin or agent only</span>
  return <audio className="call-audio" controls preload="none" src={recordingUrl(org, entry.id)} aria-label={'Recording of ' + entry.number} />
}

function CallView({ id }: { id: string }) {
  const { orgId } = useWorkspace()
  const [, setParams] = useSearchParams()
  const url = '/api/v1/organizations/' + orgId + '/call-history/' + id
  const query = useQuery({ queryKey: ['call-history', orgId, 'one', id], enabled: !!orgId,
    queryFn: ({ signal }) => apiRequest<Entry>(url, { signal }).then(response => response.data) })
  const entry = query.data
  return <div className="page-stack">
    <PageHeader title="Call details" description="The number, notes and recording of one call.">
      <Button onClick={() => setParams({})}><ArrowLeft size={16} /> Back to call history</Button>
    </PageHeader>
    {query.isPending ? <Skeleton variant="lines" /> : query.isError ? <ErrorState message={query.error.message} retry={() => void query.refetch()} /> : entry &&
      <section className="call-view">
        <div className="call-view-main">
          <p className="call-view-number">{entry.direction === 'inbound' ? <PhoneIncoming /> : <PhoneOutgoing />}{entry.number}</p>
          <dl>
            <div><dt>Agent</dt><dd>{entry.agent}{entry.extension && ' · ext ' + entry.extension}</dd></div>
            <div><dt>Direction</dt><dd>{entry.direction === 'inbound' ? 'Inbound' : 'Outbound'}</dd></div>
            <div><dt>Outcome</dt><dd>{outcomes[entry.outcome] ?? entry.outcome}</dd></div>
            <div><dt>Duration</dt><dd>{clock(entry.duration_seconds)}</dd></div>
            <div><dt>When</dt><dd>{new Date(entry.started_at).toLocaleString()}</dd></div>
            <div><dt>Disposition</dt><dd>{entry.disposition_label ?? '—'}</dd></div>
            <div><dt>Transfer</dt><dd>{transferText(entry)}</dd></div>
          </dl>
        </div>
        <div className="call-view-side">
          <h3><Mic size={16} /> Recording</h3>
          <Player org={orgId} entry={entry} />
          <h3>Notes</h3>
          <p className="call-view-notes">{entry.notes ?? 'No notes were saved for this call.'}</p>
        </div>
      </section>}
  </div>
}

export function CallHistory() {
  const [params, setParams] = useSearchParams()
  const open = params.get('call')
  return open ? <CallView id={open} /> : <CallList open={id => setParams({ call: String(id) })} />
}

function CallList({ open }: { open: (id: number) => void }) {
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
          { id: 'number', label: 'Number', value: row => row.number, render: row => <button type="button" className="phone-row phone-link" data-dir={row.direction} onClick={() => open(row.id)}>{row.direction === 'inbound' ? <PhoneIncoming size={15} /> : <PhoneOutgoing size={15} />} {row.number}</button> },
          { id: 'outcome', label: 'Outcome', value: row => outcomes[row.outcome] ?? row.outcome },
          { id: 'duration', label: 'Duration', value: row => row.duration_seconds, render: row => clock(row.duration_seconds) },
          { id: 'transfer', label: 'Transfer', value: transferText, render: row => row.relation === 'transferred_in' || row.transferred_to
            ? <Status tone={row.relation === 'transferred_in' ? 'good' : 'neutral'}>{transferText(row)}</Status> : '—' },
          { id: 'disposition', label: 'Disposition', value: row => row.disposition_label ?? '—' },
          { id: 'notes', label: 'Notes', value: row => row.notes ?? '—' },
          { id: 'recording', label: 'Recording', value: row => row.recording ? 'Yes' : 'No', render: row => <Player org={orgId} entry={row} /> },
          { id: 'view', label: 'View', value: () => '', render: row => <button type="button" className="icon-btn" aria-label={'View call ' + row.number} title="View call" onClick={() => open(row.id)}><Eye size={16} /></button> },
          { id: 'started', label: 'When', value: row => row.started_at, render: row => new Date(row.started_at).toLocaleString() },
        ]} />}
  </div>
}

export default [
  { path: '/call-history', title: 'Call History', group: 'Reports', icon: History, authenticated: true, permission: 'softphone.read', requiresOrg: true, Component: CallHistory },
] satisfies WorkspacePage[]
