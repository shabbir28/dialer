import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { readDirectory, type DirectoryRow } from './directory'
import '../scripts/scripts.css'

/** VICIdial's Bulk Group Change: move the chosen users of one user group to another. Each move is a normal membership change. */
export function BulkGroupChange({ orgId, canChange }: { orgId: number; canChange: boolean }) {
  const cache = useQueryClient()
  const root = '/api/v1/organizations/' + orgId
  const members = useQuery({ queryKey: ['bulk-members', orgId], queryFn: ({ signal }) => readDirectory<DirectoryRow>(root + '/memberships', signal) })
  const teams = useQuery({ queryKey: ['bulk-teams', orgId], queryFn: ({ signal }) => readDirectory<DirectoryRow>(root + '/teams', signal) })
  const [from, setFrom] = useState('')   // '' = users without a group
  const [to, setTo] = useState('')
  const [chosen, setChosen] = useState<Set<number>>(new Set())
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState('')
  if (members.isPending || teams.isPending) return <Skeleton />
  if (members.isError) return <ErrorState message={members.error.message} retry={() => void members.refetch()} />
  if (teams.isError) return <ErrorState message={teams.error.message} retry={() => void teams.refetch()} />
  const inGroup = members.data.filter((m) => (from === '' ? m.team_id == null : String(m.team_id) === from) && m.role !== 'owner')
  const toggle = (id: number) => setChosen((set) => { const next = new Set(set); if (!next.delete(id)) next.add(id); return next })
  async function move() {
    setBusy(true); setResult('')
    let moved = 0
    const failed: string[] = []
    for (const id of chosen) {
      try { await apiRequest(root + '/memberships/' + id, { method: 'PATCH', body: JSON.stringify({ team_id: to ? Number(to) : null }) }); moved++ }
      catch { failed.push(String(members.data?.find((m) => m.id === id)?.name ?? id)) }
    }
    setChosen(new Set()); setBusy(false)
    setResult(moved + ' users moved' + (failed.length ? '; not changed: ' + failed.join(', ') : '') + '.')
    await cache.invalidateQueries({ queryKey: ['directory'] }); await cache.invalidateQueries({ queryKey: ['bulk-members'] })
  }
  return (
    <form className="sc-form" onSubmit={(e) => { e.preventDefault(); void move() }}>
      <h2>Bulk Group Change</h2>
      <label><span>Users now in</span>
        <select value={from} onChange={(e) => { setFrom(e.target.value); setChosen(new Set()) }}>
          <option value="">No group</option>{teams.data.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <label><span>Move them to</span>
        <select value={to} onChange={(e) => setTo(e.target.value)}>
          <option value="">No group</option>{teams.data.filter((t) => String(t.id) !== from).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <fieldset className="ct-days">
        <legend>Users ({inGroup.length}) <button type="button" className="sc-link" onClick={() => setChosen(chosen.size === inGroup.length ? new Set() : new Set(inGroup.map((m) => m.id)))}>select all / none</button></legend>
        {inGroup.length === 0 && <p>No users in this group.</p>}
        {inGroup.map((m) => <label className="ct-pick" key={m.id}><input type="checkbox" checked={chosen.has(m.id)} onChange={() => toggle(m.id)} />{m.name}</label>)}
      </fieldset>
      <div className="sc-actions">{canChange && <Button type="submit" variant="primary" disabled={busy || chosen.size === 0 || to === from}>{busy ? 'Moving…' : 'SUBMIT'}</Button>}</div>
      {result && <p role="status">{result}</p>}
    </form>
  )
}
