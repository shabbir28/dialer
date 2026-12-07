import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Cable, RefreshCw } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import type { WorkspacePage } from '../../workspace-types'

interface Observation {
  provider_id: string
  label: string
  state: string
  observed_at: string
  event_id: string
}
interface Snapshot {
  source: 'synthetic'
  as_of: string
  native_status: 'unverified'
  agents: Observation[]
  campaigns: Observation[]
  ignored_duplicates: number
  ignored_stale: number
}
type Collection = 'agents' | 'campaigns'

function ProviderPage() {
  const { orgId } = useWorkspace()
  const [tab, setTab] = useState<Collection>('agents')
  const response = useQuery({
    queryKey: ['provider', orgId],
    enabled: orgId != null,
    queryFn: ({ signal }) => apiRequest<Snapshot>('/api/v1/organizations/' + orgId + '/provider', { signal }),
  })
  const data = response.data?.data
  return (
    <>
      <PageHeader
        title="Provider observations"
        description="Read-only synthetic agent and campaign observations"
      >
        <Button onClick={() => void response.refetch()} disabled={response.isFetching || !orgId}>
          <RefreshCw size={16} />
          Refresh
        </Button>
      </PageHeader>
      {response.isLoading ? (
        <Skeleton label="Loading provider observations" />
      ) : response.isError ? (
        <ErrorState message={response.error.message} retry={() => void response.refetch()} />
      ) : (
        data && (
          <div className="space-y-6">
            <section className="panel p-6">
              <div className="flex items-center justify-between gap-4">
                <h2>Fixture snapshot</h2>
                <Status>Synthetic</Status>
              </div>
              <dl className="grid gap-4 sm:grid-cols-3">
                <div>
                  <dt>Fixture time</dt>
                  <dd>
                    <time dateTime={data.as_of}>{data.as_of}</time>
                  </dd>
                </div>
                <div>
                  <dt>Ignored duplicate / stale events</dt>
                  <dd>
                    {data.ignored_duplicates} / {data.ignored_stale}
                  </dd>
                </div>
                <div>
                  <dt>Native capability evidence</dt>
                  <dd>{data.native_status}</dd>
                </div>
              </dl>
            </section>
            <Tabs
              label="Observed resource"
              tabs={[
                { id: 'agents', label: 'Agents' },
                { id: 'campaigns', label: 'Campaigns' },
              ]}
              value={tab}
              onChange={setTab}
            />
            <DataTable
              key={tab}
              title={tab === 'agents' ? 'Agent observations' : 'Campaign observations'} date={(r) => r.observed_at}
              rows={data[tab]}
              rowId={(r) => r.provider_id}
              columns={[
                { id: 'name', label: 'Name', value: (r) => r.label },
                {
                  id: 'state',
                  label: 'Observed state',
                  value: (r) => r.state,
                  render: (r) => <Status tone={r.state === 'unknown' ? 'warn' : 'neutral'}>{r.state}</Status>,
                },
                { id: 'source', label: 'Provider reference', value: (r) => r.provider_id },
                { id: 'time', label: 'Observed at', value: (r) => r.observed_at },
              ]}
            />
          </div>
        )
      )}
    </>
  )
}
export default [
  {
    path: '/provider',
    title: 'Provider observations',
    group: 'Operations',
    icon: Cable,
    authenticated: true,
    permission: 'provider.read',
    requiresOrg: true,
    Component: ProviderPage,
  },
] satisfies WorkspacePage[]
