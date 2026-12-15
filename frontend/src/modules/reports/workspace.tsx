import { ChangePeriod, PeriodSelect } from './ReportLayout'
import { useState } from 'react'
import { Activity, BarChart3, CalendarDays, ChartColumn, Clock, ListChecks, Server } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { VdReport } from '../vicidial/VdReport'
import { ReportDirectory } from './report-directory'
import { VicidialReports } from './VicidialReports'
import { QaReview } from './QaReview'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { z } from 'zod'
import { ActionForm, Register } from '../RegisterTools'
import { DataTable } from '../../DataTable'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { DailyVolume, Button, PageHeader, Tabs, ErrorState, Skeleton } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

interface Day {
  day: string
  calls: number
  completed: number
  incomplete: number
  completion_percent: number | null
  dispositions: number
  evaluations: number
}
interface Window {
  from: string
  to: string
  timezone: string
}
interface ExportRow extends Window {
  id: number
  state: string
  expires_at: string
}
const initial = (): Window => {
  const today = new Date().toISOString().slice(0, 10)
  return { from: today, to: today, timezone: 'UTC' }
}
function Reports() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/reports/'
  const [range, setRange] = useState(initial),
    [edit, setEdit] = useState(false),
    [exporting, setExporting] = useState(false),
    [tab, setTab] = useState('vicidial'),
    [failure, setFailure] = useState('')
  const manage =
    session?.permissions.includes('reports.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const daily = useQuery({
    queryKey: ['daily-aggregate', orgId, range],
    enabled: tab === 'daily',
    queryFn: ({ signal }) =>
      apiRequest<{ rows: Day[]; total: number }>(base + 'daily', {
        signal,
        method: 'POST',
        body: JSON.stringify({ ...range, per_page: 31 }),
      }),
  })
  async function requestExport() {
    setExporting(true)
    setFailure('')
    try {
      await apiRequest(base + 'exports', { method: 'POST', body: JSON.stringify(range) })
      await cache.invalidateQueries({ queryKey: ['register', base + 'exports'] })
      setTab('exports')
      notify('Export requested')
    } catch (e) {
      setFailure(e instanceof Error ? e.message : 'Could not request export')
    } finally {
      setExporting(false)
    }
  }
  async function download(id: number) {
    try {
      const { data } = await apiRequest<{ csv: string; filename: string }>(
        base + 'exports/' + id + '/download',
        { method: 'POST', body: '{}' },
      )
      const url = URL.createObjectURL(new Blob([data.csv], { type: 'text/csv;charset=utf-8' }))
      const a = document.createElement('a')
      a.href = url
      a.download = data.filename
      a.click()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
      notify('Export downloaded')
    } catch (e) {
      setFailure(e instanceof Error ? e.message : 'Download unavailable')
    }
  }
  const directoryHeader = (
    <>
      <PageHeader
        title={tab === 'daily' ? 'Daily report' : tab === 'exports' ? 'My exports' : tab === 'qa' ? 'QA Review' : 'Reports'}
        description={
          tab === 'daily'
              ? 'Daily call totals and quality reviews for the selected period.'
              : tab === 'qa' ? 'Agent calls with disposition, call duration, who hung up and the recording.' : undefined
        }
      >
        {tab === 'daily' && <PeriodSelect range={range} onCustom={() => setEdit(true)} />}
        {tab === 'daily' && <Button onClick={() => setEdit(true)}>Date range</Button>}
        {manage && tab === 'daily' && (
          <Button variant="primary" onClick={() => void requestExport()} disabled={exporting || !daily.data}>
            Export CSV
          </Button>
        )}
      </PageHeader>
      <Tabs
        label="Report views"
        value={tab}
        onChange={setTab}
        tabs={[
          { id: 'vicidial', label: 'Reports' },
          { id: 'qa', label: 'QA Review' },
          { id: 'catalog', label: 'Report directory' },
          { id: 'daily', label: 'Daily report' },
          { id: 'exports', label: 'My exports' },
        ]}
      />
    </>
  )
  return (
    <ChangePeriod.Provider value={setRange}>
    <div className="report-directory">
      {tab !== 'catalog' && directoryHeader}
      {tab !== 'catalog' && failure && <ErrorState message={failure} />}
      {tab === 'vicidial' ? (
        <VicidialReports />
      ) : tab === 'qa' ? (
        <QaReview />
      ) : tab === 'catalog' ? (
        <ReportDirectory range={range} editRange={() => setEdit(true)} directoryHeader={directoryHeader} />
      ) : tab === 'exports' ? (
        <>
          <Button onClick={() => void cache.invalidateQueries({ queryKey: ['register', base + 'exports'] })}>
            Refresh exports
          </Button>
          <Register<ExportRow>
            dated
            title="My aggregate exports"
            url={base + 'exports'}
            empty="No exports requested"
            columns={[
              { id: 'range', label: 'Period', value: (r) => r.from + ' — ' + r.to },
              { id: 'timezone', label: 'Timezone', value: (r) => r.timezone },
              { id: 'state', label: 'Status', value: (r) => r.state },
              { id: 'expiry', label: 'Expires', value: (r) => new Date(r.expires_at).toLocaleString() },
            ]}
            actions={
              manage
                ? (r) => r.state === 'ready' && <Button onClick={() => void download(r.id)}>Download</Button>
                : undefined
            }
          />
        </>
      ) : daily.isPending ? (
        <Skeleton />
      ) : daily.isError ? (
        <ErrorState message={daily.error.message} retry={() => void daily.refetch()} />
      ) : (
        <>
          <section className="panel p-3">
            <h2>Observed calls by day</h2>
            <p>
              {range.from} – {range.to} · {range.timezone}
            </p>
            {daily.data.data.rows.some((d) => d.calls > 0) ? (
              <DailyVolume
                days={daily.data.data.rows.map((day) => ({ day: day.day, count: day.calls }))}
                caption={'Calls per day · ' + range.timezone}
              />
            ) : (
              <p>No call observations in this period</p>
            )}
          </section>
          <DataTable
            title="Daily totals"
            rows={daily.data.data.rows}
            rowId={(r) => r.day}
            columns={[
              { id: 'day', label: 'Day', value: (r) => r.day },
              { id: 'calls', label: 'Observed calls', value: (r) => r.calls },
              { id: 'complete', label: 'Completed', value: (r) => r.completed },
              {
                id: 'rate',
                label: 'Completion rate',
                value: (r) => (r.completion_percent === null ? '—' : r.completion_percent + '%'),
              },
              { id: 'outcomes', label: 'Outcomes', value: (r) => r.dispositions },
              { id: 'reviews', label: 'QA revisions', value: (r) => r.evaluations },
            ]}
          />
        </>
      )}
      {edit && (
        <ActionForm
          title="Report period"
          submitLabel="Apply"
          fields={[
            { name: 'from', label: 'Start date', type: 'date', initial: range.from },
            { name: 'to', label: 'End date', type: 'date', initial: range.to },
            { name: 'timezone', label: 'Reporting timezone', initial: range.timezone },
          ]}
          schema={z
            .object({
              from: z.iso.date({ error: 'Enter a valid start date.' }),
              to: z.iso.date({ error: 'Enter a valid end date.' }),
              timezone: z.string().trim().refine((timeZone) => {
                if (timeZone !== 'UTC' && !timeZone.includes('/')) return false
                try {
                  new Intl.DateTimeFormat('en', { timeZone })
                  return true
                } catch {
                  return false
                }
              }, 'Enter a valid time zone such as UTC or Asia/Karachi.'),
            })
            .refine((v) => v.from <= v.to && Date.parse(v.to) - Date.parse(v.from) < 31 * 86400000, {
              message: 'Select one to 31 days',
              path: ['to'],
            })}
          onClose={() => setEdit(false)}
          onSave={async (v) => {
            setRange({ from: v.from!, to: v.to!, timezone: v.timezone! })
            if (tab === 'exports') setTab('daily')
          }}
        />
      )}
    </div>
    </ChangePeriod.Provider>
  )
}
/** One sidebar entry per working report; each opens the same report the VICIdial Reports home opens. */
function sidebarReport(spec: string[], label: string) {
  return function SidebarReport() {
    const navigate = useNavigate()
    return <VdReport spec={spec} label={label} back={() => navigate(window.location.pathname.startsWith('/tools') ? '/tools/reports' : '/admin/reports')} />
  }
}
const sidebarReports = [
  ['/report-system-summary', 'System Summary', ['system-summary'], Activity, 'monitoring.read'],
  ['/report-user-stats', 'User Stats', ['agent-calls'], BarChart3, 'agents.read'],
  ['/report-calls-by-day', 'Calls by Day', ['calls-by-day'], CalendarDays, 'agents.read'],
  ['/report-calls-by-hour', 'Calls by Hour', ['calls-by-hour'], Clock, 'agents.read'],
  ['/report-dispositions', 'Dispositions', ['agent-dispositions'], ListChecks, 'agents.read'],
  ['/report-server-health', 'Server Health', ['server-health'], Server, 'monitoring.read'],
] as const
export default [
  ...sidebarReports.map(([path, title, spec, icon, permission]): WorkspacePage => ({
    path, title, group: 'Insights', icon, requiresOrg: true, authenticated: true, permission, Component: sidebarReport([...spec], title),
  })),
  {
    path: '/reports',
    title: 'Reports and analytics',
    group: 'Insights',
    icon: ChartColumn,
    requiresOrg: true,
    authenticated: true,
    permission: 'reports.read',
    Component: Reports,
  },
] satisfies WorkspacePage[]
