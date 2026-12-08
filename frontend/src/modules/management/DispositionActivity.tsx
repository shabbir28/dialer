import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { Download } from 'lucide-react'
import { DataTable } from '../../DataTable'
import { DateFilter } from '../../DateFilter'
import { todayChoice, windowUrl, type DateChoice } from '../../date-range'
import { Button, ErrorState, PageHeader, RegisterSummary, Select, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { SessionUser } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Outcome {
  id: number
  source: 'Softphone' | 'Call record'
  call_id: number
  saved_at: string
  disposition: string
  campaign: string | null
  agent: string | null
  number: string | null
  extension: string | null
}

export function canViewDispositionActivity(user: SessionUser | null) {
  return !!user && (user.role === 'super_admin' || user.role === 'admin')
    && ['callbacks.read', 'calls.read', 'reports.read', 'campaigns.read'].every(p => user.permissions.includes(p))
}

function reportUrl(org: number, date: DateChoice, campaign: string, exportCsv = false) {
  const path = '/api/v1/organizations/' + org + '/disposition-activity' + (exportCsv ? '/export' : '')
  return windowUrl(path, date) + (campaign ? '&campaign=' + encodeURIComponent(campaign) : '')
}

export function DispositionMetrics({ org, campaign, metrics }: {
  org: number; campaign: string; metrics: { label: string; value: string | number }[]
}) {
  const url = reportUrl(org, todayChoice, campaign)
  const query = useQuery({ queryKey: ['disposition-activity', url, 1, 1], staleTime: 0,
    queryFn: ({ signal }) => apiRequest<Outcome[]>(url + '&page=1&per_page=1', { signal }) })
  const to = '?view=activity' + (campaign ? '&campaign=' + encodeURIComponent(campaign) : '')
  const count = query.data?.meta.total
  return <RegisterSummary metrics={[...metrics, { label: 'View Disposition', to,
    value: count === undefined ? (query.isError ? 'Unavailable' : '…') : count.toLocaleString() + ' today' }]} />
}

export function DispositionActivityPage({ org }: { org: number }) {
  const { session } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const campaign = params.get('campaign') ?? ''
  const [date, setDate] = useState<DateChoice>(todayChoice)
  const [page, setPage] = useState(1)
  const [size, setSize] = useState(25)
  const valid = date.preset !== 'custom' || Boolean(date.from && date.to && date.from <= date.to)
  const campaignsPath = '/api/v1/organizations/' + org + '/campaigns'
  const campaigns = useQuery({ queryKey: ['registry', campaignsPath],
    queryFn: ({ signal }) => readDirectory<{id: number; name: string}>(campaignsPath, signal) })
  const url = valid ? reportUrl(org, date, campaign) : ''
  const query = useQuery({ queryKey: ['disposition-activity', url, page, size], enabled: valid, staleTime: 0,
    queryFn: ({ signal }) => apiRequest<Outcome[]>(url + '&page=' + page + '&per_page=' + size, { signal }) })
  const total = query.data?.meta.total ?? 0
  const download = useMutation({
    mutationFn: async (path: string) => {
      const response = await fetch(path, { credentials: 'same-origin', mode: 'same-origin', cache: 'no-store',
        redirect: 'error', headers: { Accept: 'text/csv', 'X-Requested-With': 'XMLHttpRequest' } })
      if (!response.ok || !response.headers.get('content-type')?.startsWith('text/csv')) {
        throw new Error('Could not export the selected dispositions. Please retry.')
      }
      const file = URL.createObjectURL(await response.blob())
      const link = document.createElement('a')
      link.href = file
      link.download = 'call-dispositions.csv'
      link.click()
      window.setTimeout(() => URL.revokeObjectURL(file), 1000)
    },
  })
  const formatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })
  return <div className="outbound-register">
    <PageHeader title="View Disposition" description={'Saved call outcomes by campaign. Times shown in ' + formatter.resolvedOptions().timeZone + '.'}>
      <Link className="btn btn-secondary" to={{search: ''}}>Back to dispositions</Link>
      {session?.permissions.includes('reports.manage') && <Button variant="primary"
        disabled={!valid || !query.isSuccess || !total || download.isPending}
        onClick={() => download.mutate(reportUrl(org, date, campaign, true))}>
        <Download size={15}/>{download.isPending ? 'Exporting…' : 'Export CSV'}</Button>}
    </PageHeader>
    {download.isError && <ErrorState message={download.error.message} />}
    <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Disposition report filters">
      <Select label="Filter by campaign" value={campaign} onChange={value => {
        const next = new URLSearchParams(params)
        if (value) next.set('campaign', value)
        else next.delete('campaign')
        setPage(1)
        setParams(next, {replace: true})
      }} items={[{value: '', label: 'All campaigns'}, {value: 'global', label: 'Workspace-wide only'},
        ...(campaigns.data ?? []).map(row => ({value: String(row.id), label: row.name}))]} />
      <DateFilter value={date} onChange={next => { setPage(1); setDate(next) }}
        options={['today', 'yesterday', 'this-week', 'last-week', 'custom']} />
    </div>
    {campaigns.isError && <ErrorState message={campaigns.error.message} retry={() => void campaigns.refetch()} />}
    {!valid ? <p role="alert">Choose a start and end date, with the end on or after the start.</p>
      : query.isPending ? <Skeleton /> : query.isError ? <ErrorState message={query.error.message} retry={() => void query.refetch()} />
      : <DataTable title="Saved call dispositions" rows={query.data.data} searchable={false}
          register={{recordName:'disposition', emptyDescription:'Choose another campaign or date range to see saved call outcomes.'}}
          empty="No saved dispositions for this selection" rowId={row => row.source + '-' + row.id}
          serverPage={{ page, size, total, change: setPage, resize: next => { setPage(1); setSize(next) } }}
          columns={[
            {id:'saved',label:'Saved at',value:row => formatter.format(new Date(row.saved_at))},
            {id:'disposition',label:'Disposition',value:row => row.disposition},
            {id:'campaign',label:'Campaign',value:row => row.campaign ?? '—'},
            {id:'agent',label:'Agent',value:row => row.agent ?? '—'},
            {id:'number',label:'Number',value:row => row.number ?? '—'},
            {id:'extension',label:'Extension',value:row => row.extension ?? '—'},
            {id:'call',label:'Call ID',value:row => row.call_id},
            {id:'source',label:'Source',value:row => row.source},
          ]} />}
  </div>
}
