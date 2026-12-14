import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'

interface Group { code: string; name: string; description: string | null; user_group_id: number | null; user_group: string | null; phones_count: number; revision: number }
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function FilterPhoneGroups() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const base = '/api/v1/organizations/' + orgId + '/inbound/filter-phone-groups'
  const canEdit = !!session?.permissions.includes('inbound.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const view = params.get('view') ?? 'list'
  const code = params.get('group')
  const go = (next: Record<string, string>) => setParams(next)
  const list = useQuery({ queryKey: ['fpg', orgId], queryFn: ({ signal }) => readDirectory<Group>(base, signal) })
  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="sc">
      <PageHeader title="Filter Phone Groups" description="Named sets of caller numbers a DID can filter on." />
      <nav className="sc-tabs" aria-label="Filter phone group screens">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show Filter Phone Groups</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>Add Filter Phone Group</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <GroupForm key="new" base={base} orgId={orgId} onDone={(c) => go({ view: 'modify', group: c })} />
        : view === 'modify' && code ? <Modify key={code} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead><tr><th>FPG ID</th><th>FPG name</th><th>Description</th><th>Admin group</th><th>Phones count</th><th>Modify</th></tr></thead>
              <tbody>
                {list.data.length === 0 && <tr><td colSpan={6} className="sc-empty">No filter phone groups yet</td></tr>}
                {list.data.map((g) => (
                  <tr key={g.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', group: g.code })}>{g.code}</button></td>
                    <td>{g.name}</td><td>{g.description}</td><td>{g.user_group ?? '---ALL---'}</td><td>{g.phones_count}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', group: g.code })}>MODIFY</button></td>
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
  const group = useQuery({ queryKey: ['fpg-one', orgId, code], queryFn: async ({ signal }) => (await apiRequest<Group>(base + '/' + code, { signal })).data })
  if (group.isPending) return <Skeleton />
  if (group.isError) return <ErrorState message={group.error.message} retry={() => void group.refetch()} />
  return <><GroupForm key={group.data.revision} base={base} orgId={orgId} group={group.data} canEdit={canEdit} onDone={onDone} />{canEdit && <Numbers base={base} orgId={orgId} group={group.data} />}</>
}

function GroupForm({ base, orgId, group, canEdit = true, onDone }: { base: string; orgId: number; group?: Group; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const [code, setCode] = useState(group?.code ?? '')
  const [name, setName] = useState(group?.name ?? '')
  const [description, setDescription] = useState(group?.description ?? '')
  const [team, setTeam] = useState(group?.user_group_id ? String(group.user_group_id) : '')
  const [deleting, setDeleting] = useState(false)
  const teams = useQuery({ queryKey: ['fpg-teams', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(base.replace(/\/inbound\/filter-phone-groups$/, '/teams'), signal) })
  const body = { name, description: description || null, user_group_id: team ? Number(team) : null }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Group>(group ? base + '/' + group.code : base, { method: group ? 'PUT' : 'POST', body: JSON.stringify(group ? { expected_revision: group.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['fpg'] }); await cache.invalidateQueries({ queryKey: ['fpg-one'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + group!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['fpg'] }); onDone('') },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  return (
    <form className="sc-form" onSubmit={submit}>
      <h2>{group ? 'Modify filter phone group: ' + group.code : 'Add a filter phone group'}</h2>
      <label><span>Filter Phone Group ID</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={20} disabled={!!group} required pattern="[A-Za-z0-9_]{1,20}" /></label>
      <label><span>Filter Phone Group Name</span><input value={name} onChange={(e) => setName(e.target.value)} maxLength={40} disabled={!canEdit} required /></label>
      <label><span>Filter Phone Group Description</span><input value={description} onChange={(e) => setDescription(e.target.value)} maxLength={100} disabled={!canEdit} /></label>
      <label><span>Admin User Group</span>
        <select value={team} onChange={(e) => setTeam(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && group && <Button variant="danger" onClick={() => setDeleting(true)}>Delete group</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this group. Reload and try again.' : errorText(save.error)}</p>}
      {deleting && group && (
        <Modal title="Delete filter phone group?" onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{group.code} - {group.name} and its {group.phones_count} numbers will be removed. A group a DID still uses cannot be deleted.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}

/** "Add-Delete FPG Number": paste numbers to add or remove them, and look numbers up. */
function Numbers({ base, orgId, group }: { base: string; orgId: number; group: Group }) {
  const cache = useQueryClient()
  const [text, setText] = useState('')
  const [search, setSearch] = useState('')
  const numbers = useQuery({ queryKey: ['fpg-numbers', orgId, group.code, search], queryFn: async ({ signal }) => (await apiRequest<{ number: string }[]>(base + '/' + group.code + '/numbers?per_page=50' + (search ? '&search=' + search : ''), { signal })).data })
  const act = useMutation({
    mutationFn: async (action: 'add' | 'delete') => (await apiRequest<Record<string, number>>(base + '/' + group.code + '/numbers' + (action === 'delete' ? '/delete' : ''), { method: 'POST', body: JSON.stringify({ numbers: text.split(/[\s,;]+/).filter(Boolean) }) })).data,
    onSuccess: async () => { setText(''); await cache.invalidateQueries({ queryKey: ['fpg-numbers'] }); await cache.invalidateQueries({ queryKey: ['fpg'] }); await cache.invalidateQueries({ queryKey: ['fpg-one'] }) },
  })
  return (
    <section className="sc-form" aria-label="Numbers of this group">
      <h2>Numbers ({group.phones_count})</h2>
      <label><span>Numbers to add or remove (one per line, or separated by commas)</span><textarea rows={6} value={text} onChange={(e) => setText(e.target.value)} /></label>
      <div className="sc-actions">
        <Button variant="primary" onClick={() => act.mutate('add')} disabled={!text.trim() || act.isPending}>Add numbers</Button>
        <Button variant="danger" onClick={() => act.mutate('delete')} disabled={!text.trim() || act.isPending}>Delete numbers</Button>
      </div>
      {act.isError && <p className="sc-error" role="alert">{errorText(act.error)}</p>}
      {act.data && <p role="status">{Object.entries(act.data).map(([k, v]) => k.replace('_', ' ') + ': ' + v).join(' · ')}</p>}
      <label><span>Look up a number (starts with)</span><input value={search} inputMode="numeric" onChange={(e) => setSearch(e.target.value.replace(/\D/g, '').slice(0, 20))} /></label>
      <div className="sc-scroll"><table className="sc-table"><thead><tr><th>Number</th></tr></thead>
        <tbody>{numbers.data?.length === 0 && <tr><td className="sc-empty">No numbers</td></tr>}{numbers.data?.map((n) => <tr key={n.number}><td>{n.number}</td></tr>)}</tbody></table></div>
    </section>
  )
}
