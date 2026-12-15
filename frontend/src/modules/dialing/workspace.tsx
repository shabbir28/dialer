import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Workflow } from 'lucide-react'
import { Button, Field, ErrorState, PageHeader, Modal, Skeleton, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { allTimeChoice } from '../../date-range'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { WorkspacePage } from '../../workspace-types'

interface Trace {
  id: number
  campaign_id: number
  mode: string
  outcome: string
  steps: string[]
  evaluated_at: string
}
interface Attempt {
  id: number
  campaign: string
  number: string
  outcome: 'placed' | 'answered' | 'refused'
  placed_at: string
}
const attemptLabel = { placed: 'Ringing / no answer', answered: 'Answered', refused: 'Not allowed to call' } as const
interface Cap {
  provider_owner: string
  call_control_owner: string
  native_status: string
  required_reviews: string[]
}
interface Campaign {
  id: number
  name: string
}
interface Call {
  id: number
  correlation_id: string
}
function Dialing() {
  const { orgId, organizations, session, notify } = useWorkspace(),
    client = useQueryClient()
  const prefix = '/api/v1/organizations/' + orgId,
    base = prefix + '/dialing'
  const [open, setOpen] = useState(false),
    [trace, setTrace] = useState<Trace | null>(null)
  const cap = useQuery({
    queryKey: ['dialing-cap', orgId],
    queryFn: ({ signal }) => apiRequest<Cap>(base + '/capabilities', { signal }),
  })
  const rows = useQuery({
    queryKey: ['dialing', orgId],
    queryFn: ({ signal }) => readDirectory<Trace>(base + '/simulations', signal),
  })
  const attempts = useQuery({
    queryKey: ['dialing-attempts', orgId],
    refetchInterval: 10000,
    queryFn: ({ signal }) => readDirectory<Attempt>(base + '/attempts', signal),
  })
  const writable =
    session?.permissions.includes('dialing.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  return (
    <>
      <PageHeader
        title="Dialing simulations"
        description="Review fixture history and contact eligibility in a local simulation"
      >
        {writable && (
          <Button variant="primary" onClick={() => setOpen(true)}>
            Run simulation
          </Button>
        )}
      </PageHeader>
      {cap.isError ? (
        <ErrorState message={cap.error.message} />
      ) : (
        cap.data && (
          <section className="panel p-6">
            <h2>Operational boundaries</h2>
            <p>
              {cap.data.data.provider_owner} owns scheduling. {cap.data.data.call_control_owner} owns call
              control.
            </p>
            <Status>Native capabilities {cap.data.data.native_status}</Status>
          </section>
        )
      )}
      {rows.isLoading ? (
        <Skeleton />
      ) : rows.isError ? (
        <ErrorState message={rows.error.message} retry={() => void rows.refetch()} />
      ) : (
        <DataTable
          title="Simulation history (test runs)" date={(r) => r.evaluated_at} initialDate={allTimeChoice}
          rows={rows.data ?? []}
          rowId={(r) => r.id}
          columns={[
            { id: 'mode', label: 'Scenario', value: (r) => r.mode },
            { id: 'campaign', label: 'Campaign ID', value: (r) => r.campaign_id },
            {
              id: 'outcome',
              label: 'Outcome',
              value: (r) => r.outcome,
              render: (r) => <Status>{r.outcome}</Status>,
            },
            { id: 'time', label: 'Evaluated at', value: (r) => r.evaluated_at },
          ]}
          actions={(r) => <Button onClick={() => setTrace(r)}>View trace</Button>}
        />
      )}
      {attempts.isLoading ? (
        <Skeleton />
      ) : attempts.isError ? (
        <ErrorState message={attempts.error.message} retry={() => void attempts.refetch()} />
      ) : (
        <DataTable
          title="Auto-dialer activity" date={(r) => r.placed_at} initialDate={allTimeChoice}
          rows={attempts.data ?? []} rowId={(r) => r.id} empty="The auto-dialer has not dialed yet"
          searchPlaceholder="Search campaign or number"
          searchValue={(r) => r.campaign + ' ' + r.number}
          columns={[
            { id: 'time', label: 'Dialed at', value: (r) => r.placed_at, render: (r) => new Date(r.placed_at).toLocaleString() },
            { id: 'campaign', label: 'Campaign', value: (r) => r.campaign },
            { id: 'number', label: 'Number', value: (r) => r.number },
            { id: 'outcome', label: 'Result', value: (r) => attemptLabel[r.outcome] ?? r.outcome, render: (r) => <Status tone={r.outcome === 'answered' ? 'good' : r.outcome === 'refused' ? 'warn' : 'neutral'}>{attemptLabel[r.outcome] ?? r.outcome}</Status> },
          ]}
        />
      )}
      {open && (
        <Simulation
          prefix={prefix}
          close={() => setOpen(false)}
          saved={async (r) => {
            setOpen(false)
            await client.invalidateQueries({ queryKey: ['dialing', orgId] })
            notify('Simulation recorded')
            setTrace(r)
          }}
        />
      )}
      {trace && (
        <Modal title="Lifecycle trace" onClose={() => setTrace(null)}>
          <ol>
            {trace.steps.map((s, i) => (
              <li key={i}>{s.replaceAll('_', ' ')}</li>
            ))}
          </ol>
          <Status>{trace.outcome}</Status>
        </Modal>
      )}
    </>
  )
}
function Simulation({
  prefix,
  close,
  saved,
}: {
  prefix: string
  close: () => void
  saved: (r: Trace) => Promise<void>
}) {
  const { register, handleSubmit, watch } = useForm({
    defaultValues: { campaign: '', mode: 'eligibility_dry_run', subject: 'fixture:', call: '' },
  })
  const campaigns = useQuery({
    queryKey: ['dialing', prefix, 'campaigns'],
    queryFn: ({ signal }) => readDirectory<Campaign>(prefix + '/campaigns', signal),
  })
  const calls = useQuery({
    queryKey: ['dialing', prefix, 'calls'],
    enabled: watch('mode') === 'history_replay',
    queryFn: ({ signal }) => readDirectory<Call>(prefix + '/calls', signal),
  })
  const mutation = useMutation({
    mutationFn: async (v: { campaign: string; mode: string; subject: string; call: string }) =>
      apiRequest<Trace>(prefix + '/dialing/simulations', {
        method: 'POST',
        body: JSON.stringify({
          campaign_id: Number(v.campaign),
          mode: v.mode,
          evaluated_at: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
          ...(v.mode === 'history_replay' ? { call_id: Number(v.call) } : { subject_ref: v.subject }),
        }),
      }),
    onSuccess: (res) => saved(res.data),
  })
  return (
    <Modal
      title="Run synthetic simulation"
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((v) => mutation.mutate(v))}>
        <Field label="Campaign">
          <select required {...register('campaign')}>
            <option value="">Select campaign</option>
            {campaigns.data?.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Mode">
          <select {...register('mode')}>
            <option value="eligibility_dry_run">Eligibility dry run</option>
            <option value="history_replay">Historical fixture replay</option>
          </select>
        </Field>
        {watch('mode') === 'history_replay' ? (
          <Field label="Synthetic call">
            <select required {...register('call')}>
              <option value="">Select fixture call</option>
              {calls.data?.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.correlation_id}
                </option>
              ))}
            </select>
          </Field>
        ) : (
          <Field label="Synthetic subject reference">
            <input required {...register('subject')} />
          </Field>
        )}
        {(calls.isError || campaigns.isError) && (
          <ErrorState message={calls.error?.message ?? campaigns.error?.message ?? 'Resources unavailable'} />
        )}
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        <Button type="submit" variant="primary" disabled={mutation.isPending}>
          Run simulation
        </Button>
      </form>
    </Modal>
  )
}
export default [
  {
    path: '/dialing',
    title: 'Dialing simulations',
    group: 'Operations',
    icon: Workflow,
    authenticated: true,
    requiresOrg: true,
    permission: 'dialing.read',
    Component: Dialing,
  },
] satisfies WorkspacePage[]
