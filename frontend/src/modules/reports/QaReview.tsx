import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { PhoneIncoming, PhoneOutgoing } from 'lucide-react'
import { Link } from 'react-router-dom'
import { DataTable } from '../../DataTable'
import { todayChoice, windowUrl, type DateChoice } from '../../date-range'
import { ErrorState, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { Player, clock, outcomes, type Entry } from '../call-history/workspace'
import './qa-review.css'

const hangup = (row: Entry) => (row.hangup_party === 'agent' ? 'Agent' : row.hangup_party === 'customer' ? 'Customer' : '—')

/** QA Review: every agent call with its disposition, duration, who hung up and the recording to listen to. */
export function QaReview() {
  const { orgId, session } = useWorkspace()
  const [date, setDate] = useState<DateChoice>(todayChoice)
  const [agent, setAgent] = useState('')
  const [disposition, setDisposition] = useState('')
  const url = windowUrl('/api/v1/organizations/' + orgId + '/call-history', date)
  const history = useQuery({ queryKey: ['qa-review-calls', orgId, session?.id, url], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<Entry>(url, signal) })
  const all = useMemo(() => history.data ?? [], [history.data])
  const agents = useMemo(() => [...new Set(all.map((row) => row.agent))].sort(), [all])
  const dispositions = useMemo(() => [...new Set(all.map((row) => row.disposition_label ?? '').filter(Boolean))].sort(), [all])
  const rows = useMemo(() => all.filter((row) => (!agent || row.agent === agent) && (!disposition || (row.disposition_label ?? '') === disposition)), [all, agent, disposition])
  const talked = rows.filter((row) => row.outcome === 'completed')
  const average = talked.length ? Math.round(talked.reduce((sum, row) => sum + row.duration_seconds, 0) / talked.length) : 0
  const recorded = rows.filter((row) => row.recording).length

  return <section className="qa-review">
    <div className="qa-cards">
      <div><small>Calls</small><strong>{rows.length}</strong></div>
      <div><small>Answered</small><strong>{talked.length}</strong></div>
      <div><small>Average call length</small><strong>{clock(average)}</strong></div>
      <div><small>With recording</small><strong>{recorded}</strong></div>
      <div><small>Hung up by customer</small><strong>{rows.filter((row) => row.hangup_party === 'customer').length}</strong></div>
      <div><small>Hung up by agent</small><strong>{rows.filter((row) => row.hangup_party === 'agent').length}</strong></div>
    </div>
    <div className="qa-filters">
      <label>Agent<select value={agent} onChange={(event) => setAgent(event.target.value)}><option value="">All agents</option>{agents.map((name) => <option key={name}>{name}</option>)}</select></label>
      <label>Disposition<select value={disposition} onChange={(event) => setDisposition(event.target.value)}><option value="">All dispositions</option>{dispositions.map((name) => <option key={name}>{name}</option>)}</select></label>
      <Link className="qa-link" to="/qa-reviews">Scored QA reviews →</Link>
    </div>
    {history.isPending ? <Skeleton /> : history.isError ? <ErrorState message={history.error.message} retry={() => void history.refetch()} /> : (
      <DataTable
        title="Calls to review" serverDate={{ value: date, change: setDate }} rows={rows} rowId={(row) => row.id} empty="No calls in this period"
        searchPlaceholder="Search agent, number or notes"
        searchValue={(row) => [row.agent, row.number, row.notes, row.disposition_label].join(' ')}
        actionLabel={(row) => row.number}
        columns={[
          { id: 'started', label: 'When', value: (row) => row.started_at, render: (row) => new Date(row.started_at).toLocaleString() },
          { id: 'agent', label: 'Agent', value: (row) => row.agent, render: (row) => <>{row.agent}{row.extension && <small className="text-muted"> · ext {row.extension}</small>}</> },
          { id: 'number', label: 'Number', value: (row) => row.number, render: (row) => <span className="phone-row" data-dir={row.direction}>{row.direction === 'inbound' ? <PhoneIncoming size={14} /> : <PhoneOutgoing size={14} />}{row.number}</span> },
          { id: 'disposition', label: 'Disposition', value: (row) => row.disposition_label ?? '—' },
          { id: 'outcome', label: 'Outcome', value: (row) => outcomes[row.outcome] ?? row.outcome },
          { id: 'duration', label: 'Call duration', value: (row) => row.duration_seconds, render: (row) => clock(row.duration_seconds) },
          { id: 'hangup', label: 'Hung up by', value: hangup, render: (row) => row.hangup_party ? <Status tone={row.hangup_party === 'agent' ? 'neutral' : 'warn'}>{hangup(row)}</Status> : '—' },
          { id: 'recording', label: 'Recording', value: (row) => (row.recording ? 'Yes' : 'No'), render: (row) => <Player org={orgId} entry={row} /> },
        ]} />
    )}
  </section>
}
