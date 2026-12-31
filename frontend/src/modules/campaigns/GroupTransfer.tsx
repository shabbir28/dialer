import { Fragment, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Phone, Plus, Trash2 } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import type { CampaignRow } from '../configuration-review/CampaignWorkspace'
import '../users/users.css'
import './campaigns.css'

const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'
type TableRow = Record<string, string | null>
const tablesOf = (row: CampaignRow) => ((row.configuration.options as Record<string, unknown>).vicidial_tables ?? {}) as Record<string, TableRow[]>

/**
 * The Transfer screen of the User Groups page: every campaign and user group is a source, and its "Transfers to" cell holds the
 * campaign or user group its calls go to. "Add transfer" keeps named phone numbers for each source: the agents of that campaign or
 * user group see them by name in the web phone's transfer panel. A campaign's presets (Campaigns > Presets) belong to all its user
 * groups, and each user group can switch some of them off here.
 */
type TransferContact = { name: string; number: string }

/** The "Add transfer" popup: named phone numbers of one campaign or user group. Save replaces the whole list. */
function TransferNumbers({ orgId, source, title, initial, onClose }: { orgId: number; source: number; title: string; initial: TransferContact[]; onClose: () => void }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [rows, setRows] = useState<TransferContact[]>(initial.length ? initial : [{ name: '', number: '' }])
  const clean = rows.map((row) => ({ name: row.name.trim(), number: row.number.replace(/[\s().-]/g, '') })).filter((row) => row.name || row.number)
  const bad = clean.findIndex((row) => !row.name || !/^\+?[0-9]{7,20}$/.test(row.number))
  const repeated = clean.findIndex((row, i) => clean.findIndex((other) => other.number === row.number) !== i)
  const problem = bad >= 0 ? 'Give every row a name and a phone number of 7 to 20 digits.' : repeated >= 0 ? clean[repeated]!.number + ' is added twice.' : ''
  const save = useMutation({
    mutationFn: () => apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfer-contacts/' + source, { method: 'PUT', body: JSON.stringify({ contacts: clean }) }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['campaign-transfer-contacts'] }); notify('Transfer numbers saved'); onClose() },
  })
  const set = (index: number, field: keyof TransferContact, value: string) => setRows((list) => list.map((row, i) => i === index ? { ...row, [field]: value } : row))
  return (
    <Modal title={'Transfer numbers · ' + title} onClose={() => { if (!save.isPending) onClose() }}>
      <form className="xf-form" onSubmit={(e) => { e.preventDefault(); if (!problem) save.mutate() }} autoComplete="off">
        <p className="au-note">Agents of {title} see these names in the transfer panel and transfer a call to one with a click.</p>
        <div className="xf-rows">
          <span className="au-label">Name</span><span className="au-label">Number</span><span />
          {rows.map((row, i) => (
            <div className="xf-row" key={i}>
              <input aria-label={'Name ' + (i + 1)} placeholder="Name" maxLength={60} value={row.name} onChange={(e) => set(i, 'name', e.target.value)} />
              <input aria-label={'Number ' + (i + 1)} placeholder="Phone number" inputMode="tel" maxLength={28} value={row.number} onChange={(e) => set(i, 'number', e.target.value.replace(/[^0-9+\s().-]/g, ''))} />
              <button type="button" className="xf-row-remove" aria-label={'Remove row ' + (i + 1)} title="Remove" onClick={() => setRows((list) => list.length === 1 ? [{ name: '', number: '' }] : list.filter((_, j) => j !== i))}><Trash2 aria-hidden="true" size={14} /></button>
            </div>
          ))}
        </div>
        <button type="button" className="xf-add" disabled={rows.length >= 50} onClick={() => setRows((list) => [...list, { name: '', number: '' }])}><Plus aria-hidden="true" size={14} />Add another number</button>
        {(problem || save.isError) && <p className="vc-error" role="alert">{problem || errorText(save.error)}</p>}
        <div className="actions"><Button type="button" onClick={onClose} disabled={save.isPending}>Cancel</Button><Button type="submit" variant="primary" disabled={save.isPending || !!problem}>{save.isPending ? 'Saving…' : 'Save'}</Button></div>
      </form>
    </Modal>
  )
}

export function GroupTransfer() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const canMove = !!session?.permissions.includes('identity.users.manage') || !!session?.permissions.includes('identity.users.manage_campaign')
  const canPresets = !!session?.permissions.includes('campaigns.manage')
  const base = '/api/v1/organizations/' + orgId + '/campaigns'
  const campaignsQ = useQuery({ queryKey: ['registry', base], enabled: !!orgId, retry: false, queryFn: ({ signal }) => readDirectory<CampaignRow>(base, signal) })
  const routesQ = useQuery({ queryKey: ['campaign-transfers', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ source_campaign_id: number; target_campaign_id: number }[]>('/api/v1/organizations/' + orgId + '/campaign-transfers', { signal })).data })
  const live = (campaignsQ.data ?? []).filter((c) => !c.archived_at)
  const byId = new Map(live.map((c) => [c.id, c]))
  const label = (c: CampaignRow) => { const parent = c.parent_id ? byId.get(c.parent_id) : undefined; return parent ? parent.name + ' › ' + c.name : c.name + ' (whole campaign)' }
  const ordered = live.filter((c) => !c.parent_id).flatMap((c) => [c, ...live.filter((g) => g.parent_id === c.id)])
  const routes = routesQ.data ?? []
  const contactsQ = useQuery({ queryKey: ['campaign-transfer-contacts', orgId], enabled: !!orgId, retry: false,
    queryFn: async ({ signal }) => (await apiRequest<{ campaign_id: number; name: string; number: string }[]>('/api/v1/organizations/' + orgId + '/campaign-transfer-contacts', { signal })).data })
  const contactsOf = (source: number) => (contactsQ.data ?? []).filter((row) => row.campaign_id === source).map(({ name, number }) => ({ name, number }))
  const [numbersFor, setNumbersFor] = useState<CampaignRow | null>(null)
  const targetOf = (source: number) => routes.find((r) => r.source_campaign_id === source)?.target_campaign_id
  const save = useMutation({
    mutationFn: ({ source, target }: { source: number; target: number | null }) => target === null
      ? apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfers/' + source, { method: 'DELETE' })
      : apiRequest('/api/v1/organizations/' + orgId + '/campaign-transfers/' + source, { method: 'PUT', body: JSON.stringify({ target_campaign_id: target }) }),
    onSuccess: async (_data, v) => { await cache.invalidateQueries({ queryKey: ['campaign-transfers'] }); notify(v.target === null ? 'Transfer removed' : 'Transfer saved') },
    onError: async (error) => { await cache.invalidateQueries({ queryKey: ['campaign-transfers'] }); notify(errorText(error)) },
  })
  // A campaign preset is on for a user group unless the group lists it under "presets_off".
  const toggle = useMutation({
    mutationFn: ({ group, name }: { group: CampaignRow; name: string }) => {
      const options = group.configuration.options as Record<string, unknown>
      const current = (options.vicidial_tables ?? {}) as Record<string, unknown>
      const off = tablesOf(group).presets_off ?? []
      const isOff = off.some((e) => String(e.preset_name ?? '').toUpperCase() === name.toUpperCase())
      const next = isOff ? off.filter((e) => String(e.preset_name ?? '').toUpperCase() !== name.toUpperCase()) : [...off, { preset_name: name }]
      return apiRequest(base + '/' + group.id, { method: 'PATCH', body: JSON.stringify({ expected_revision: group.configuration.revision, options: { ...options, vicidial_tables: { ...current, presets_off: next } } }) })
    },
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify('Presets of the user group saved') },
    onError: async (error) => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify(errorText(error)) },
  })
  const presetsCell = (c: CampaignRow) => {
    const parent = c.parent_id ? byId.get(c.parent_id) : undefined
    if (!parent) return <span className="vc-muted">All user groups</span>
    const names = (tablesOf(parent).presets ?? []).map((e) => String(e.preset_name ?? '')).filter(Boolean)
    if (names.length === 0) return <span className="vc-muted">None on the campaign</span>
    const off = new Set((tablesOf(c).presets_off ?? []).map((e) => String(e.preset_name ?? '').toUpperCase()))
    return names.map((name) => {
      const on = !off.has(name.toUpperCase())
      return <button key={name} type="button" role="switch" aria-checked={on} aria-label={name + ' for ' + c.name} className={'vc-chip' + (on ? ' on' : '')} disabled={!canPresets || toggle.isPending}
        title={on ? 'On for this user group: click to switch off' : 'Off for this user group: click to switch on'} onClick={() => toggle.mutate({ group: c, name })}>{name}</button>
    })
  }
  return (
    <div className="vc-modify ua-page">
      <div className="vc-card">
        <div className="vc-card-head ua-head"><div className="ua-title"><h2>Transfer</h2></div></div>
        {!canMove ? <EmptyState title="Transfer is not available" />
          : campaignsQ.isPending || routesQ.isPending ? <Skeleton label="Loading campaigns" />
          : campaignsQ.isError || routesQ.isError ? <ErrorState message="Transfers could not be loaded." retry={() => { void campaignsQ.refetch(); void routesQ.refetch() }} />
          : ordered.length === 0 ? <EmptyState title="No campaigns yet" />
          : (
            <div className="vc-scroll">
              <table className="vc-table xf-table">
                <thead><tr><th>Source campaign</th><th>Type</th><th>Transfers to</th><th>Campaign presets</th><th>Add transfer</th></tr></thead>
                <tbody>
                  {ordered.map((c) => {
                    const target = targetOf(c.id)
                    const to = target ? byId.get(target) : undefined
                    const count = contactsOf(c.id).length
                    return (
                      <Fragment key={c.id}>
                        <tr>
                          <td className={c.parent_id ? 'xf-group' : undefined}><b>{c.name}</b></td>
                          <td>{c.parent_id ? 'User group' : 'Campaign'}</td>
                          <td>
                            {to ? (
                              <span className="xf-set"><b>{label(to)}</b><button type="button" className="xf-remove" disabled={save.isPending} onClick={() => save.mutate({ source: c.id, target: null })}>Remove</button></span>
                            ) : (
                              <select className="user-move" aria-label={'Where ' + c.name + ' transfers to (None: nobody is offered)'} value="" disabled={save.isPending} onChange={(e) => { if (e.target.value) save.mutate({ source: c.id, target: Number(e.target.value) }) }}>
                                <option value="">None</option>
                                {ordered.filter((d) => d.id !== c.id).map((d) => <option key={d.id} value={d.id}>{label(d)}</option>)}
                              </select>
                            )}
                          </td>
                          <td className="vc-statuses">{presetsCell(c)}</td>
                          <td>
                            <button type="button" className={'xf-numbers' + (count ? ' has' : '')} disabled={contactsQ.isPending || contactsQ.isError} onClick={() => setNumbersFor(c)} aria-label={'Transfer numbers of ' + c.name}>
                              {count ? <Phone aria-hidden="true" size={13} /> : <Plus aria-hidden="true" size={13} />}{count ? count + (count === 1 ? ' number' : ' numbers') : 'Add transfer'}
                            </button>
                          </td>
                        </tr>
                      </Fragment>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
      </div>
      {numbersFor && orgId && (
        <TransferNumbers orgId={orgId} source={numbersFor.id} title={numbersFor.parent_id ? (byId.get(numbersFor.parent_id)?.name ?? '') + ' › ' + numbersFor.name : numbersFor.name}
          initial={contactsOf(numbersFor.id)} onClose={() => setNumbersFor(null)} />
      )}
    </div>
  )
}
