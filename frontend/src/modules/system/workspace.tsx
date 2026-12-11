import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Activity, RefreshCw } from 'lucide-react'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import PlatformSettings from './PlatformSettings'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'

interface Metrics {
  observed_at: string
  postgresql: string
  redis: string
  reverb: string
  worker: string
  failed_jobs: number | null
  postgresql_latency_ms: number | null
  alerts: { component: string; reason: string }[]
}
interface Settings {
  revision: number
  failed_jobs_threshold: number
  heartbeat_window_seconds: number
  provider: string
  cache_driver: string
  queue_driver: string
}
function Health() {
  const { session, notify } = useWorkspace(),
    query = useQueryClient(),
    [edit, setEdit] = useState(false)
  const canReadSettings = session?.permissions.includes('settings.read') === true
  const metrics = useQuery({
    queryKey: ['system', 'metrics'],
    queryFn: ({ signal }) => apiRequest<Metrics>('/api/v1/system/metrics', { signal }),
  })
  const settings = useQuery({
    queryKey: ['system', 'settings'],
    enabled: canReadSettings,
    queryFn: ({ signal }) => apiRequest<Settings>('/api/v1/system/settings', { signal }),
  })
  const state = metrics.data?.data,
    config = canReadSettings ? settings.data?.data : undefined
  return (
    <>
      <PageHeader title="System administration" description={canReadSettings ? 'Private dependency checks and alert thresholds' : 'Private dependency checks and active alerts'}>
        <Button disabled={metrics.isFetching} onClick={() => void metrics.refetch()}>
          <RefreshCw size={16} />
          Check services
        </Button>
      </PageHeader>
      {metrics.isError ? (
        <ErrorState message={metrics.error.message} retry={() => void metrics.refetch()} />
      ) : state ? (
        <div className="space-y-4">
          <section className="panel p-6">
            <h2>Service checks</h2>
            <dl className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              {(['postgresql', 'redis', 'reverb', 'worker'] as const).map((k) => (
                <div key={k}>
                  <dt>
                    {k === 'postgresql'
                      ? 'PostgreSQL'
                      : k === 'redis'
                        ? 'Redis'
                        : k === 'reverb'
                          ? 'Reverb'
                          : 'Queue worker'}
                  </dt>
                  <dd>
                    <Status
                      tone={
                        ['up', 'recent'].includes(state[k])
                          ? 'good'
                          : state[k] === 'synchronous'
                            ? 'neutral'
                            : 'warn'
                      }
                    >
                      {state[k]}
                    </Status>
                  </dd>
                </div>
              ))}
            </dl>
            <p>
              PostgreSQL query {state.postgresql_latency_ms ?? '—'} ms · Failed jobs{' '}
              {state.failed_jobs ?? '—'} · Checked {state.observed_at}
            </p>
          </section>
          <section className="panel p-6">
            <h2>Active alerts</h2>
            {state.alerts.length ? (
              <ul>
                {state.alerts.map((a) => (
                  <li key={a.component + a.reason}>
                    {a.component} · {a.reason.replaceAll('_', ' ')}
                  </li>
                ))}
              </ul>
            ) : (
              <EmptyState title="No active alerts" />
            )}
          </section>
        </div>
      ) : (
        <Skeleton />
      )}
      {canReadSettings && settings.isError ? (
        <ErrorState message={settings.error.message} retry={() => void settings.refetch()} />
      ) : (
        config && (
          <section className="panel p-6">
            <h2>Runtime settings</h2>
            <dl className="grid gap-4 sm:grid-cols-3">
              <div>
                <dt>Provider</dt>
                <dd>{config.provider}</dd>
              </div>
              <div>
                <dt>Cache</dt>
                <dd>{config.cache_driver}</dd>
              </div>
              <div>
                <dt>Queue</dt>
                <dd>{config.queue_driver}</dd>
              </div>
              <div>
                <dt>Failed jobs threshold</dt>
                <dd>{config.failed_jobs_threshold}</dd>
              </div>
              <div>
                <dt>Worker heartbeat window</dt>
                <dd>{config.heartbeat_window_seconds} s</dd>
              </div>
            </dl>
            {session?.permissions.includes('system.manage') && (
              <Button onClick={() => setEdit(true)}>Edit alert thresholds</Button>
            )}
          </section>
        )
      )}
      {edit && config && (
        <Thresholds
          settings={config}
          close={() => setEdit(false)}
          saved={async () => {
            setEdit(false)
            await query.invalidateQueries({ queryKey: ['system'] })
            notify('Alert thresholds saved')
          }}
        />
      )}
    </>
  )
}
function Thresholds({
  settings,
  close,
  saved,
}: {
  settings: Settings
  close: () => void
  saved: () => Promise<void>
}) {
  const { register, handleSubmit } = useForm({
    defaultValues: { failed: settings.failed_jobs_threshold, window: settings.heartbeat_window_seconds },
  })
  const save = useMutation({
    mutationFn: (v: { failed: number; window: number }) =>
      apiRequest('/api/v1/system/settings', {
        method: 'PATCH',
        body: JSON.stringify({
          expected_revision: settings.revision,
          failed_jobs_threshold: Number(v.failed),
          heartbeat_window_seconds: Number(v.window),
        }),
      }),
    onSuccess: saved,
  })
  return (
    <Modal
      title="Edit alert thresholds"
      onClose={() => {
        if (!save.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((v) => save.mutate(v))}>
        <Field label="Failed job count">
          <input type="number" min={1} max={10000} required {...register('failed')} />
        </Field>
        <Field label="Worker heartbeat window (seconds)">
          <input type="number" min={10} max={3600} required {...register('window')} />
        </Field>
        {save.isError && <ErrorState message={save.error.message} />}
        <Button type="submit" variant="primary" disabled={save.isPending}>
          Save thresholds
        </Button>
      </form>
    </Modal>
  )
}
/** Service health and alert thresholds, plus every platform-wide system setting of the original admin page. */
function System() {
  const { session } = useWorkspace()
  const [tab, setTab] = useState<'health' | 'settings'>('health')
  const canSettings = session?.permissions.includes('settings.read') === true
  return (
    <>
      {canSettings && <Tabs label="System administration sections" tabs={[{ id: 'health', label: 'Service health' }, { id: 'settings', label: 'System settings' }]} value={tab} onChange={setTab} />}
      {canSettings && tab === 'settings' ? <PlatformSettings /> : <Health />}
    </>
  )
}
export default [
  {
    path: '/system',
    title: 'System administration',
    group: 'Administration',
    icon: Activity,
    authenticated: true,
    permission: 'system.read',
    Component: System,
  },
] satisfies WorkspacePage[]
