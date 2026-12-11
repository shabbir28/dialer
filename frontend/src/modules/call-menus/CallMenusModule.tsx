import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { CopyFrom } from '../inbound-groups/CopyFrom'
import '../scripts/scripts.css'
import '../inbound-groups/inbound-groups.css'

interface Field { key: string; label: string; type: 'text' | 'select'; options?: string[]; default: string; max?: number }
interface Catalog { settings: Field[]; keys: string[]; routes: string[] }
interface Option { value: string; description: string; route: string; route_value: string; context: string }
interface Menu {
  code: string; name: string; user_group_id: number | null; user_group: string | null; prompt: string; timeout: number
  option_count: number; options_summary: string; revision: number; settings?: Record<string, string>; options?: Option[]
}
const messages = (error: unknown) => error instanceof ApiError ? Object.entries(error.fields) : []

export function CallMenus() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/inbound/call-menus'
  const canEdit = !!session?.permissions.includes('inbound.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const code = params.get('menu')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['call-menus', orgId], queryFn: ({ signal }) => readDirectory<Menu>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="Call Menus" description="Keypad menus: a prompt, its timing, and where each key sends the caller." />
      <nav className="sc-tabs" aria-label="Call menu screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show Call Menus</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New Call Menu</button>}
        {canEdit && <button type="button" className={view === 'copy' ? 'on' : ''} onClick={() => go({ view: 'copy' })}>Copy Call Menu</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <MenuForm key="new" base={base} orgId={orgId} others={list.data} onDone={(c) => go({ view: 'modify', menu: c })} />
        : view === 'copy' && canEdit ? <CopyFrom<Menu> label="Copy a call menu" rows={list.data} base={base} render={(source) => <MenuForm key={source.code} base={base} orgId={orgId} copyOf={source} others={list.data} onDone={(c) => go({ view: 'modify', menu: c })} />} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} others={list.data} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>Menu ID</th><th>Name</th><th>Admin group</th><th>Prompt</th><th>Timeout</th><th>Options</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={7} className="sc-empty">No call menus yet</td></tr>}
                {list.data.map((m) => (
                  <tr key={m.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', menu: m.code })}>{m.code}</button></td>
                    <td>{m.name}</td><td>{m.user_group ?? '---ALL---'}</td><td>{m.prompt}</td><td>{m.timeout}</td><td>{m.options_summary}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', menu: m.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ base, orgId, code, canEdit, others, onDone }: { base: string; orgId: number; code: string; canEdit: boolean; others: Menu[]; onDone: () => void }) {
  const menu = useQuery({ queryKey: ['call-menu', orgId, code], queryFn: async ({ signal }) => (await apiRequest<Menu>(base + '/' + code, { signal })).data })
  if (menu.isPending) return <Skeleton />
  if (menu.isError) return <ErrorState message={menu.error.message} retry={() => void menu.refetch()} />
  return <MenuForm key={menu.data.revision} base={base} orgId={orgId} menu={menu.data} others={others} canEdit={canEdit} onDone={onDone} />
}

function MenuForm({ base, orgId, menu, copyOf, others, canEdit = true, onDone }: { base: string; orgId: number; menu?: Menu; copyOf?: Menu; others: Menu[]; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const from = menu ?? copyOf   // a copy starts from another menu's settings but is saved as a new one
  const root = base.replace(/\/inbound\/call-menus$/, '')
  const [code, setCode] = useState(menu?.code ?? '')
  const [name, setName] = useState(from?.name ?? '')
  const [team, setTeam] = useState(from?.user_group_id ? String(from.user_group_id) : '')
  const [values, setValues] = useState<Record<string, string>>(from?.settings ?? {})
  const [options, setOptions] = useState<Option[]>(from?.options ?? [])
  const [deleting, setDeleting] = useState(false)
  const catalog = useQuery({ queryKey: ['call-menu-catalog', orgId], queryFn: async ({ signal }) => (await apiRequest<Catalog>(base + '/catalog', { signal })).data })
  const teams = useQuery({ queryKey: ['cm-teams', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(root + '/teams', signal) })
  const groups = useQuery({ queryKey: ['cm-ingroups', orgId], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string }>(root + '/inbound-groups', signal) })
  const get = (f: Field) => values[f.key] ?? from?.settings?.[f.key] ?? f.default
  const settings = Object.fromEntries((catalog.data?.settings ?? []).map((f) => [f.key, get(f)]))
  const body = { name, user_group_id: team ? Number(team) : null, settings, options: options.map((o) => ({ ...o, description: o.description || null, route_value: o.route_value || null, context: o.context || null })) }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Menu>(menu ? base + '/' + menu.code : base, { method: menu ? 'PUT' : 'POST',
      body: JSON.stringify(menu ? { expected_revision: menu.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['call-menus'] }); await cache.invalidateQueries({ queryKey: ['call-menu'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + menu!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['call-menus'] }); onDone('') },
  })
  const edit = (i: number, patch: Partial<Option>) => setOptions(options.map((o, at) => at === i ? { ...o, ...patch } : o))
  const free = (catalog.data?.keys ?? []).find((k) => !options.some((o) => o.value === k)) ?? ''
  const hint = (route: string) => route === 'CALLMENU' ? 'menu ID' : route === 'INGROUP' ? 'in-group ID' : route === 'HANGUP' ? '' : route === 'EXTENSION' ? 'extension' : route === 'PHONE' ? 'phone' : route === 'DID' ? 'DID pattern' : route === 'AGI' ? 'script name' : 'voicemail box'
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const errors = messages(save.error)
  return (
    <form className="sc-form ig-form" onSubmit={submit}>
      <h2>{menu ? 'Modify call menu: ' + menu.code : 'Add a new call menu'}</h2>
      <label><span>Menu ID</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={50} disabled={!!menu} required pattern="[A-Za-z0-9_\-]{1,50}" /></label>
      <label><span>Menu Name</span><input value={name} onChange={(e) => setName(e.target.value)} maxLength={100} disabled={!canEdit} required /></label>
      <label><span>Admin User Group</span>
        <select value={team} onChange={(e) => setTeam(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <div className="ig-grid">
        {catalog.data?.settings.map((f) => (
          <label key={f.key} htmlFor={'cm-' + f.key}><span>{f.label}</span>
            {f.options
              ? <select id={'cm-' + f.key} value={get(f)} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit}>{f.options.map((o) => <option key={o}>{o}</option>)}</select>
              : <input id={'cm-' + f.key} value={get(f)} maxLength={f.max} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} disabled={!canEdit} />}
          </label>
        ))}
      </div>
      <fieldset className="fl-rules" disabled={!canEdit}>
        <legend>Menu options</legend>
        {options.length === 0 && <p className="sc-empty">No options yet</p>}
        {options.map((o, i) => (
          <div className="cm-option" key={i}>
            <select aria-label="Key" value={o.value} onChange={(e) => edit(i, { value: e.target.value })}>{catalog.data?.keys.map((k) => <option key={k} disabled={k !== o.value && options.some((x) => x.value === k)}>{k}</option>)}</select>
            <input aria-label="Description" placeholder="description" value={o.description} maxLength={255} onChange={(e) => edit(i, { description: e.target.value })} />
            <select aria-label="Route" value={o.route} onChange={(e) => edit(i, { route: e.target.value, route_value: '' })}>{catalog.data?.routes.map((r) => <option key={r}>{r}</option>)}</select>
            {o.route === 'CALLMENU'
              ? <select aria-label="Route value" value={o.route_value} onChange={(e) => edit(i, { route_value: e.target.value })}><option value="">choose a menu</option>{[...others.filter((m) => m.code !== menu?.code), ...(menu ? [menu] : [])].map((m) => <option key={m.code} value={m.code}>{m.code}</option>)}</select>
              : o.route === 'INGROUP'
                ? <select aria-label="Route value" value={o.route_value} onChange={(e) => edit(i, { route_value: e.target.value })}><option value="">choose an in-group</option><option value="AGENTDIRECT">AGENTDIRECT</option>{groups.data?.map((g) => <option key={g.code} value={g.code}>{g.code}</option>)}</select>
                : <input aria-label="Route value" placeholder={hint(o.route)} value={o.route_value} disabled={o.route === 'HANGUP'} maxLength={255} onChange={(e) => edit(i, { route_value: e.target.value })} />}
            <input aria-label="Context" placeholder="context / extras" value={o.context} maxLength={255} disabled={o.route === 'HANGUP'} onChange={(e) => edit(i, { context: e.target.value })} />
            <Button onClick={() => setOptions(options.filter((_, at) => at !== i))}>Remove</Button>
          </div>
        ))}
        <Button onClick={() => setOptions([...options, { value: free, description: '', route: 'HANGUP', route_value: '', context: '' }])} disabled={!free || options.length >= 25}>Add option</Button>
      </fieldset>
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && menu && <Button variant="danger" onClick={() => setDeleting(true)}>Delete call menu</Button>}
      </div>
      {save.isError && (
        <div className="sc-error" role="alert">
          {save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this call menu. Reload and try again.' : errors.length === 0 ? 'The change could not be saved.' : errors.map(([k, m]) => <p key={k}>{k.replace('settings.', '')}: {m}</p>)}
        </div>
      )}
      {deleting && menu && (
        <Modal title="Delete call menu?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{menu.code} - {menu.name} will be removed. A menu a DID, another menu or an in-group still uses cannot be deleted.</p>
          {remove.isError && <p className="sc-error" role="alert">{messages(remove.error)[0]?.[1] ?? 'It could not be deleted.'}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
