import { useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { KeyRound, RefreshCw } from 'lucide-react'
import { Link } from 'react-router-dom'
import catalog from '../../../../backend/resources/key-permissions.json'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, DirtyFormGuard, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'

type KeyRecord = {
  id: number
  name: string
  prefix?: string | null
  abilities: string[]
  created_at: string
  last_used_at: string | null
  expires_at: string
}
const scopes = catalog.flatMap((group) => group.operations.flatMap((op) => (op.scope ? [op.scope] : [])))
const total = catalog.reduce((n, group) => n + group.operations.length, 0)
const date = (iso: string) => new Date(iso).toLocaleString()
const publicPrefix = (key: KeyRecord) => key.prefix ?? key.id + '|'
const keyStatus = (key: KeyRecord) => Date.parse(key.expires_at)<=Date.now()?'Expired':'Active'

function KeyEditor({
  record,
  close,
  save,
}: {
  record: KeyRecord | null
  close: () => void
  save: (permissions: string[], name: string, days: number) => Promise<void>
}) {
  const [name, setName] = useState(record?.name ?? '')
  const [days, setDays] = useState(7)
  const [selected, setSelected] = useState(
    () => new Set(record ? record.abilities.filter((s) => scopes.includes(s)) : []),
  )
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const initial = record ? record.abilities.filter((s) => scopes.includes(s)) : []
  const dirty =
    name !== (record?.name ?? '') ||
    days !== 7 ||
    initial.length !== selected.size ||
    initial.some((s) => !selected.has(s))
  async function submit(event: FormEvent) {
    event.preventDefault()
    if (busy || !selected.size || !name.trim()) return
    setBusy(true)
    try {
      await save([...selected], name.trim(), days)
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save this key.')
      setBusy(false)
    }
  }
  function toggle(scope: string) {
    setSelected((previous) => {
      const next = new Set(previous)
      if (next.has(scope)) next.delete(scope)
      else next.add(scope)
      return next
    })
  }
  return (
    <form onSubmit={submit} className="page-stack">
      <DirtyFormGuard dirty={dirty && !busy} />
      <PageHeader
        title={record ? 'Edit permissions' : 'Create API key'}
        description={record ? record.name : 'Choose the operations this application may use.'}
      >
        <Button type="button" onClick={close} disabled={busy}>
          Cancel
        </Button>
        <Button type="submit" variant="primary" disabled={busy || !name.trim() || !selected.size}>
          {record ? 'Save permissions' : 'Create key'}
        </Button>
      </PageHeader>
      {!record && (
        <section className="panel grid gap-3 p-4 sm:grid-cols-2">
          <Field label="Name">
            <input
              required
              maxLength={100}
              placeholder="CRM integration"
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
          </Field>
          <Field label="Lifetime in days">
            <input
              type="number"
              required
              min={1}
              max={30}
              value={days || ''}
              onChange={(e) => setDays(Number(e.target.value))}
            />
          </Field>
        </section>
      )}
      {record && record.abilities.includes('integration.summary.read') && (
        <p>Saving replaces this legacy key’s summary access with the selected operations.</p>
      )}
      <section className="panel">
        <div className="panel-heading">
          <div>
            <h2>Operations</h2>
            <p className="text-xs text-muted">
              {selected.size} selected · {scopes.length} available locally · {total} in reference
            </p>
          </div>
          <Button type="button" onClick={() => setSelected(new Set())} disabled={!selected.size}>
            Clear everything
          </Button>
        </div>
        {catalog.map((group) => (
          <fieldset key={group.name} className="key-group">
            <legend>{group.name}</legend>
            <div>
              <button
                type="button"
                disabled={!group.operations.some((o) => o.scope && selected.has(o.scope))}
                onClick={() =>
                  setSelected(
                    (prev) => new Set([...prev].filter((s) => !group.operations.some((o) => o.scope === s))),
                  )
                }
              >
                None
              </button>
              {group.operations.map((op) => (
                <button
                  key={op.label}
                  type="button"
                  disabled={!op.scope}
                  aria-pressed={!!op.scope && selected.has(op.scope)}
                  onClick={() => op.scope && toggle(op.scope)}
                  title={op.scope ?? 'Unavailable in the local API'}
                >
                  {op.label}
                  {!op.scope && <span className="sr-only"> (unavailable locally)</span>}
                </button>
              ))}
            </div>
          </fieldset>
        ))}
        <p className="p-3 text-xs text-muted">
          Dimmed operations are unavailable in this lab. Call observations and telephony configuration use
          synthetic or local records.
        </p>
      </section>
      {error && <p role="alert">{error}</p>}
    </form>
  )
}

export function ApiKeys() {
  const { orgId } = useWorkspace()
  return orgId ? <KeyRegister key={orgId} org={orgId} /> : <EmptyState title="Select an organization" />
}

function KeyRegister({ org }: { org: number }) {
  const { session, organizations, notify } = useWorkspace()
  const canManage =
    session?.permissions.includes('integrations.manage') &&
    organizations.find((o) => o.id === org)?.role === 'owner'
  const cache = useQueryClient()
  const path = '/api/v1/organizations/' + org + '/integrations/clients'
  const query = useQuery({
    queryKey: ['integrations', org, 'clients'],
    queryFn: ({ signal }) => readDirectory<KeyRecord>(path, signal),
  })
  const [edit, setEdit] = useState<KeyRecord | 'new' | null>(null)
  const [revoke, setRevoke] = useState<KeyRecord | null>(null)
  const [secret, setSecret] = useState('')
  const [docs, setDocs] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const rows = query.data ?? []
  const refresh = () => cache.invalidateQueries({ queryKey: ['integrations', org, 'clients'] })
  async function save(permissions: string[], name: string, expires_days: number) {
    if (edit === 'new') {
      const response = await apiRequest<KeyRecord & { secret: string }>(path, {
        method: 'POST',
        body: JSON.stringify({ name, expires_days, permissions }),
      })
      setSecret(response.data.secret)
    } else if (edit) {
      await apiRequest(path + '/' + edit.id, { method: 'PATCH', body: JSON.stringify({ permissions }) })
      notify('API key permissions updated')
    }
    setEdit(null)
    await refresh()
  }
  async function remove() {
    if (!revoke || busy) return
    setBusy(true)
    try {
      await apiRequest(path + '/' + revoke.id, { method: 'DELETE' })
      setRevoke(null)
      await refresh()
      notify('API key revoked')
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not revoke this key.')
    } finally {
      setBusy(false)
    }
  }
  if (edit && canManage)
    return <KeyEditor record={edit === 'new' ? null : edit} close={() => setEdit(null)} save={save} />
  return (
    <div className="outbound-register">
      <PageHeader title="API Keys" description="Manage application access to this organization.">
        <Button onClick={() => setDocs(true)}>API docs</Button>
        <Button onClick={() => void query.refetch()} disabled={query.isFetching}>
          <RefreshCw />
          Refresh
        </Button>
        {canManage && (
          <Button variant="primary" onClick={() => setEdit('new')}>
            <KeyRound />
            Create key
          </Button>
        )}
      </PageHeader>
      {query.isPending ? (
        <Skeleton />
      ) : query.isError ? (
        <ErrorState message="Could not load API keys." retry={() => void query.refetch()} />
      ) : (
        <>
          <dl className="register-summary">
            <div>
              <dt>Keys</dt>
              <dd>{rows.length}</dd>
            </div>
            <div>
              <dt>Used at least once</dt>
              <dd>{rows.filter((row) => row.last_used_at).length}</dd>
            </div>
            <div>
              <dt>Never used</dt>
              <dd>{rows.filter((row) => !row.last_used_at).length}</dd>
            </div>
          </dl>
          <DataTable
            actionLabel={r=>r.name}
            title="API keys"
            className="outbound-table"
            searchPlaceholder="Search key name or prefix"
            searchValue={r=>[r.name,publicPrefix(r)].join(' ')}
            register={{recordName:'key',emptyDescription:'Create a key and select the operations it needs in this organization.'}}
            filter={{label:'Status',segmented:true,options:[{value:'Active',label:'Active'},{value:'Expired',label:'Expired'}],match:(row,value)=>keyStatus(row)===value}}
            empty="No API keys for this organization"
            rows={rows}
            rowId={(r) => r.id}
            columns={[
              { id: 'name', label: 'Name', value: (r) => r.name },
              {
                id: 'prefix',
                label: 'Prefix',
                value: publicPrefix,
                render: (r) => <code>{publicPrefix(r)}…</code>,
              },
              {
                id: 'permissions',
                label: 'Operations',
                value: (r) =>
                  r.abilities.includes('integration.summary.read')
                    ? 'Legacy summary'
                    : r.abilities.filter((s) => scopes.includes(s)).length,
              },
              {
                id: 'last',
                label: 'Last used',
                value: (r) => r.last_used_at ?? '',
                render: (r) => (r.last_used_at ? date(r.last_used_at) : 'Never'),
              },
              {
                id: 'created',
                label: 'Created',
                value: (r) => r.created_at,
                render: (r) => date(r.created_at),
              },
              {
                id: 'expires',
                label: 'Expires',
                value: (r) => r.expires_at,
                render: (r) => date(r.expires_at),
              },
              {id:'status',label:'Status',value:keyStatus,render:r=><Status tone={keyStatus(r)==='Active'?'good':'neutral'}>{keyStatus(r)}</Status>},
            ]}
            actions={
              canManage
                ? (r) => (
                    <>
                      {keyStatus(r)==='Active'&&<Button onClick={() => setEdit(r)}>Edit permissions</Button>}
                      <Button
                        onClick={() => {
                          setError('')
                          setRevoke(r)
                        }}
                      >
                        Revoke
                      </Button>
                    </>
                  )
                : undefined
            }
          />
        </>
      )}
      {docs && (
        <Modal title="Application API" onClose={() => setDocs(false)}>
          <p>
            Send a local key in either the <code>X-API-Key</code> header or the{' '}
            <code>Authorization: Bearer</code> header. The key selects its organization.
          </p>
          <p>
            <code>GET /api/v1/call-control/calls</code> requires <code>calls:read</code> and returns active
            synthetic call observations. Use <code>/api/v1/call-control/cdr</code> with <code>cdr:read</code>{' '}
            for history.
          </p>
          <p>
            A missing, expired or revoked key returns HTTP 401. A valid key without the required permission
            returns HTTP 403.
          </p>
          <a className="btn btn-secondary" href="/api/v1/openapi.json" target="_blank" rel="noreferrer">
            Open full API specification
          </a>
          <Link className="btn btn-primary" to="/api-reference">Browse API Reference</Link>
        </Modal>
      )}
      {secret && (
        <Modal title="API key created" onClose={() => setSecret('')}>
          <Field label="Key shown once. Store it privately.">
            <textarea autoComplete="off" readOnly value={secret} onFocus={(e) => e.target.select()} />
          </Field>
          <Button onClick={() => setSecret('')}>Done</Button>
        </Modal>
      )}
      {revoke && (
        <Modal
          title="Revoke API key?"
          onClose={() => {
            if (!busy) setRevoke(null)
          }}
        >
          <p>{revoke.name} will lose API access immediately.</p>
          {error && <p role="alert">{error}</p>}
          <Button disabled={busy} onClick={() => setRevoke(null)}>
            Cancel
          </Button>{' '}
          <Button variant="danger" disabled={busy} onClick={() => void remove()}>
            Revoke
          </Button>
        </Modal>
      )}
    </div>
  )
}
