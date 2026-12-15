import { useState } from 'react'
import { CalendarClock, ListChecks } from 'lucide-react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { z } from 'zod'
import { ActionForm, Register, type InputField } from '../RegisterTools'
import { readDirectory } from '../organizations/directory'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { useDisplaySettings } from '../system/display-settings'
import { Button, ErrorState, PageHeader, Tabs } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

interface Callback {
  id: number
  subject_ref: string
  requested_at: string
  timezone: string
  cancelled_at: string | null
  eligibility: { reason: string }
}
interface Category {
  id: number
  name: string
  effect: string
}
interface Outcome {
  id: number
  subject_ref: string
  call_id: number
  category: string
  effect: string
  recorded_at: string
}
export function Records({ kind }: { kind: 'callbacks' | 'dispositions' }) {
  const display = useDisplaySettings()
  const { orgId, session, organizations, notify } = useWorkspace(),
    cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/'
  const [form, setForm] = useState(''),
    [cancel, setCancel] = useState<number | null>(null),
    [tab, selectTab] = useState('history')
  const manage =
    session?.permissions.includes('callbacks.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const lookups = useQuery({
    queryKey: ['callback-choices', orgId, form],
    enabled: ['request', 'outcome'].includes(form),
    queryFn: async ({ signal }) => {
      const lists = await readDirectory<{ id: number; name: string }>(base + 'lead-lists', signal)
      const leads: { value: string; label: string }[] = []
      for (const list of lists) {
        const records = await readDirectory<{ id: number; subject_ref: string }>(base + 'lead-lists/' + list.id + '/records', signal)
        for (const record of records) leads.push({value: String(record.id), label: record.subject_ref + ' · ' + list.name})
      }
      const [categories, calls] = form === 'outcome' ? await Promise.all([
        readDirectory<Category>(base + 'disposition-categories', signal),
        readDirectory<{id: number; correlation_id: string}>(base + 'calls', signal),
      ]) : [[], []]
      return {
        leads,
        categories: categories.map((r) => ({ value: String(r.id), label: r.name })),
        calls: calls.map((r) => ({ value: String(r.id), label: r.correlation_id })),
      }
    },
  })
  const choices = lookups.data
  const close = () => {
    setForm('')
    setCancel(null)
  }
  async function post(path: string, body: unknown) {
    await apiRequest(base + path, { method: 'POST', body: JSON.stringify(body) })
    await cache.invalidateQueries({ queryKey: ['register'] })
    notify('Register updated')
  }
  const leadField: InputField = { name: 'lead_id', label: 'Subject', options: choices?.leads ?? [] }
  return (
    <div className="grid gap-6">
      <PageHeader
        title={kind === 'callbacks' ? 'Callbacks' : 'Dispositions'}
        description={
          kind === 'callbacks'
            ? 'Requested times and current contact eligibility'
            : 'Organization outcomes and opt-out history'
        }
      >
        {manage && (
          <Button
            variant="primary"
            onClick={() =>
              setForm(kind === 'callbacks' ? 'request' : tab === 'categories' ? 'category' : 'outcome')
            }
          >
            {kind === 'callbacks'
              ? 'Record request'
              : tab === 'categories'
                ? 'New category'
                : 'Record outcome'}
          </Button>
        )}
      </PageHeader>
      {kind === 'callbacks' ? (
        <Register<Callback>
          dated
          key={base}
          title="Requested callbacks"
          url={base + 'callbacks'}
          empty="No requested callbacks"
          columns={[
            { id: 'subject', label: 'Subject', value: (r) => r.subject_ref },
            {
              id: 'time',
              label: 'Requested time',
              value: (r) =>
                new Date(r.requested_at).toLocaleString(undefined, { timeZone: r.timezone, hour12: display.callback_time_24hour ? false : undefined }) +
                ' ' +
                r.timezone,
            },
            { id: 'state', label: 'Status', value: (r) => (r.cancelled_at ? 'Cancelled' : 'Requested') },
            {
              id: 'eligibility',
              label: 'Ineligibility reason',
              value: (r) => r.eligibility.reason.replaceAll('_', ' '),
            },
          ]}
          actions={
            manage
              ? (r) => !r.cancelled_at && <Button onClick={() => setCancel(r.id)}>Cancel request</Button>
              : undefined
          }
        />
      ) : (
        <>
          <Tabs
            label="Disposition views"
            tabs={[
              { id: 'history', label: 'History' },
              { id: 'categories', label: 'Categories' },
            ]}
            value={tab}
            onChange={selectTab}
          />
          {tab === 'categories' ? (
            <Register<Category>
              title="Outcome categories"
              url={base + 'disposition-categories'}
              empty="No outcome categories"
              columns={[
                { id: 'name', label: 'Category', value: (r) => r.name },
                { id: 'effect', label: 'Suppression effect', value: (r) => r.effect.replaceAll('_', ' ') },
              ]}
            />
          ) : (
            <Register<Outcome>
              dated
              title="Outcome history"
              url={base + 'dispositions'}
              empty="No recorded outcomes"
              columns={[
                { id: 'subject', label: 'Subject', value: (r) => r.subject_ref },
                { id: 'category', label: 'Category', value: (r) => r.category },
                { id: 'call', label: 'Call ID', value: (r) => r.call_id },
                { id: 'time', label: 'Recorded', value: (r) => new Date(r.recorded_at).toLocaleString() },
              ]}
            />
          )}
        </>
      )}
      {['request', 'outcome'].includes(form) &&
        !choices &&
        (lookups.isError ? (
          <ErrorState message={lookups.error.message} retry={() => void lookups.refetch()} />
        ) : (
          <p role="status">Loading available records…</p>
        ))}
      {choices &&
      ['request', 'outcome'].includes(form) &&
      (!choices.leads.length ||
        (form === 'outcome' && (!choices.calls.length || !choices.categories.length))) ? (
        <div className="panel p-4" role="status">
          Add an authorized lead{form === 'outcome' ? ', a simulated call and an outcome category' : ''}{' '}
          before recording this entry. <Button onClick={close}>Close</Button>
        </div>
      ) : choices && form === 'request' ? (
        <ActionForm
          title="Record callback request"
          fields={[
            leadField,
            { name: 'time', label: 'Requested time in your local timezone', type: 'datetime-local' },
          ]}
          schema={z.object({ lead_id: z.string().min(1), time: z.string().min(1) })}
          onClose={close}
          onSave={(v) =>
            post('callbacks', {
              lead_id: Number(v.lead_id),
              requested_at: new Date(v.time ?? '').toISOString(),
              timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            })
          }
        />
      ) : (
        choices &&
        form === 'outcome' && (
          <ActionForm
            title="Record outcome"
            fields={[
              leadField,
              { name: 'call_id', label: 'Simulated call', options: choices.calls },
              { name: 'category_id', label: 'Category', options: choices.categories },
            ]}
            schema={z.object({})}
            onClose={close}
            onSave={(v) =>
              post('dispositions', {
                lead_id: Number(v.lead_id),
                call_id: Number(v.call_id),
                category_id: Number(v.category_id),
              })
            }
          />
        )
      )}
      {form === 'category' && (
        <ActionForm
          title="New disposition category"
          fields={[
            { name: 'name', label: 'Name' },
            { name: 'effect', label: 'Suppression effect', options: ['none', 'opt_out'] },
          ]}
          schema={z.object({ name: z.string().min(1).max(80) })}
          onClose={close}
          onSave={(v) => post('disposition-categories', v)}
        />
      )}
      {cancel !== null && (
        <ActionForm
          title="Cancel this requested callback?"
          fields={[]}
          submitLabel="Cancel request"
          schema={z.object({})}
          onClose={close}
          onSave={() => post('callbacks/' + cancel + '/cancel', {})}
        />
      )}
    </div>
  )
}
export default [
  {
    path: '/callbacks',
    title: 'Callbacks',
    group: 'Operations',
    icon: CalendarClock,
    Component: () => <Records kind="callbacks" />,
  },
  {
    path: '/dispositions',
    title: 'Dispositions',
    group: 'Operations',
    icon: ListChecks,
    Component: () => <Records kind="dispositions" />,
  },
].map((page) => ({
  ...page,
  authenticated: true,
  requiresOrg: true,
  permission: 'callbacks.read',
})) satisfies WorkspacePage[]
