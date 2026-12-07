import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { History, RotateCcw } from 'lucide-react'
import { useSearchParams } from 'react-router-dom'
import { DataTable } from '../../DataTable'
import { Button, ErrorState, Field, Modal, PageHeader, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { WorkspacePage } from '../../workspace-types'

interface Call {
  id: number
  correlation_id: string
  state: string
  leg_count: number
  last_event_at: string
  has_gaps: boolean
}
interface Detail extends Call {
  legs: {
    leg_ref: string
    state: string
    started_at: string | null
    answered_at: string | null
    ended_at: string | null
  }[]
  timeline: { event_id: string; leg_ref: string; kind: string; observed_at: string }[]
}
function Calls() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const query = useQueryClient()
  const [params] = useSearchParams()
  const linkedCall=Number(params.get('call'))
  const [id, setId] = useState<number | null>(Number.isSafeInteger(linkedCall)&&linkedCall>0?linkedCall:null)
  const [replay, setReplay] = useState(false)
  const [scenario, setScenario] = useState('complete')
  const base = '/api/v1/organizations/' + orgId + '/calls'
  const list = useQuery({
    queryKey: ['calls', orgId],
    enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Call>(base, signal),
  })
  const detail = useQuery({
    queryKey: ['calls', orgId, id],
    enabled: id !== null && !!orgId,
    queryFn: ({ signal }) => apiRequest<Detail>(base + '/' + id, { signal }),
  })
  const mutation = useMutation({
    mutationFn: () =>
      apiRequest<{ inserted: number; duplicates: number }>(base + '/fixture-replays', {
        method: 'POST',
        body: JSON.stringify({ scenario }),
      }),
    onSuccess: async (res) => {
      setReplay(false)
      await query.invalidateQueries({ queryKey: ['calls', orgId] })
      notify(res.data.inserted + ' events added, ' + res.data.duplicates + ' duplicates')
    },
  })
  return (
    <>
      <PageHeader
        title="Call history"
        description="Timelines reconstructed from local synthetic provider events"
      >
        {session?.permissions.includes('calls.manage') && ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '') && (
          <Button
            onClick={() => {
              mutation.reset()
              setReplay(true)
            }}
          >
            <RotateCcw size={16} />
            Replay fixture
          </Button>
        )}
      </PageHeader>
      {list.isLoading ? (
        <Skeleton />
      ) : list.isError ? (
        <ErrorState message={list.error.message} retry={() => void list.refetch()} />
      ) : (
        <DataTable
          title="Correlated calls" date={(r) => r.last_event_at}
          rows={list.data ?? []}
          rowId={(r) => r.id}
          empty="No synthetic call history"
          columns={[
            { id: 'ref', label: 'Correlation', value: (r) => r.correlation_id },
            {
              id: 'state',
              label: 'Lifecycle',
              value: (r) => r.state,
              render: (r) => <Status tone={r.has_gaps ? 'warn' : 'neutral'}>{r.state}</Status>,
            },
            { id: 'legs', label: 'Legs', value: (r) => r.leg_count },
            { id: 'last', label: 'Last event', value: (r) => r.last_event_at },
          ]}
          actions={(r) => <Button onClick={() => setId(r.id)}>View timeline</Button>}
        />
      )}
      {id !== null && (
        <Modal title="Call timeline" onClose={() => setId(null)}>
          {detail.isLoading ? (
            <Skeleton />
          ) : detail.isError ? (
            <ErrorState message={detail.error.message} />
          ) : (
            detail.data && (
              <div className="space-y-4">
                <p>
                  {detail.data.data.correlation_id} · {detail.data.data.leg_count} legs · Synthetic
                </p>
                {detail.data.data.has_gaps && <Status tone="warn">Incomplete sequence</Status>}
                <ol className="space-y-2">
                  {detail.data.data.timeline.map((e) => (
                    <li key={e.event_id}>
                      <strong>
                        {e.leg_ref} · {e.kind}
                      </strong>
                      <br />
                      <time dateTime={e.observed_at}>{e.observed_at}</time>
                    </li>
                  ))}
                </ol>
              </div>
            )
          )}
        </Modal>
      )}
      {replay && (
        <Modal
          title="Replay synthetic history"
          onClose={() => {
            if (!mutation.isPending) setReplay(false)
          }}
        >
          <form
            className="space-y-4"
            onSubmit={(e) => {
              e.preventDefault()
              mutation.mutate()
            }}
          >
            <Field label="Fixture">
              <select value={scenario} onChange={(e) => setScenario(e.target.value)}>
                <option value="complete">Complete multi-leg sequence</option>
                <option value="partial">Missing start event</option>
                <option value="recovered">Recovered start event</option>
              </select>
            </Field>
            {mutation.isError && <ErrorState message={mutation.error.message} />}
            <Button type="submit" variant="primary" disabled={mutation.isPending}>
              Replay fixture
            </Button>
          </form>
        </Modal>
      )}
    </>
  )
}
export default [
  {
    path: '/call-history',
    title: 'Call history',
    group: 'Operations',
    icon: History,
    authenticated: true,
    permission: 'calls.read',
    requiresOrg: true,
    Component: Calls,
  },
] satisfies WorkspacePage[]
