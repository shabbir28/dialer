import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import './dial-settings.css'

type Mode = 'RINGING' | 'DIRECT'
type Campaign = { id: number; name: string; parent_id?: number | null; archived_at?: string | null }
type Team = { id: number; name: string }
type Group = { code: string; revision: number; summary?: Record<string, string> }
type Fields = { campaign_group_name: string; active: string; campaigns: string; junior_groups: string; senior_groups: string; transfer_connect: Mode; campaign_modes: string }

const ids = (list: string | undefined) => [...new Set((list ?? '').split(/[^0-9]+/).filter(Boolean).map(Number))]
const modes = (list: string | undefined) => {
  const out: Record<number, Mode> = {}
  for (const pair of (list ?? '').split(',')) { const m = /^\s*(\d+)\s*=\s*(RINGING|DIRECT)\s*$/i.exec(pair); if (m) out[Number(m[1])] = m[2]!.toUpperCase() as Mode }
  return out
}
const fieldsOf = (g: Group): Fields => ({
  campaign_group_name: g.summary?.campaign_group_name ?? g.code, active: g.summary?.active ?? 'Y', campaigns: g.summary?.campaigns ?? '', junior_groups: g.summary?.junior_groups ?? '',
  senior_groups: g.summary?.senior_groups ?? '', transfer_connect: g.summary?.transfer_connect === 'DIRECT' ? 'DIRECT' : 'RINGING', campaign_modes: g.summary?.campaign_modes ?? '',
})
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'

export function DialSettings() {
  const { orgId } = useWorkspace()
  return orgId ? <Screen key={orgId} orgId={orgId} /> : <EmptyState title="Select an organization" />
}

function Screen({ orgId }: { orgId: number }) {
  const context = useWorkspace()
  const membership = context.organizations.find((o) => o.id === orgId)
  const canEdit = !!membership && ['manager', 'owner'].includes(membership.role) && !!context.session?.permissions.includes('carriers.manage')
  const org = '/api/v1/organizations/' + orgId
  const cache = useQueryClient()
  const campaigns = useQuery({ queryKey: ['dial-campaigns', orgId], queryFn: ({ signal }) => readDirectory<Campaign>(org + '/campaigns', signal) })
  const teams = useQuery({ queryKey: ['admin-groups', orgId], queryFn: ({ signal }) => readDirectory<Team>(org + '/teams', signal) })
  const groups = useQuery({ queryKey: ['admin', 'dial-groups', orgId], queryFn: ({ signal }) => readDirectory<Group>(org + '/admin/campaign-groups', signal) })
  const [error, setError] = useState('')
  const [adding, setAdding] = useState(false)
  const [name, setName] = useState('')
  const refresh = () => cache.invalidateQueries({ queryKey: ['admin', 'dial-groups', orgId] })
  const save = useMutation({
    mutationFn: async ({ group, next }: { group: Group; next: Fields }) => apiRequest(org + '/admin/campaign-groups/' + group.code, { method: 'PUT', body: JSON.stringify({ expected_revision: group.revision, settings: next }) }),
    onError: (e) => { setError(errorText(e)); void refresh() },
  })
  const create = useMutation({
    mutationFn: async () => {
      const code = (name.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 14) || 'GROUP') + String(Date.now()).slice(-5)
      const next: Fields = { campaign_group_name: name.trim(), active: 'Y', campaigns: '', junior_groups: '', senior_groups: '', transfer_connect: 'RINGING', campaign_modes: '' }
      return apiRequest(org + '/admin/campaign-groups', { method: 'POST', body: JSON.stringify({ code, settings: next }) })
    },
    onSuccess: async () => { setName(''); setAdding(false); setError(''); await refresh() },
    onError: (e) => setError(errorText(e)),
  })
  const remove = useMutation({
    mutationFn: (group: Group) => apiRequest(org + '/admin/campaign-groups/' + group.code, { method: 'DELETE' }),
    onSuccess: refresh, onError: (e) => setError(errorText(e)),
  })
  if (campaigns.isPending || groups.isPending || teams.isPending) return <Skeleton />
  if (campaigns.isError || groups.isError || teams.isError) return <ErrorState message={(campaigns.error ?? groups.error ?? teams.error)!.message} retry={() => { void campaigns.refetch(); void groups.refetch(); void teams.refetch() }} />

  const rows = campaigns.data.filter((c) => !c.archived_at)
  const list = groups.data
  const groupOf = (campaign: number) => list.find((g) => ids(g.summary?.campaigns).includes(campaign))
  const modeOf = (campaign: number) => { const g = groupOf(campaign); return g ? modes(g.summary?.campaign_modes)[campaign] ?? '' : '' }
  const effective = (campaign: number): Mode | '' => { const g = groupOf(campaign); return !g ? '' : (modes(g.summary?.campaign_modes)[campaign] ?? fieldsOf(g).transfer_connect) }

  const write = async (changes: { group: Group; next: Fields }[]) => {
    setError('')
    for (const c of changes) await save.mutateAsync(c).catch(() => undefined)
    await refresh()
  }
  const without = (g: Group, campaign: number): Fields => {
    const f = fieldsOf(g)
    const rest = Object.entries(modes(f.campaign_modes)).filter(([k]) => Number(k) !== campaign).map(([k, v]) => k + '=' + v).join(',')
    return { ...f, campaigns: ids(f.campaigns).filter((id) => id !== campaign).join(','), campaign_modes: rest }
  }
  const assign = (campaign: number, target: string) => {
    const from = groupOf(campaign)
    const to = list.find((g) => g.code === target)
    if (from?.code === to?.code) return
    const changes: { group: Group; next: Fields }[] = []
    if (from) changes.push({ group: from, next: without(from, campaign) })
    if (to) { const f = fieldsOf(to); changes.push({ group: to, next: { ...f, campaigns: [...ids(f.campaigns), campaign].join(',') } }) }
    void write(changes)
  }
  const setMode = (campaign: number, value: string) => {
    const g = groupOf(campaign)
    if (!g) return
    const f = fieldsOf(g)
    const map = modes(f.campaign_modes)
    if (value === '') delete map[campaign]; else map[campaign] = value as Mode
    void write([{ group: g, next: { ...f, campaign_modes: Object.entries(map).map(([k, v]) => k + '=' + v).join(',') } }])
  }
  const toggleTeam = (g: Group, key: 'junior_groups' | 'senior_groups', team: number) => {
    const f = fieldsOf(g)
    const set = new Set(ids(f[key]))
    if (set.has(team)) set.delete(team); else set.add(team)
    void write([{ group: g, next: { ...f, [key]: [...set].join(',') } }])
  }

  return (
    <div className="ds">
      <PageHeader title="Dial Settings" description="Group your campaigns, then choose how a transfer from a junior agent reaches a senior agent: Ringing (the senior's phone rings first) or Direct (the call connects by itself)." />
      {error && <p className="ds-error" role="alert">{error}</p>}

      <section className="ds-card">
        <h2>Campaigns</h2>
        <div className="ds-scroll">
          <table className="ds-table">
            <thead><tr><th>Campaign</th><th>Campaign group</th><th>Transfer connect</th><th>Effective</th></tr></thead>
            <tbody>
              {rows.length === 0 && <tr><td colSpan={4} className="ds-empty">No campaigns yet</td></tr>}
              {rows.map((c) => {
                const g = groupOf(c.id)
                return (
                  <tr key={c.id}>
                    <td>{c.parent_id ? <span className="ds-sub">↳ </span> : null}{c.name}<small> #{c.id}</small></td>
                    <td><select value={g?.code ?? ''} disabled={!canEdit || save.isPending} onChange={(e) => assign(c.id, e.target.value)}>
                      <option value="">— No group —</option>{list.map((x) => <option key={x.code} value={x.code}>{x.summary?.campaign_group_name || x.code}</option>)}
                    </select></td>
                    <td><select value={modeOf(c.id)} disabled={!canEdit || !g || save.isPending} onChange={(e) => setMode(c.id, e.target.value)}>
                      <option value="">Inherit from group</option><option value="DIRECT">Direct</option><option value="RINGING">Ringing</option>
                    </select></td>
                    <td>{effective(c.id) ? <span className={'ds-pill ' + (effective(c.id) === 'DIRECT' ? 'direct' : 'ring')}>{effective(c.id) === 'DIRECT' ? 'Direct' : 'Ringing'}</span> : <span className="ds-muted">Ringing (no group)</span>}</td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      </section>

      <section className="ds-card">
        <div className="ds-head"><h2>Campaign groups</h2>
          {canEdit && !adding && <Button type="button" onClick={() => setAdding(true)}>Add group</Button>}
        </div>
        {adding && (
          <form className="ds-add" onSubmit={(e) => { e.preventDefault(); if (name.trim()) create.mutate() }}>
            <input value={name} onChange={(e) => setName(e.target.value)} placeholder="Group name" maxLength={100} autoFocus required />
            <Button type="submit" disabled={create.isPending}>Create</Button>
            <button type="button" className="sc-link" onClick={() => { setAdding(false); setName('') }}>Cancel</button>
          </form>
        )}
        {list.length === 0 && !adding && <p className="ds-muted">No groups yet. Add one, then place campaigns in it from the table above.</p>}
        <div className="ds-groups">
          {list.map((g) => {
            const f = fieldsOf(g)
            const members = rows.filter((c) => ids(f.campaigns).includes(c.id))
            return (
              <article key={g.code} className="ds-group">
                <header>
                  <strong>{f.campaign_group_name || g.code}</strong>
                  <span className="ds-muted">{members.length} campaign{members.length === 1 ? '' : 's'}</span>
                  {canEdit && <button type="button" className="sc-link" onClick={() => { if (window.confirm('Delete this group? Its campaigns go back to Ringing.')) remove.mutate(g) }}>Delete</button>}
                </header>
                <div className="ds-row">
                  <label><span>Active</span><select value={f.active} disabled={!canEdit} onChange={(e) => void write([{ group: g, next: { ...f, active: e.target.value } }])}><option value="Y">Yes</option><option value="N">No</option></select></label>
                  <label><span>Default transfer connect</span><select value={f.transfer_connect} disabled={!canEdit} onChange={(e) => void write([{ group: g, next: { ...f, transfer_connect: e.target.value as Mode } }])}>
                    <option value="RINGING">Ringing — rings first</option><option value="DIRECT">Direct — connects by itself</option></select></label>
                </div>
                <div className="ds-teams">
                  <fieldset disabled={!canEdit}><legend>Junior user groups (transfer from)</legend>
                    {teams.data.length === 0 && <span className="ds-muted">No user groups yet</span>}
                    {teams.data.map((t) => <label key={t.id}><input type="checkbox" checked={ids(f.junior_groups).includes(t.id)} onChange={() => toggleTeam(g, 'junior_groups', t.id)} />{t.name}</label>)}
                  </fieldset>
                  <fieldset disabled={!canEdit}><legend>Senior user groups (transfer to)</legend>
                    {teams.data.map((t) => <label key={t.id}><input type="checkbox" checked={ids(f.senior_groups).includes(t.id)} onChange={() => toggleTeam(g, 'senior_groups', t.id)} />{t.name}</label>)}
                  </fieldset>
                </div>
                <p className="ds-hint">{ids(f.junior_groups).length === 0 && ids(f.senior_groups).length === 0 ? 'No junior or senior groups chosen: the mode applies to every transfer inside these campaigns.' : 'The mode applies only to transfers from a junior group to a senior group; anything else rings.'}</p>
              </article>
            )
          })}
        </div>
      </section>
    </div>
  )
}
