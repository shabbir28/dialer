import { useState } from 'react'
import { CampaignWorkspace } from './CampaignWorkspace'
import { CampaignsModule } from '../campaigns/CampaignsModule'
import { OutboundInventory } from './OutboundInventory'
import { ExtensionImport } from './ExtensionImport'
import { downloadInventory } from '../inventory-csv'
import { CampaignOptions, type OptionValues } from './CampaignOptions'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { Cable, Flag, Phone, Plus, Server, Settings } from 'lucide-react'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import {
  Button,
  DirtyFormGuard,
  EmptyState,
  ErrorState,
  Field,
  Modal,
  PageHeader,
  RegisterSummary,
  Skeleton,
  Status,
} from '../../ui'
import { DataTable } from '../../DataTable'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'

const catalog = {
  campaigns: {
    title: 'Campaigns',
    noun: 'campaign',
    description:
      'Manage campaign names, codes and types. Select a campaign to open its settings and version history.',
    segment: 'campaigns',
    kinds: ['service', 'outreach'],
    states: ['active', 'paused'],
    example: 'service-desk',
  },
  carriers: {
    title: 'SIP Trunks',
    noun: 'asset',
    description:
      'Track SIP endpoints, servers and trunks. Compare approved configuration with synthetic health observations.',
    segment: 'carrier-assets',
    kinds: ['server', 'endpoint', 'carrier'],
    states: ['online', 'maintenance', 'offline'],
    example: 'lab-trunk',
  },
}
type Domain = keyof typeof catalog
export type RecordRow = {
  id: number
  name: string
  code: string
  kind: string
  provider_key: string | null
  current_version: number
  archived_at: string | null
}
type Version = {
  id: number
  version: number
  base_version: number
  desired_state: string
  options?: OptionValues
  rollback_plan: string
  author_id: number
  reviewer_id: number | null
  review_state: 'draft' | 'approved' | 'published'
}
type Comparison = {
  desired_state: string | null
  observed_state: string
  observed_at: string | null
  comparison: string
}
type RecordFields = {
  name: string
  code: string
  kind: string
  provider_key: string
  desired_state: string
  rollback_plan: string
}
type Operation = { kind: 'create' | 'edit' | 'archive' | 'draft'; record?: RecordRow; options?: OptionValues }

type AssetKind = 'carrier' | 'endpoint' | 'server'
type RegistryView = { domain: Domain; settings?: boolean; assetKind?: AssetKind }
const assets = {
  carrier: {
    title: 'SIP Trunks',
    noun: 'carrier',
    description: 'Manage carrier trunks and their local configuration records.',
  },
  endpoint: {
    title: 'Extensions',
    noun: 'phone',
    description: 'Manage SIP endpoint inventory and compare local settings with synthetic observations.',
  },
  server: {
    title: 'Servers',
    noun: 'server',
    description: 'Manage telephony server inventory and review its local configuration history.',
  },
}

function Registry(props: RegistryView) {
  const { orgId } = useWorkspace()
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <ScopedRegistry
      key={[orgId, props.domain, props.assetKind, props.settings].join('-')}
      orgId={orgId}
      {...props}
    />
  )
}

function ScopedRegistry({ orgId, domain, settings, assetKind }: RegistryView & { orgId: number }) {
  const { session, organizations, notify } = useWorkspace()
  const permissions = session?.permissions ?? []
  const role = organizations.find((org) => org.id === orgId)?.role
  const canWrite = !!role && ['owner', 'manager'].includes(role) && permissions.includes(domain + '.manage')
  const catalogEntry = catalog[domain]
  const base = '/api/v1/organizations/' + orgId + '/' + catalogEntry.segment
  const cache = useQueryClient()
  const [params, setParams] = useSearchParams()
  const selected = Number(params.get('record'))
  const pathname = useLocation().pathname
  const prefix = pathname.startsWith('/tools/') ? '/tools' : '/admin'
  const settingsTitle = domain === 'campaigns' ? 'Campaign Settings' : 'Carrier Settings'
  const inventory = assetKind ? assets[assetKind] : catalogEntry
  const separateSettings = domain === 'campaigns' || assetKind === 'carrier'
  const setSelected = (id: number) => setParams(id ? { record: String(id) } : {})
  const [operation, setOperation] = useState<Operation | null>(null)
  const [importing,setImporting]=useState(false)
  const rows = useQuery({
    queryKey: ['registry', base],
    queryFn: ({ signal }) => readDirectory<RecordRow>(base, signal),
  })
  const records = rows.data?.filter((row) => !assetKind || row.kind === assetKind) ?? []
  const chosen = records.find((row) => row.id === selected)
  async function changed(message: string) {
    await cache.invalidateQueries({ queryKey: ['registry', base] })
    setOperation(null)
    notify(message)
  }
  return (
    <>
      <PageHeader
        title={settings ? settingsTitle : inventory.title}
        description={
          settings
            ? 'Select a record to review its desired state, draft changes and inspect its version history.'
            : inventory.description
        }
      >
        <Button disabled={rows.isFetching} onClick={() => void rows.refetch()}>{rows.isFetching ? 'Refreshing…' : 'Refresh'}</Button>
        {!settings && canWrite && (
          <Button variant="primary" onClick={() => setOperation({ kind: 'create' })}>
            <Plus size={16} />
            {assetKind === 'carrier' ? 'New trunk' : assetKind === 'endpoint' ? 'New extension' :
              (domain === 'campaigns' ? 'New ' : 'Add ') + inventory.noun}
          </Button>
        )}
        {assetKind === 'carrier' && <Link className="btn btn-secondary" to={prefix+'/sip-profiles'}>SIP trunk profiles</Link>}
        {assetKind === 'carrier' && <Link className="btn btn-secondary" to={prefix+'/load-balancing'}>Load balancing</Link>}
        {assetKind === 'server' && <Link className="btn btn-secondary" to={prefix+'/load-balancing'}>Load balancing</Link>}
        {assetKind === 'endpoint' && <Link className="btn btn-secondary" to={prefix+'/extension-profiles'}>Extension settings</Link>}
        {assetKind==='endpoint' && canWrite && <Button onClick={()=>setImporting(true)}>Import CSV</Button>}
        {assetKind==='endpoint' && <Button disabled={!rows.isSuccess} onClick={()=>downloadInventory('extensions.csv',
          [['Code','Name','Status'],...records.map(r=>[r.code,r.name,r.archived_at?'Archived':'Current'])])}>Export CSV</Button>}
      </PageHeader>
      {rows.isLoading ? (
        <Skeleton label={'Loading ' + inventory.title} />
      ) : rows.isError ? (
        <ErrorState message={rows.error.message} retry={() => void rows.refetch()} />
      ) : settings ? (
        <section className="panel p-4">
          <Field label={domain === 'campaigns' ? 'Campaign' : 'Carrier trunk'}>
            <select value={chosen?.id ?? ''} onChange={(event) => setSelected(Number(event.target.value))}>
              <option value="">Select {inventory.noun}</option>
              {records.map((row) => (
                <option key={row.id} value={row.id}>
                  {row.name} · {row.code}
                </option>
              ))}
            </select>
          </Field>
          {!records.length && (
            <EmptyState
              title={domain === 'campaigns' ? 'No campaigns available' : 'No carrier trunks available'}
            >
              <Link className="text-link" to={prefix + '/' + domain}>
                Open {inventory.title}
              </Link>
            </EmptyState>
          )}
        </section>
      ) : (
        <>
          <RegisterSummary
            metrics={[
              { label: 'Current', value: records.filter((row) => !row.archived_at).length },
              {
                label: 'With a published version',
                value: records.filter((row) => !row.archived_at && row.current_version > 0).length,
              },
              { label: 'Archived', value: records.filter((row) => row.archived_at).length },
            ]}
          />
          <DataTable
            title={domain === 'campaigns' ? 'Campaigns' : inventory.title}
            rows={records}
            rowId={(row) => row.id}
            columns={[
              {
                id: 'name',
                label: 'Name',
                value: (row) => row.name,
                render: (row) => (
                  <button className="btn btn-quiet" onClick={() => setSelected(row.id)}>
                    {row.name}
                  </button>
                ),
              },
              { id: 'code', label: 'Code', value: (row) => row.code },
              { id: 'kind', label: 'Type', value: (row) => row.kind },
              {
                id: 'version',
                label: 'Local version',
                value: (row) => row.current_version,
                render: (row) => row.current_version || 'Unpublished',
              },
              {
                id: 'status',
                label: 'Status',
                value: (row) => (row.archived_at ? 'Archived' : 'Current'),
                render: (row) => <Status>{row.archived_at ? 'Archived' : 'Current'}</Status>,
              },
            ]}
            filter={
              assetKind
                ? undefined
                : {
                    label: 'Type',
                    options: catalogEntry.kinds.map((value) => ({ value, label: value })),
                    match: (row, value) => row.kind === value,
                  }
            }
            actions={
              canWrite
                ? (row) =>
                    !row.archived_at && (
                      <>
                        <Button onClick={() => setOperation({ kind: 'edit', record: row })}>Edit</Button>
                        <Button onClick={() => setOperation({ kind: 'archive', record: row })}>
                          Archive
                        </Button>
                      </>
                    )
                : undefined
            }
          />
        </>
      )}
      {chosen && !settings && separateSettings && (
        <section className="panel p-6 mt-6">
          <h2>{chosen.name}</h2>
          <p className="mt-2">
            {chosen.code} · {chosen.kind} · {chosen.archived_at ? 'Archived' : 'Current'}
          </p>
          <Link className="btn mt-4" to={prefix + '/' + domain + '/settings?record=' + chosen.id}>
            {settingsTitle}
          </Link>
        </section>
      )}
      {chosen && (settings || !separateSettings) && (
        <Review
          key={chosen.id}
          row={chosen}
          domain={domain}
          base={base}
          owner={canWrite && role === 'owner'}
          userId={session?.id}
          draft={
            canWrite && !chosen.archived_at
              ? (options) => setOperation({ kind: 'draft', record: chosen, options })
              : undefined
          }
          changed={changed}
        />
      )}
      {operation && (
        <RecordForm
          key={operation.kind}
          operation={operation}
          assetKind={assetKind}
          domain={domain}
          base={base}
          close={() => setOperation(null)}
          changed={changed}
        />
      )}
      {importing&&<ExtensionImport base={base} close={()=>setImporting(false)} saved={changed}/>}
    </>
  )
}

export function Review({
  row,
  domain,
  base,
  owner,
  userId,
  draft,
  changed,
}: {
  row: RecordRow
  domain: Domain
  base: string
  owner: boolean
  userId?: number
  draft?: (options?: OptionValues) => void
  changed: (message: string) => Promise<void>
}) {
  const [view, setView] = useState<Version | null>(null)
  const url = base + '/' + row.id
  const history = useQuery({
    queryKey: ['registry', base, row.id, 'versions'],
    queryFn: ({ signal }) => readDirectory<Version>(url + '/versions', signal),
  })
  const compare = useQuery({
    queryKey: ['registry', base, row.id, 'comparison'],
    queryFn: ({ signal }) => apiRequest<Comparison>(url + '/comparison', { signal }),
  })
  const review = useMutation({
    mutationFn: (command: { version: number; action: 'approve' | 'publish' }) =>
      apiRequest(url + '/versions/' + command.version + '/' + command.action, { method: 'POST' }),
    onSuccess: () => changed('Configuration review saved'),
  })
  return (
    <section className="panel space-y-4 p-6 mt-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <h2>{row.name}</h2>
        {draft && (
          <Button
            disabled={!history.data}
            onClick={() => draft(history.data?.find((v) => v.version === row.current_version)?.options)}
          >
            Draft a version
          </Button>
        )}
      </div>
      {compare.isLoading ? (
        <Skeleton label="Loading observation" />
      ) : compare.isError ? (
        <ErrorState message={compare.error.message} retry={() => void compare.refetch()} />
      ) : (
        compare.data && (
          <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-4">
              <Status>Synthetic observation</Status>
              <span>
                {domain === 'carriers' ? 'Observed health' : 'Observed state'}:{' '}
                {compare.data.data.observed_state}
              </span>
              <span>Local target: {compare.data.data.desired_state ?? 'Unpublished'}</span>
              <Status tone={compare.data.data.comparison === 'different' ? 'warn' : 'neutral'}>
                {compare.data.data.comparison}
              </Status>
            </div>
            {compare.data.data.observed_at && (
              <small>
                Observed{' '}
                <time dateTime={compare.data.data.observed_at}>
                  {new Date(compare.data.data.observed_at).toLocaleString()}
                </time>
              </small>
            )}
            <p>
              Native capability verification is pending. Publishing records the approved local configuration.
            </p>
          </div>
        )
      )}
      {history.isLoading ? (
        <Skeleton label="Loading version history" />
      ) : history.isError ? (
        <ErrorState message={history.error.message} retry={() => void history.refetch()} />
      ) : (
        <DataTable
          title="Configuration history"
          rows={history.data ?? []}
          rowId={(v) => v.id}
          columns={[
            {
              id: 'version',
              label: 'Version',
              value: (v) => v.version,
              render: (v) =>
                domain === 'campaigns' ? (
                  <Button onClick={() => setView(v)}>Version {v.version}</Button>
                ) : (
                  v.version
                ),
            },
            { id: 'target', label: 'Desired state', value: (v) => v.desired_state },
            {
              id: 'state',
              label: 'Review',
              value: (v) => v.review_state,
              render: (v) => <Status>{v.review_state}</Status>,
            },
            { id: 'rollback', label: 'Rollback plan', value: (v) => v.rollback_plan },
          ]}
          actions={
            owner && !row.archived_at
              ? (v) =>
                  v.base_version === row.current_version &&
                  (v.review_state === 'draft' && v.author_id !== userId ? (
                    <Button
                      disabled={review.isPending}
                      onClick={() => review.mutate({ version: v.version, action: 'approve' })}
                    >
                      Approve
                    </Button>
                  ) : v.review_state === 'approved' ? (
                    <Button
                      disabled={review.isPending}
                      onClick={() => review.mutate({ version: v.version, action: 'publish' })}
                    >
                      Publish locally
                    </Button>
                  ) : null)
              : undefined
          }
        />
      )}
      {view && (
        <Modal title={'Campaign configuration · Version ' + view.version} onClose={() => setView(null)}>
          <CampaignOptions value={view.options ?? {}} />
          {draft && (
            <Button
              onClick={() => {
                setView(null)
                draft(view.options)
              }}
            >
              Use as new draft
            </Button>
          )}
        </Modal>
      )}
      {review.isError && <ErrorState message={review.error.message} />}
    </section>
  )
}

export function RecordForm({
  operation,
  domain,
  assetKind,
  base,
  close,
  changed,
}: {
  operation: Operation
  domain: Domain
  assetKind?: AssetKind
  base: string
  close: () => void
  changed: (message: string) => Promise<void>
}) {
  const item = operation.record
  const { kind } = operation
  const [options, setOptions] = useState<OptionValues>(operation.options ?? {})
  const withOptions = domain === 'campaigns' && (kind === 'create' || kind === 'draft')
  const optionsDirty = JSON.stringify(options) !== JSON.stringify(operation.options ?? {})
  const cfg = catalog[domain]
  const { register, handleSubmit, formState } = useForm<RecordFields>({
    defaultValues: {
      name: item?.name ?? '',
      code: item?.code ?? '',
      kind: item?.kind ?? assetKind ?? cfg.kinds[0],
      provider_key: item?.provider_key ?? '',
      desired_state: cfg.states[0],
      rollback_plan: '',
    },
  })
  const mutation = useMutation({
    mutationFn: async (form: RecordFields) => {
      const recordUrl = base + '/' + item?.id
      if (kind === 'archive') return apiRequest(recordUrl, { method: 'DELETE' })
      if (kind === 'draft')
        return apiRequest(recordUrl + '/versions', {
          method: 'POST',
          body: JSON.stringify({
            ...(withOptions ? { options } : {}),
            desired_state: form.desired_state,
            rollback_plan: z.string().trim().min(8).max(320).parse(form.rollback_plan),
          }),
        })
      const metadata = {
        name: z.string().trim().min(1).max(100).parse(form.name),
        provider_key: form.provider_key.trim() || null,
      }
      if (kind === 'edit') return apiRequest(recordUrl, { method: 'PATCH', body: JSON.stringify(metadata) })
      return apiRequest(base, {
        method: 'POST',
        body: JSON.stringify({
          ...metadata,
          ...(withOptions && Object.keys(options).length ? { options } : {}),
          kind: assetKind ?? form.kind,
          code: form.code.trim().toUpperCase(),
        }),
      })
    },
    onSuccess: () =>
      changed(kind === 'archive' ? 'Record archived' : kind === 'draft' ? 'Draft saved' : 'Registry saved'),
  })
  const noun = assetKind ? assets[assetKind].noun : cfg.noun
  const title = {
    create: assetKind === 'endpoint' ? 'New extension' : assetKind === 'carrier' ? 'New SIP trunk' : (domain === 'campaigns' ? 'New ' : 'Add ') + noun,
    edit: 'Edit ' + noun,
    draft: 'Draft configuration',
    archive: 'Archive ' + noun,
  }[kind]
  const discard = () => {
    if (
      !mutation.isPending &&
      ((!formState.isDirty && !optionsDirty) || window.confirm('Discard unsaved changes?'))
    )
      close()
  }
  return (
    <Modal title={title} onClose={discard}>
      <form className="space-y-4" onSubmit={handleSubmit((data) => mutation.mutate(data))}>
        <DirtyFormGuard dirty={(formState.isDirty || optionsDirty) && !mutation.isSuccess} />
        {kind === 'archive' ? (
          <p>Archive {item?.name}? Its versions and review history remain available.</p>
        ) : kind === 'draft' ? (
          <>
            <Field label="Desired state">
              <select {...register('desired_state')}>
                {cfg.states.map((value) => (
                  <option key={value}>{value}</option>
                ))}
              </select>
            </Field>
            <Field label="Rollback plan">
              <textarea {...register('rollback_plan')} required minLength={8} maxLength={320} />
            </Field>
          </>
        ) : (
          <>
            <Field label="Name">
              <input {...register('name')} required maxLength={100} />
            </Field>
            {kind === 'create' && (
              <>
                <Field label="Code">
                  <input
                    {...register('code')}
                    required
                    pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,47}"
                    maxLength={48}
                  />
                </Field>
                {!assetKind && (
                  <Field label="Type">
                    <select {...register('kind')}>
                      {cfg.kinds.map((value) => (
                        <option key={value}>{value}</option>
                      ))}
                    </select>
                  </Field>
                )}
              </>
            )}
            <Field label="Synthetic provider key (optional)">
              <input
                {...register('provider_key')}
                placeholder={cfg.example}
                maxLength={64}
                pattern="[a-z0-9]+(-[a-z0-9]+)*"
              />
            </Field>
          </>
        )}
        {withOptions && <CampaignOptions value={options} onChange={setOptions} />}
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        <div className="flex justify-end gap-2">
          <Button disabled={mutation.isPending} onClick={discard}>
            Cancel
          </Button>
          <Button
            type="submit"
            variant={kind === 'archive' ? 'danger' : 'primary'}
            disabled={mutation.isPending}
          >
            {kind === 'archive' ? 'Archive' : 'Save'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
const campaign = { group: 'Campaigns', authenticated: true, permission: 'campaigns.read', requiresOrg: true }
const infrastructure = { group: 'Admin', authenticated: true, permission: 'carriers.read', requiresOrg: true }
export default [
  {
    ...campaign,
    path: '/campaigns',
    title: 'Campaigns',
    icon: Flag,
    // The VICIdial campaign screens: list, add, copy and the full modify screen.
    Component: () => <CampaignsModule />,
  },
  {
    ...campaign,
    path: '/campaigns/settings',
    title: 'Campaign Settings',
    icon: Settings,
    Component: () => <CampaignWorkspace settings />,
  },
  {
    ...infrastructure,
    path: '/carriers',
    title: 'SIP Trunks',
    icon: Cable,
    Component: () => <OutboundInventory kind="carrier" />,
  },
  {
    ...infrastructure,
    path: '/carriers/settings',
    title: 'Carrier Settings',
    icon: Settings,
    Component: () => <Registry domain="carriers" assetKind="carrier" settings />,
  },
  {
    ...infrastructure,
    path: '/phones',
    title: 'Extensions',
    icon: Phone,
    Component: () => <OutboundInventory kind="endpoint" />,
  },
  {
    ...infrastructure,
    path: '/servers',
    title: 'Servers',
    icon: Server,
    Component: () => <Registry domain="carriers" assetKind="server" />,
  },
] satisfies WorkspacePage[]
