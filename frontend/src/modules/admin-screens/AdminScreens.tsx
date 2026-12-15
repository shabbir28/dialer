import { useMemo, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'
import '../call-times/call-times.css'

type Field = { key: string; label: string; type: 'text' | 'textarea' | 'select'; options?: string[]; default?: string; max?: number; secret?: boolean }
type Schema = { kind: string; title: string; sections: { title: string; fields: Field[] }[] }
type AdminRecord = { code: string; name: string | null; user_group_id: number | null; user_group: string | null; revision: number; summary?: Record<string, string>; settings?: Record<string, string>; secrets_set?: string[] }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

const id = (label: string, pattern: string, max: number) => ({ code: label, pattern, max })
const KINDS = {
  phones: { title: 'Phones', one: 'phone', ...id('Phone extension', '[A-Za-z0-9_.@\\-]{1,100}', 100),
    columns: [['code', 'Extension'], ['protocol', 'Protocol'], ['server_ip', 'Server'], ['dialplan_number', 'Dial plan'], ['status', 'Status'], ['fullname', 'Name'], ['voicemail_id', 'Voicemail']] },
  carriers: { title: 'Carriers', one: 'carrier', ...id('Carrier ID', '[A-Za-z0-9_\\-]{1,15}', 15),
    columns: [['code', 'Carrier ID'], ['carrier_name', 'Carrier name'], ['server_ip', 'Server IP'], ['protocol', 'Protocol'], ['active', 'Active']] },
  servers: { title: 'Servers', one: 'server', ...id('Server ID', '[A-Za-z0-9_\\-]{1,10}', 10),
    columns: [['code', 'Server ID'], ['server_description', 'Name'], ['server_ip', 'Server IP'], ['active', 'Active'], ['asterisk_version', 'Asterisk'], ['max_vicidial_trunks', 'Trunks'], ['local_gmt', 'GMT']] },
  shifts: { title: 'Shifts', one: 'shift', ...id('Shift ID', '[A-Za-z0-9_\\-]{1,20}', 20),
    columns: [['code', 'Shift ID'], ['shift_name', 'Name'], ['shift_start_time', 'Start'], ['shift_length', 'Length'], ['report_option', 'Report option']] },
  'conf-templates': { title: 'Conf Templates', one: 'template', ...id('Template ID', '[A-Za-z0-9_\\-]{1,15}', 15), columns: [['code', 'Template ID'], ['template_name', 'Name']] },
  conferences: { title: 'Conferences', one: 'conference', ...id('Conference number', '[0-9]{1,7}', 7), columns: [['code', 'Conference'], ['server_ip', 'Server IP'], ['extension', 'Extension']] },
  'screen-labels': { title: 'Screen Labels', one: 'screen label', ...id('Screen label ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'Label ID'], ['label_name', 'Name']] },
  'screen-colors': { title: 'Screen Colors', one: 'screen colors entry', ...id('Colors ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'Colors ID'], ['colors_name', 'Name'], ['active', 'Active']] },
  'system-statuses': { title: 'System Statuses', one: 'status', ...id('Status', '[A-Za-z0-9_\\-]{1,6}', 6),
    columns: [['code', 'Status'], ['status_name', 'Description'], ['selectable', 'Selectable'], ['human_answered', 'Human answered'], ['category', 'Category'], ['sale', 'Sale'], ['dnc', 'DNC'], ['customer_contact', 'Contact'], ['not_interested', 'Not interested'], ['unworkable', 'Unworkable'], ['scheduled_callback', 'Callback'], ['completed', 'Completed'], ['answering_machine', 'AM']] },
  'status-groups': { title: 'Status Groups', one: 'status group', ...id('Status group ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'Status group'], ['status_group_notes', 'Notes']] },
  'cid-groups': { title: 'CID Groups', one: 'CID group', ...id('CID group ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'CID group'], ['cid_group_notes', 'Notes'], ['cid_group_type', 'Type']] },
  voicemail: { title: 'Voicemail', one: 'voicemail box', ...id('Voicemail ID', '[0-9]{1,10}', 10), columns: [['code', 'Voicemail ID'], ['fullname', 'Name'], ['active', 'Active'], ['email', 'Email']] },
  'music-on-hold': { title: 'Music On Hold', one: 'music on hold entry', ...id('Music on hold ID', '[A-Za-z0-9_\\-]{1,100}', 100), columns: [['code', 'MOH ID'], ['moh_name', 'Name'], ['active', 'Active'], ['random', 'Random']] },
  'vm-message-groups': { title: 'VM Message Groups', one: 'VM message group', ...id('VM message group ID', '[A-Za-z0-9_\\-]{1,100}', 100), columns: [['code', 'Group ID'], ['leave_vm_message_group_notes', 'Notes'], ['active', 'Active']] },
  'settings-containers': { title: 'Settings Containers', one: 'settings container', ...id('Container ID', '[A-Za-z0-9_\\-]{1,40}', 40), columns: [['code', 'Container ID'], ['container_notes', 'Notes'], ['container_type', 'Type']] },
  'ip-lists': { title: 'IP Lists', one: 'IP list', ...id('IP list ID', '[A-Za-z0-9_\\-]{1,30}', 30), columns: [['code', 'IP list ID'], ['ip_list_name', 'Name'], ['active', 'Active']] },
  'queue-groups': { title: 'Queue Groups', one: 'queue group', ...id('Queue group ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'Queue group'], ['queue_group_name', 'Name'], ['active', 'Active']] },
  'phone-aliases': { title: 'Phone Aliases', one: 'phone alias', ...id('Phone alias ID', '[A-Za-z0-9_\\-]{1,20}', 20), columns: [['code', 'Alias ID'], ['alias_name', 'Name'], ['logins_list', 'Phone logins']] },
  'group-aliases': { title: 'Group Aliases', one: 'group alias', ...id('Group alias ID', '[A-Za-z0-9_\\-]{1,30}', 30), columns: [['code', 'Group alias ID'], ['group_alias_name', 'Name'], ['caller_id_number', 'Caller ID'], ['user_group', 'User group']] },
} as const
export type AdminKind = keyof typeof KINDS

const NOTE = 'These settings are stored in this workspace. Nothing is pushed to Asterisk or a provider from here.'

/** VICIdial's Admin screens for Phones, Carriers and Servers: the list, the add form and the full modify screen. */
export function AdminList({ kind }: { kind: AdminKind }) {
  const meta = KINDS[kind]
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const view = params.get('view') ?? 'list'
  const code = params.get('item')
  const base = '/api/v1/organizations/' + orgId + '/admin/' + kind
  const canEdit = !!session?.permissions.includes('carriers.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['admin', orgId, kind, search], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<AdminRecord>(base + (search ? '?search=' + encodeURIComponent(search) : ''), signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title={meta.title} description={NOTE} />
      <nav className="sc-tabs" aria-label={meta.title + ' screens'}>
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show {meta.title}</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New {meta.one[0]!.toUpperCase() + meta.one.slice(1)}</button>}
      </nav>
      {view === 'add' && canEdit ? <AdminForm key="new" kind={kind} base={base} orgId={orgId} onDone={(c) => go({ view: 'modify', item: c })} />
        : view === 'modify' && code ? <Modify key={code} kind={kind} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} /> : (
          <div className="sc-scroll">
            <label className="sc-search"><span>Search</span><input value={search} onChange={(e) => setSearch(e.target.value)} maxLength={50} /></label>
            <table className="sc-table">
              <thead><tr>{meta.columns.map(([k, l]) => <th key={k}>{l}</th>)}<th>Admin group</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={meta.columns.length + 2} className="sc-empty">No {meta.title.toLowerCase()} yet</td></tr>}
                {list.data.map((r) => (
                  <tr key={r.code}>
                    {meta.columns.map(([k]) => <td key={k}>{k === 'code' ? <button type="button" className="sc-link" onClick={() => go({ view: 'modify', item: r.code })}>{r.code}</button> : (r.summary?.[k] ?? '')}</td>)}
                    <td>{r.user_group ?? '---ALL---'}</td>
                    <td><button type="button" className="sc-link nowrap" onClick={() => go({ view: 'modify', item: r.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ kind, base, orgId, code, canEdit, onDone }: { kind: AdminKind; base: string; orgId: number; code: string; canEdit: boolean; onDone: () => void }) {
  const rec = useQuery({ queryKey: ['admin-one', orgId, kind, code], queryFn: async ({ signal }) => (await apiRequest<AdminRecord>(base + '/' + code, { signal })).data })
  if (rec.isPending) return <Skeleton />
  if (rec.isError) return <ErrorState message={rec.error.message} retry={() => void rec.refetch()} />
  return <AdminForm key={rec.data.revision} kind={kind} base={base} orgId={orgId} record={rec.data} canEdit={canEdit} onDone={onDone} />
}

/** The system settings screen (one record per workspace). */
export function SystemSettings() {
  const { orgId, session, organizations } = useWorkspace()
  const base = '/api/v1/organizations/' + orgId + '/admin/system-settings'
  const canEdit = !!session?.permissions.includes('system.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const rec = useQuery({ queryKey: ['admin-system', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<AdminRecord>(base, { signal })).data })
  if (!orgId) return <EmptyState title="Select an organization" />
  if (rec.isPending) return <Skeleton />
  if (rec.isError) return <ErrorState message={rec.error.message} retry={() => void rec.refetch()} />
  return (
    <div className="sc">
      <PageHeader title="System Settings" description={NOTE} />
      <AdminForm key={rec.data.revision} kind="system" base={base} orgId={orgId} record={rec.data} canEdit={canEdit} onDone={() => undefined} />
    </div>
  )
}

function AdminForm({ kind, base, orgId, record, canEdit = true, onDone }: { kind: AdminKind | 'system'; base: string; orgId: number; record?: AdminRecord; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const meta = kind === 'system' ? null : KINDS[kind]
  const schema = useQuery({ queryKey: ['admin-schema', orgId, kind], queryFn: async ({ signal }) => (await apiRequest<Schema>(base + '/schema', { signal })).data })
  const teams = useQuery({ queryKey: ['admin-groups', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>('/api/v1/organizations/' + orgId + '/teams', signal) })
  const [code, setCode] = useState(record?.code ?? '')
  const [group, setGroup] = useState(record?.user_group_id ? String(record.user_group_id) : '')
  const [values, setValues] = useState<Record<string, string>>({})
  const [clear, setClear] = useState<string[]>([])
  const [filter, setFilter] = useState('')
  const [deleting, setDeleting] = useState(false)
  const value = (f: Field) => values[f.key] ?? record?.settings?.[f.key] ?? f.default ?? ''
  const sections = useMemo(() => (schema.data?.sections ?? []).map((s) => ({ ...s, fields: s.fields.filter((f) => !filter || (f.label + ' ' + f.key).toLowerCase().includes(filter.toLowerCase())) })).filter((s) => s.fields.length), [schema.data, filter])
  const save = useMutation({
    mutationFn: async () => (await apiRequest<AdminRecord>(record || kind === 'system' ? base + (record && kind !== 'system' ? '/' + record.code : '') : base, { method: record || kind === 'system' ? 'PUT' : 'POST',
      body: JSON.stringify({ ...(record || kind === 'system' ? { expected_revision: record?.revision ?? 0, ...(clear.length ? { clear_secrets: clear } : {}) } : { code }),
        user_group_id: group ? Number(group) : null, settings: values }) })).data,
    onSuccess: async (saved) => { setValues({}); setClear([]); await cache.invalidateQueries({ queryKey: ['admin'] }); await cache.invalidateQueries({ queryKey: ['admin-one'] }); await cache.invalidateQueries({ queryKey: ['admin-system'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + record!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['admin'] }); onDone('') },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  if (schema.isPending) return <Skeleton />
  if (schema.isError) return <ErrorState message={schema.error.message} retry={() => void schema.refetch()} />
  return (
    <form className="sc-form" onSubmit={submit}>
      {meta && <h2>{record ? 'Modify ' + meta.one + ': ' + record.code : 'Add a new ' + meta.one}</h2>}
      {meta && <label><span>{meta.code}</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={meta.max} disabled={!!record} required pattern={meta.pattern} /></label>}
      {kind !== 'system' && (
        <label><span>Admin User Group</span>
          <select value={group} onChange={(e) => setGroup(e.target.value)} disabled={!canEdit}>
            <option value="">All Admin User Groups</option>{teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select></label>
      )}
      {(kind === 'system' || schema.data.sections.reduce((n, s) => n + s.fields.length, 0) > 40) && <label><span>Find a setting</span><input value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="type part of a name" /></label>}
      {sections.map((section) => (
        <fieldset className="ct-days" key={section.title} disabled={!canEdit}>
          <legend>{section.title}</legend>
          {section.fields.map((f) => (
            <label key={f.key}><span>{f.label}</span>
              {f.type === 'select' ? <select value={value(f)} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })}>{f.options!.map((o) => <option key={o}>{o}</option>)}</select>
                : f.type === 'textarea' ? <textarea rows={f.secret ? 4 : 6} maxLength={f.max} value={f.secret ? values[f.key] ?? '' : value(f)} placeholder={f.secret && record?.secrets_set?.includes(f.key) ? 'Saved — leave empty to keep it' : ''}
                  onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} />
                : <input type={f.secret ? 'password' : 'text'} autoComplete="off" maxLength={f.max} value={f.secret ? values[f.key] ?? '' : value(f)}
                  placeholder={f.secret && record?.secrets_set?.includes(f.key) ? 'Saved — leave empty to keep it' : ''} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} />}
              {f.secret && record?.secrets_set?.includes(f.key) && (
                <span className="ct-pick"><input type="checkbox" checked={clear.includes(f.key)} onChange={() => setClear(clear.includes(f.key) ? clear.filter((k) => k !== f.key) : [...clear, f.key])} />remove the saved value</span>
              )}
            </label>
          ))}
        </fieldset>
      ))}
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && record && kind !== 'system' && <Button variant="danger" onClick={() => setDeleting(true)}>Delete {meta!.one}</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this. Reload and try again.' : errorText(save.error)}</p>}
      {save.isSuccess && kind === 'system' && <p role="status">System settings saved.</p>}
      {deleting && record && meta && (
        <Modal title={'Delete ' + meta.one + '?'} onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{record.code} will be removed from this workspace.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
