import { useRef, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import './scripts.css'

interface Script {
  code: string
  name: string
  comments: string | null
  active: 'Y' | 'N'
  user_group_id: number | null
  user_group: string | null
  color: string
  revision: number
  updated_at: string
  text?: string
}
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

/** A script shown as the agent sees it: sandboxed, so a script can style the page but never run code. */
export function ScriptFrame({ html, color }: { html: string; color?: string }) {
  const doc = '<!doctype html><meta charset="utf-8"><base target="_blank"><body style="margin:12px;font:14px Arial,sans-serif;background:' + (/^#?[A-Za-z0-9]{3,19}$/.test(color ?? '') ? (color!.match(/^[0-9a-fA-F]{6}$/) ? '#' + color : color) : 'white') + ';color:#111">' + html
  return <iframe className="sc-frame" title="Script" sandbox="" srcDoc={doc} />
}

export function Scripts() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/scripts'
  const canEdit = !!session?.permissions.includes('campaigns.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const code = params.get('script')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['scripts', orgId], queryFn: ({ signal }) => readDirectory<Script>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="Scripts" description="The text agents read during a call. Lead values are filled in where the script uses --A--field--B--." />
      <nav className="sc-tabs" aria-label="Script screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show Scripts</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add A New Script</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <ScriptForm key="new" base={base} orgId={orgId} onDone={(c) => go({ view: 'modify', script: c })} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>Script ID</th><th>Script name</th><th>Active</th><th>Admin group</th><th>Color</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={6} className="sc-empty">No scripts yet</td></tr>}
                {list.data.map((s) => (
                  <tr key={s.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', script: s.code })}>{s.code}</button></td>
                    <td>{s.name}</td><td>{s.active}</td><td>{s.user_group ?? '---ALL---'}</td>
                    <td><span className="sc-swatch" style={{ background: /^[0-9a-fA-F]{6}$/.test(s.color) ? '#' + s.color : s.color }} /> {s.color}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', script: s.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
    </div>
  )
}

function Modify({ base, orgId, code, canEdit, onDone }: { base: string; orgId: number; code: string; canEdit: boolean; onDone: () => void }) {
  const script = useQuery({ queryKey: ['script', orgId, code], queryFn: async ({ signal }) => (await apiRequest<Script>(base + '/' + code, { signal })).data })
  if (script.isPending) return <Skeleton />
  if (script.isError) return <ErrorState message={script.error.message} retry={() => void script.refetch()} />
  return <ScriptForm key={script.data.revision} base={base} orgId={orgId} script={script.data} canEdit={canEdit} onDone={onDone} />
}

function ScriptForm({ base, orgId, script, canEdit = true, onDone }: { base: string; orgId: number; script?: Script; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const [code, setCode] = useState(script?.code ?? '')
  const [name, setName] = useState(script?.name ?? '')
  const [comments, setComments] = useState(script?.comments ?? '')
  const [active, setActive] = useState<'Y' | 'N'>(script?.active ?? 'Y')
  const [group, setGroup] = useState(script?.user_group_id ? String(script.user_group_id) : '')
  const [color, setColor] = useState(script?.color ?? 'white')
  const [text, setText] = useState(script?.text ?? '')
  const [variable, setVariable] = useState('')
  const [preview, setPreview] = useState<string | null>(null)
  const [deleting, setDeleting] = useState(false)
  const area = useRef<HTMLTextAreaElement>(null)
  const variables = useQuery({ queryKey: ['script-variables', orgId], queryFn: async ({ signal }) => (await apiRequest<{ variables: string[] }>(base + '/variables', { signal })).data.variables })
  const teams = useQuery({ queryKey: ['script-groups', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base.replace(/\/scripts$/, '/teams'), signal) })
  const body = { name, comments: comments || null, active, user_group_id: group ? Number(group) : null, color: color || 'white', text }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Script>(script ? base + '/' + script.code : base, { method: script ? 'PUT' : 'POST',
      body: JSON.stringify(script ? { expected_revision: script.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['scripts'] }); await cache.invalidateQueries({ queryKey: ['script'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + script!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['scripts'] }); onDone('') },
  })
  const show = useMutation({
    mutationFn: async () => (await apiRequest<{ html: string }>(base + '/preview', { method: 'POST', body: JSON.stringify({ text }) })).data.html,
    onSuccess: setPreview,
  })
  function insert() {
    if (!variable) return
    const token = '--A--' + variable + '--B--'
    const el = area.current
    const at = el ? [el.selectionStart, el.selectionEnd] : [text.length, text.length]
    setText(text.slice(0, at[0]) + token + text.slice(at[1]))
  }
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  return (
    <form className="sc-form" onSubmit={submit}>
      <h2>{script ? 'Modify script: ' + script.code : 'Add a new script'}</h2>
      <label><span>Script ID</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={20} disabled={!!script} required pattern="[A-Za-z0-9_]{1,20}" /></label>
      <label><span>Script Name</span><input value={name} onChange={(e) => setName(e.target.value)} maxLength={50} disabled={!canEdit} required /></label>
      <label><span>Script Comments</span><input value={comments} onChange={(e) => setComments(e.target.value)} maxLength={255} disabled={!canEdit} /></label>
      <label><span>Active</span><select value={active} onChange={(e) => setActive(e.target.value as 'Y' | 'N')} disabled={!canEdit}><option value="Y">Y</option><option value="N">N</option></select></label>
      <label><span>Admin User Group</span>
        <select value={group} onChange={(e) => setGroup(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <label><span>Script Color</span><input value={color} onChange={(e) => setColor(e.target.value)} maxLength={19} disabled={!canEdit} /></label>
      <div className="sc-text">
        <span>Script Text</span>
        {canEdit && (
          <div className="sc-insert">
            <select aria-label="Variable" value={variable} onChange={(e) => setVariable(e.target.value)}>
              <option value="">Insert a field…</option>
              {variables.data?.map((v) => <option key={v} value={v}>{v}</option>)}
            </select>
            <Button onClick={insert} disabled={!variable}>Insert</Button>
          </div>
        )}
        <textarea ref={area} value={text} onChange={(e) => setText(e.target.value)} rows={18} maxLength={20000} disabled={!canEdit} required />
      </div>
      <div className="sc-actions">
        <Button onClick={() => show.mutate()} disabled={show.isPending || !text}>Preview Script</Button>
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && script && <Button variant="danger" onClick={() => setDeleting(true)}>Delete script</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this script. Reload and try again.' : errorText(save.error)}</p>}
      {preview !== null && <section aria-label="Script preview"><h3>Preview</h3><ScriptFrame html={preview} color={color} /></section>}
      {deleting && script && (
        <Modal title="Delete script?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{script.code} - {script.name} will be removed. Campaigns, lists and groups that name it simply show no script.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
