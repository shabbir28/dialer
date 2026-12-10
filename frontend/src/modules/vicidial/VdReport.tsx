import { useState } from 'react'
import { Button, ErrorState, Field } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ChangePeriod, todayIn, type ReportPeriod } from '../reports/ReportLayout'
import { isOperationalReport, OperationalReportView } from '../reports/OperationalReportView'
import { AgentTimes } from '../reports/report-directory'

/** A menu path of the form `report:<id>[:inbound|outbound]` opens one of the workspace's real reports inside the VICIdial frame. */
export const reportPath = (path: string) => (path.startsWith('report:') ? path.slice(7).split(':') : null)

const daysAgo = (from: string, days: number) => new Date(new Date(from + 'T00:00:00Z').getTime() - days * 86_400_000).toISOString().slice(0, 10)

export function VdReport({ spec, label, back }: { spec: string[]; label: string; back: () => void }) {
  const { orgId } = useWorkspace()
  const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
  const [range, setRange] = useState<ReportPeriod>(() => { const today = todayIn(timezone); return { from: daysAgo(today, 6), to: today, timezone } })
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState({ from: range.from, to: range.to })
  const [error, setError] = useState('')
  const [id, direction] = spec
  if (!orgId) return <ErrorState message="Choose an organization first." />

  const apply = () => {
    const days = (new Date(draft.to).getTime() - new Date(draft.from).getTime()) / 86_400_000
    if (!draft.from || !draft.to || days < 0) return setError('The end date must be on or after the start date.')
    if (days > 30) return setError('Choose up to 31 calendar days.')
    setError(''); setRange({ ...range, ...draft }); setEditing(false)
  }
  const heading = { name: label, description: '', goBack: back }
  const key = JSON.stringify([orgId, range, id, direction])
  return <ChangePeriod.Provider value={next => { setRange(next); setDraft({ from: next.from, to: next.to }) }}>
    {editing && <form className="vd-range" onSubmit={event => { event.preventDefault(); apply() }}>
      <Field label="From"><input type="date" value={draft.from} onChange={event => setDraft({ ...draft, from: event.target.value })} /></Field>
      <Field label="To"><input type="date" value={draft.to} onChange={event => setDraft({ ...draft, to: event.target.value })} /></Field>
      <Button type="submit" variant="primary">Apply</Button><Button onClick={() => setEditing(false)}>Cancel</Button>
      {error && <p role="alert">{error}</p>}
    </form>}
    {id === 'agent-time' ? <AgentTimes key={key} orgId={orgId} range={range} editRange={() => setEditing(true)} {...heading} />
      : isOperationalReport(id) ? <OperationalReportView key={key} id={id} orgId={orgId} range={range} editRange={() => setEditing(true)}
          initial={direction ? { direction } : undefined} {...heading} />
      : <ErrorState message="This report is not available." />}
  </ChangePeriod.Provider>
}
