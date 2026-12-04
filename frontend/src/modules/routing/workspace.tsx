import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Route } from 'lucide-react'
import { DataTable } from '../../DataTable'
import { Button, Field, ErrorState, PageHeader, Modal, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { WorkspacePage } from '../../workspace-types'

interface Policy {
  id: number
  name: string
  current_version: number
}
interface Queue {
  id: number
  name: string
  status: string
  kind: string
}
interface Revision {
  id: number
  version: number
  primary_queue_id: number
  fallback_queue_id: number | null
  carrier_asset_id: number | null
}
interface Trace {
  id: number
  decision: string
  reason: string
  scenario: string
  version: number
  destination_id: number | null
}
type Mode = 'create' | 'version' | 'simulate' | 'history'
interface RoutingFields {
  name: string
  primary: string
  fallback: string
  carrier: string
  scenario: string
  direction: string
  subject: string
}
function Routing() {
  const { orgId, organizations, session, notify } = useWorkspace(),
    client = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/routing-policies'
  const [editor, setEditor] = useState<{ mode: Mode; policy?: Policy } | null>(null)
  const writable =
    session?.permissions.includes('routing.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const list = useQuery({
    queryKey: ['routing', orgId],
    queryFn: ({ signal }) => readDirectory<Policy>(base, signal),
  })
  const queues = useQuery({
    queryKey: ['inbound', orgId, 'destinations'],
    queryFn: ({ signal }) =>
      readDirectory<Queue>('/api/v1/organizations/' + orgId + '/inbound/destinations', signal),
  })
  return (
    <>
      <PageHeader
        title="Routing policies"
        description="Versioned local drafts for approved service destinations"
      >
        {writable && (
          <Button variant="primary" onClick={() => setEditor({ mode: 'create' })}>
            Create policy
          </Button>
        )}
      </PageHeader>
      {list.isLoading ? (
        <Skeleton />
      ) : list.isError ? (
        <ErrorState message={list.error.message} retry={() => void list.refetch()} />
      ) : (
        <DataTable
          title="Policy drafts"
          rows={list.data ?? []}
          rowId={(r) => r.id}
          columns={[
            { id: 'name', label: 'Policy', value: (r) => r.name },
            { id: 'version', label: 'Current revision', value: (r) => r.current_version },
          ]}
          actions={(p) => (
            <>
              <Button onClick={() => setEditor({ mode: 'history', policy: p })}>History</Button>
              {writable && (
                <>
                  <Button onClick={() => setEditor({ mode: 'version', policy: p })}>Revise</Button>
                  <Button onClick={() => setEditor({ mode: 'simulate', policy: p })}>Simulate</Button>
                </>
              )}
            </>
          )}
        />
      )}
      {queues.isError && <ErrorState message={queues.error.message} retry={() => void queues.refetch()} />}
      {editor?.mode === 'history' && editor.policy ? (
        <History base={base + '/' + editor.policy.id} close={() => setEditor(null)} />
      ) : (
        editor && (
          <RoutingEditor
            mode={editor.mode}
            policy={editor.policy}
            queues={(queues.data ?? []).filter((q) => q.kind === 'queue' && q.status === 'approved')}
            base={base}
            close={() => setEditor(null)}
            saved={async (message) => {
              setEditor(null)
              await client.invalidateQueries({ queryKey: ['routing', orgId] })
              notify(message)
            }}
          />
        )
      )}
    </>
  )
}
function History({ base, close }: { base: string; close: () => void }) {
  const versions = useQuery({
    queryKey: ['routing', base, 'versions'],
    queryFn: ({ signal }) => readDirectory<Revision>(base + '/versions', signal),
  })
  const traces = useQuery({
    queryKey: ['routing', base, 'traces'],
    queryFn: ({ signal }) => readDirectory<Trace>(base + '/simulations', signal),
  })
  return (
    <Modal title="Policy history" onClose={close}>
      <h3>Draft versions</h3>
      {versions.isError ? (
        <ErrorState message={versions.error.message} />
      ) : versions.isLoading ? (
        <Skeleton />
      ) : (
        <ol>
          {versions.data?.map((v) => (
            <li key={v.id}>
              Revision {v.version} · Queue {v.primary_queue_id}
              {v.fallback_queue_id ? ' · Fallback ' + v.fallback_queue_id : ''}
            </li>
          ))}
        </ol>
      )}
      <h3>Simulation traces</h3>
      {traces.isError ? (
        <ErrorState message={traces.error.message} />
      ) : traces.isLoading ? (
        <Skeleton />
      ) : traces.data?.length ? (
        <ul>
          {traces.data.map((t) => (
            <li key={t.id}>
              <Status>{t.decision}</Status> {t.scenario} · {t.reason} · Revision {t.version}
            </li>
          ))}
        </ul>
      ) : (
        <p>No simulations recorded.</p>
      )}
    </Modal>
  )
}
function RoutingEditor({
  mode,
  policy,
  queues,
  base,
  close,
  saved,
}: {
  mode: Mode
  policy?: Policy
  queues: Queue[]
  base: string
  close: () => void
  saved: (msg: string) => Promise<void>
}) {
  const { register, handleSubmit, watch } = useForm({
    defaultValues: {
      name: '',
      primary: '',
      fallback: '',
      carrier: '',
      scenario: 'normal',
      direction: 'inbound',
      subject: 'fixture:',
    },
  })
  const [at] = useState(() => new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'))
  const mutation = useMutation({
    mutationFn: async (v: RoutingFields) => {
      if (mode === 'simulate') {
        const res = await apiRequest<Trace>(base + '/' + policy?.id + '/simulations', {
          method: 'POST',
          body: JSON.stringify({
            version: policy?.current_version,
            scenario: v.scenario,
            direction: v.direction,
            evaluated_at: at,
            ...(v.direction === 'outbound' ? { subject_ref: v.subject } : {}),
          }),
        })
        return 'Simulation ' + res.data.decision + ' · ' + res.data.reason
      }
      const fields = {
        primary_queue_id: Number(v.primary),
        fallback_queue_id: v.fallback ? Number(v.fallback) : null,
        carrier_asset_id: v.carrier ? Number(v.carrier) : null,
      }
      await apiRequest(base + (mode === 'version' ? '/' + policy?.id + '/versions' : ''), {
        method: 'POST',
        body: JSON.stringify({
          ...fields,
          ...(mode === 'create' ? { name: v.name } : { expected_version: policy?.current_version }),
        }),
      })
      return 'Policy draft saved'
    },
    onSuccess: saved,
  })
  return (
    <Modal
      title={mode === 'create' ? 'Create policy' : mode === 'version' ? 'Revise policy' : 'Simulate policy'}
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((data) => mutation.mutate(data))}>
        {mode === 'create' && (
          <Field label="Name">
            <input required maxLength={100} {...register('name')} />
          </Field>
        )}
        {mode !== 'simulate' ? (
          <>
            <Field label="Primary approved queue">
              <select required {...register('primary')}>
                <option value="">Select queue</option>
                {queues.map((q) => (
                  <option key={q.id} value={q.id}>
                    {q.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Fallback queue">
              <select {...register('fallback')}>
                <option value="">None</option>
                {queues.map((q) => (
                  <option key={q.id} value={q.id}>
                    {q.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Published carrier asset ID (optional)">
              <input type="number" min={1} {...register('carrier')} />
            </Field>
          </>
        ) : (
          <>
            <Field label="Scenario">
              <select {...register('scenario')}>
                {['normal', 'busy', 'unavailable'].map((s) => (
                  <option key={s}>{s}</option>
                ))}
              </select>
            </Field>
            <Field label="Direction">
              <select {...register('direction')}>
                <option>inbound</option>
                <option>outbound</option>
              </select>
            </Field>
            {watch('direction') === 'outbound' && (
              <Field label="Synthetic subject reference">
                <input required {...register('subject')} />
              </Field>
            )}
          </>
        )}
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        <Button type="submit" variant="primary" disabled={mutation.isPending}>
          {mode === 'simulate' ? 'Evaluate scenario' : 'Save draft'}
        </Button>
      </form>
    </Modal>
  )
}
export default [
  {
    path: '/routing',
    title: 'Routing policies',
    group: 'Operations',
    icon: Route,
    authenticated: true,
    requiresOrg: true,
    permission: 'routing.read',
    Component: Routing,
  },
] satisfies WorkspacePage[]
