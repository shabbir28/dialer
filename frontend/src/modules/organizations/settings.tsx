import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Button, ErrorState, Field, Modal, Skeleton } from '../../ui'
import { DataTable } from '../../DataTable'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory, type OrgSettings } from './directory'

export function OrganizationSettings({ id, canEdit }: { id: number; canEdit: boolean }) {
  const [editing, setEditing] = useState(false)
  const base = '/api/v1/organizations/' + id + '/settings'
  const client = useQueryClient()
  const { notify } = useWorkspace()
  const latest = useQuery({
    queryKey: ['directory', base],
    queryFn: ({ signal }) => apiRequest<OrgSettings>(base, { signal }),
  })
  const history = useQuery({
    queryKey: ['directory', base, 'history'],
    queryFn: ({ signal }) => readDirectory<OrgSettings>(base + '/history', signal),
  })
  if (latest.isLoading) return <Skeleton label="Loading settings" />
  if (!latest.data)
    return (
      <ErrorState
        message={latest.error?.message ?? 'Settings unavailable'}
        retry={() => void latest.refetch()}
      />
    )
  const settings = latest.data.data
  return (
    <div className="space-y-4">
      <section className="panel p-6">
        <div className="flex items-start justify-between gap-4">
          <h2>Organization settings</h2>
          {canEdit && <Button onClick={() => setEditing(true)}>Edit settings</Button>}
        </div>
        <dl className="mt-4 grid gap-4 sm:grid-cols-3">
          <div>
            <dt className="text-xs text-[var(--muted)]">Time zone</dt>
            <dd className="mt-1 font-medium">{settings.timezone}</dd>
          </div>
          <div>
            <dt className="text-xs text-[var(--muted)]">Week starts</dt>
            <dd className="mt-1 font-medium capitalize">{settings.week_start}</dd>
          </div>
          <div>
            <dt className="text-xs text-[var(--muted)]">Revision</dt>
            <dd className="mt-1 font-medium">{settings.version === 0 ? 'Default (not yet edited)' : 'v' + settings.version}</dd>
          </div>
        </dl>
      </section>
      {history.isError ? (
        <ErrorState message={history.error.message} retry={() => void history.refetch()} />
      ) : history.isLoading ? (
        <Skeleton label="Loading history" />
      ) : (
        <DataTable
          title="Settings history"
          rows={history.data ?? []}
          rowId={(r) => r.version}
          empty="No settings revisions"
          columns={[
            { id: 'version', label: 'Version', value: (r) => r.version },
            { id: 'timezone', label: 'Time zone', value: (r) => r.timezone },
            { id: 'week_start', label: 'Week starts', value: (r) => r.week_start },
            { id: 'changed_at', label: 'Changed', value: (r) => r.changed_at ?? '' },
          ]}
        />
      )}
      {editing && (
        <SettingsForm
          settings={settings}
          base={base}
          close={() => setEditing(false)}
          saved={async () => {
            setEditing(false)
            await client.invalidateQueries({ queryKey: ['directory', base] })
            notify('Settings saved')
          }}
        />
      )}
    </div>
  )
}
function SettingsForm({
  settings,
  base,
  close,
  saved,
}: {
  settings: OrgSettings
  base: string
  close: () => void
  saved: () => Promise<void>
}) {
  const { register, handleSubmit } = useForm({
    defaultValues: { timezone: settings.timezone, week_start: settings.week_start },
  })
  const mutation = useMutation({
    mutationFn: (fields: { timezone: string; week_start: string }) =>
      apiRequest(base, {
        method: 'POST',
        body: JSON.stringify({
          expected_version: settings.version,
          timezone: z.string().trim().min(1).max(64).parse(fields.timezone),
          week_start: z.enum(['monday', 'sunday']).parse(fields.week_start),
        }),
      }),
    onSuccess: saved,
  })
  return (
    <Modal
      title="Edit settings"
      onClose={() => {
        if (!mutation.isPending) close()
      }}
    >
      <form className="space-y-4" onSubmit={handleSubmit((f) => mutation.mutate(f))}>
        <Field label="IANA time zone">
          <input {...register('timezone')} maxLength={64} required />
        </Field>
        <Field label="Week starts">
          <select {...register('week_start')}>
            <option value="monday">Monday</option>
            <option value="sunday">Sunday</option>
          </select>
        </Field>
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        <div className="flex justify-end gap-2">
          <Button onClick={close} disabled={mutation.isPending}>
            Cancel
          </Button>
          <Button type="submit" variant="primary" disabled={mutation.isPending}>
            Save revision
          </Button>
        </div>
      </form>
    </Modal>
  )
}
