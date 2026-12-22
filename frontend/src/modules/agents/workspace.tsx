import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { FlaskConical, Headset, Pencil, Plus, RotateCw, Trash2 } from 'lucide-react'
import { DataTable } from '../../DataTable'
import { Button, ErrorState, Field, Modal, PageHeader, Skeleton, Status, formatStamp } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

interface Lead {
  id: number
  name: string
  active: boolean
  role?: string
  memberships?: { organization_id: number }[]
}

interface Agent {
  id: number
  name: string
  provider_id: string
  state: string
  observed_at: string | null
  user_id?: number | null
  campaign?: string | null
  user_group?: string | null
  extension?: string | null
  team_lead_id?: number | null
  team_lead?: string | null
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
  simulate: 'Simulate state (test a state change)',
  replay: 'Replay events (re-run the provider fixture)',
  archive: 'Delete',
} as const
const actionIcons = { rename: Pencil, simulate: FlaskConical, replay: RotateCw, archive: Trash2 } as const
type Action = 'register' | 'rename' | 'simulate' | 'archive' | 'replay'
interface Target {
  action: Action
  row?: Agent
}

function AgentRegistry() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const client = useQueryClient()
  const [target, setTarget] = useState<Target | null>(null)
  const [campaign, setCampaign] = useState('')
  const [group, setGroup] = useState('')
  const prefix = '/api/v1/organizations/' + orgId + '/agents'
  const rows = useQuery({
    queryKey: ['agents', orgId],
    enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Agent>(prefix, signal),
  })
  const leads = useQuery({
    queryKey: ['agents', 'team-leads', orgId],
    enabled: !!orgId,
    retry: false,
    queryFn: ({ signal }) => readDirectory<Lead>('/api/v1/identity/users', signal),
  })
  const teamLeads = (leads.data ?? []).filter((u) => u.role === 'team_lead' && u.active && (u.memberships ?? []).some((m) => m.organization_id === orgId))
  const setLead = useMutation({
    mutationFn: ({ id, lead }: { id: number; lead: number | null }) =>
      apiRequest(prefix + '/' + id, { method: 'PATCH', body: JSON.stringify({ team_lead_id: lead }) }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ['agents', orgId] })
      notify('Team Lead saved')
    },
    onError: (error) => notify(error instanceof Error ? error.message : 'The Team Lead could not be saved.'),
  })
  const all = rows.data ?? []
  const campaigns = [...new Set(all.map((r) => r.campaign).filter((c): c is string => !!c))].sort()
  const groups = [...new Set(all.filter((r) => !campaign || r.campaign === campaign).flatMap((r) => (r.user_group ?? '').split(', ')).filter(Boolean))].sort()
  const shown = all.filter((r) => (!campaign || r.campaign === campaign) && (!group || (r.user_group ?? '').split(', ').includes(group)))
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
        <>
        <div className="flex flex-wrap items-center gap-3 pb-3">
          <label className="flex items-center gap-2 text-sm">Campaign
            <select value={campaign} onChange={(e) => { setCampaign(e.target.value); setGroup('') }}><option value="">All campaigns</option>{campaigns.map((c) => <option key={c}>{c}</option>)}</select>
          </label>
          <label className="flex items-center gap-2 text-sm">User group
            <select value={group} onChange={(e) => setGroup(e.target.value)}><option value="">All groups</option>{groups.map((g) => <option key={g}>{g}</option>)}</select>
          </label>
        </div>
        <DataTable
          title="Registered agents"
          rows={shown}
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
            {
              id: 'lead',
              label: 'Team Lead',
              value: (r) => r.team_lead ?? '',
              render: (r) =>
                allowed ? (
                  <select
                    aria-label={'Team Lead of ' + r.name}
                    value={r.team_lead_id ?? ''}
                    disabled={setLead.isPending}
                    onChange={(e) => setLead.mutate({ id: r.id, lead: e.target.value ? Number(e.target.value) : null })}
                  >
                    <option value="">{teamLeads.length ? 'No Team Lead' : 'No Team Lead yet'}</option>
                    {teamLeads.map((u) => (
                      <option key={u.id} value={u.id}>{u.name}</option>
                    ))}
                  </select>
                ) : (
                  r.team_lead ?? '—'
                ),
            },
            { id: 'campaign', label: 'Campaign', value: (r) => r.campaign ?? '', render: (r) => r.campaign ?? '—' },
            { id: 'group', label: 'User group', value: (r) => r.user_group ?? '', render: (r) => r.user_group ?? '—' },
            { id: 'extension', label: 'Extension', value: (r) => r.extension ?? '', render: (r) => r.extension ?? '—' },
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
                    {(['rename', 'simulate', 'replay', 'archive'] as const).map((action) => {
                      const Icon = actionIcons[action]
                      return (
                        <Button
                          key={action}
                          variant={action === 'archive' ? 'danger' : 'quiet'}
                          title={actionLabels[action]}
                          className={'btn-icon ' + (action === 'archive' ? 'btn-icon-danger' : '')}
                          aria-label={actionLabels[action] + ': ' + row.name}
                          onClick={() => setTarget({ action, row })}
                        >
                          <Icon size={15} aria-hidden="true" />
                        </Button>
                      )
                    })}
                  </>
                )
              : undefined
          }
        />
        </>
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
        return 'Agent deleted'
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
    archive: 'Delete agent',
  }
  return (
    <Modal
      title={titles[action]}
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((fields) => mutation.mutate(fields))}>
        {action === 'archive' && <p>Delete {row?.name} from Manage Agents? Its sign-in account stays; delete that under Users if the person has left.</p>}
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
