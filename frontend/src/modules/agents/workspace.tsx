import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Headset, Plus } from 'lucide-react'
import { DataTable } from '../../DataTable'
import { Button, ErrorState, Field, Modal, PageHeader, Skeleton, Status, formatStamp } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Agent {
  id: number
  name: string
  provider_id: string
  state: string
  observed_at: string | null
}
const stateTones = {
  available: 'good',
  connected: 'good',
  paused: 'warn',
  wrap_up: 'warn',
  unknown: 'warn',
  offline: 'neutral',
} as const
const actionLabels = {
  rename: 'Rename',
  simulate: 'Simulate state',
  replay: 'Replay events',
  archive: 'Archive…',
} as const
type Action = 'register' | 'rename' | 'simulate' | 'archive' | 'replay'
interface Target {
  action: Action
  row?: Agent
}

function AgentRegistry() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const client = useQueryClient()
  const [target, setTarget] = useState<Target | null>(null)
  const prefix = '/api/v1/organizations/' + orgId + '/agents'
  const rows = useQuery({
    queryKey: ['agents', orgId],
    enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Agent>(prefix, signal),
  })
  const allowed =
    session?.permissions.includes('agents.manage') &&
    ['manager', 'owner'].includes(organizations.find((org) => org.id === orgId)?.role ?? '')
  return (
    <>
      <PageHeader
        title="Manage Agents"
        description="Agents in this organization and the latest state each one reported."
      >
        {allowed && (
          <Button variant="primary" onClick={() => setTarget({ action: 'register' })}>
            <Plus size={16} />
            Register agent
          </Button>
        )}
      </PageHeader>
      {rows.isLoading ? (
        <Skeleton />
      ) : rows.isError ? (
        <ErrorState message={rows.error.message} retry={() => void rows.refetch()} />
      ) : (
        <DataTable
          title="Registered agents"
          rows={rows.data ?? []}
          rowId={(r) => r.id}
          empty="No agents yet"
          emptyDescription="An agent links a name to a provider reference. Register one to see its state here once the provider reports it."
          emptyAction={
            allowed ? (
              <Button variant="primary" onClick={() => setTarget({ action: 'register' })}>
                <Plus size={16} />
                Register agent
              </Button>
            ) : undefined
          }
          columns={[
            { id: 'name', label: 'Agent', value: (r) => r.name },
            { id: 'mapping', label: 'Provider ID', value: (r) => r.provider_id },
            {
              id: 'state',
              label: 'State',
              value: (r) => r.state,
              render: (r) => (
                <Status tone={stateTones[r.state as keyof typeof stateTones] ?? 'neutral'}>
                  {r.state.replaceAll('_', ' ')}
                </Status>
              ),
            },
            {
              id: 'observed',
              label: 'Last update',
              value: (r) => r.observed_at ?? '',
              render: (r) => formatStamp(r.observed_at, 'Not reported yet'),
            },
          ]}
          actionLabel={(r) => r.name}
          actions={
            allowed
              ? (row) => (
                  <>
                    {(['rename', 'simulate', 'replay', 'archive'] as const).map((action) => (
                      <Button
                        key={action}
                        variant={action === 'archive' ? 'danger' : 'quiet'}
                        onClick={() => setTarget({ action, row })}
                      >
                        {actionLabels[action]}
                      </Button>
                    ))}
                  </>
                )
              : undefined
          }
        />
      )}
      {target && (
        <AgentAction
          base={prefix}
          orgId={orgId!}
          target={target}
          close={() => setTarget(null)}
          saved={async (message) => {
            setTarget(null)
            await client.invalidateQueries({ queryKey: ['agents', orgId] })
            notify(message)
          }}
        />
      )}
    </>
  )
}
function AgentAction({
  base,
  orgId,
  target,
  close,
  saved,
}: {
  base: string
  orgId: number
  target: Target
  close: () => void
  saved: (message: string) => Promise<void>
}) {
  const { action, row } = target
  const { register, handleSubmit } = useForm({
    defaultValues: { name: row?.name ?? '', ref: 'mock:' + orgId + ':', state: 'available' },
  })
  const [eventId] = useState(() => crypto.randomUUID())
  const [observedAt] = useState(() => new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'))
  const mutation = useMutation({
    mutationFn: async (fields: { name: string; ref: string; state: string }) => {
      const path = base + (row ? '/' + row.id : '')
      if (action === 'register') {
        await apiRequest(path, {
          method: 'POST',
          body: JSON.stringify({ name: fields.name.trim(), provider_id: fields.ref.trim() }),
        })
        return 'Agent registered'
      }
      if (action === 'rename') {
        await apiRequest(path, { method: 'PATCH', body: JSON.stringify({ name: fields.name.trim() }) })
        return 'Agent renamed'
      }
      if (action === 'archive') {
        await apiRequest(path, { method: 'DELETE' })
        return 'Agent archived'
      }
      const res = await apiRequest<{ outcome: string }>(
        path + (action === 'replay' ? '/replay' : '/simulations'),
        {
          method: 'POST',
          ...(action === 'simulate'
            ? { body: JSON.stringify({ state: fields.state, event_id: eventId, observed_at: observedAt }) }
            : {}),
        },
      )
      return 'Synthetic observation: ' + res.data.outcome
    },
    onSuccess: saved,
  })
  const titles = {
    register: 'Register agent',
    rename: 'Rename agent',
    simulate: 'Simulate agent state',
    replay: 'Replay provider fixture',
    archive: 'Archive agent',
  }
  return (
    <Modal
      title={titles[action]}
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((fields) => mutation.mutate(fields))}>
        {action === 'archive' && <p>Archive {row?.name} and retain its observation history?</p>}
        {action === 'replay' && <p>Replay synthetic source events for {row?.name}?</p>}
        {(action === 'register' || action === 'rename') && (
          <Field label="Name">
            <input {...register('name')} required maxLength={100} />
          </Field>
        )}
        {action === 'register' && (
          <Field label="Mock provider reference">
            <input
              {...register('ref')}
              required
              maxLength={120}
              placeholder={'mock:' + orgId + ':operator-01'}
            />
          </Field>
        )}
        {action === 'simulate' && (
          <Field label="Simulated state">
            <select {...register('state')}>
              {['available', 'paused', 'connected', 'wrap_up', 'offline', 'unknown'].map((s) => (
                <option key={s}>{s}</option>
              ))}
            </select>
          </Field>
        )}
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        <div className="flex justify-end gap-2">
          <Button disabled={mutation.isPending} onClick={close}>
            Cancel
          </Button>
          <Button
            type="submit"
            variant={action === 'archive' ? 'danger' : 'primary'}
            disabled={mutation.isPending}
          >
            {titles[action]}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
export default [
  {
    path: '/agents',
    title: 'Manage Agents',
    group: 'Operations',
    icon: Headset,
    authenticated: true,
    permission: 'agents.read',
    requiresOrg: true,
    Component: AgentRegistry,
  },
] satisfies WorkspacePage[]
