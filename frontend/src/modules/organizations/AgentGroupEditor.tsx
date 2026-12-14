import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Button, DirtyFormGuard, EmptyState, ErrorState, Field, Modal, Skeleton, Status, Tabs } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { GroupVicidialSettings } from './GroupVicidialSettings'
import type { DialerPermission } from '../agents/agent-permissions'
import type { DirectoryRow } from './directory'

export type GroupNumber = { id: number; name: string; number: string }
export type UserGroup = DirectoryRow & {
  description?: string | null
  dialer_restrictions?: DialerPermission[]
  campaign_id?: number | null
  active?: boolean
  call_routing?: string
  did_ids?: number[]
  dids?: GroupNumber[]
}
export type CampaignChoice = { id: number; name: string; parent_id?: number | null; archived_at?: string | null }
export type NumberChoice = GroupNumber & { group: { id: number; name: string } | null }

export const callRouting: [value: string, label: string, hint: string][] = [
  ['longest_idle', 'Longest waiting first', 'The free agent who has waited the longest gets the call.'],
  ['best_performance', 'Best performance first', 'The agent with the highest connect rate gets the call.'],
  ['fewest_calls', 'Fewest calls first', 'The agent with the fewest calls today gets the call.'],
  ['round_robin', 'Round robin', 'Agents take turns.'],
  ['random', 'Random', 'Any free agent.'],
]
const numberText = (choice: GroupNumber) => choice.name + ' · ' + choice.number

export function AgentGroupEditor({ base, row, campaigns, numbers, members, membersLoading, membersError, canManage, close, saved }: {
  base: string
  row?: UserGroup
  campaigns: CampaignChoice[] | null
  numbers: NumberChoice[]
  members: DirectoryRow[]
  membersLoading: boolean
  membersError?: string
  canManage: boolean
  close: () => void
  saved: (kind: 'create' | 'edit', id: number) => Promise<void>
}) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [tab, setTab] = useState('Overview')
  const [name, setName] = useState(row?.name ?? '')
  const [campaign, setCampaign] = useState(row?.campaign_id ? String(row.campaign_id) : '')
  const [active, setActive] = useState(row?.active === false ? '0' : '1')
  const [routing, setRouting] = useState(row?.call_routing ?? 'longest_idle')
  const [didIds, setDidIds] = useState<number[]>(row?.did_ids ?? [])
  const [didText, setDidText] = useState('')
  const [didProblem, setDidProblem] = useState('')
  const [description, setDescription] = useState(row?.description ?? '')
  const [memberId, setMemberId] = useState('')
  const [confirmDiscard, setConfirmDiscard] = useState(false)
  const [validation, setValidation] = useState('')
  const membersPath = base.replace(/\/teams$/, '/memberships')
  const agents = row ? members.filter(member => member.team_id === row.id) : []
  const candidates = members.filter(member => member.is_agent && member.active && member.team_id === null)
  const save = useMutation({
    mutationFn: () => apiRequest<DirectoryRow>(row ? `${base}/${row.id}` : base, {
      method: row ? 'PATCH' : 'POST',
      body: JSON.stringify({ name: name.trim(), description: description.trim() || null, campaign_id: campaign ? Number(campaign) : null, active: active === '1', call_routing: routing, did_ids: didIds }),
    }),
    onSuccess: (response) => saved(row ? 'edit' : 'create', response.data.id),
    onError: (error) => {
      if (error instanceof ApiError && Object.keys(error.fields).length) setTab('Overview')
    },
  })
  const assignment = useMutation({
    mutationFn: ({ id, team }: { id: number; team: number | null }) =>
      apiRequest(`${membersPath}/${id}/agent-group`, { method: 'PATCH', body: JSON.stringify({ team_id: team }) }),
    onSuccess: async (_, { team }) => {
      setMemberId('')
      await cache.invalidateQueries({ queryKey: ['directory', membersPath] })
      notify(team === null ? 'Agent removed from group' : 'Agent added to group')
    },
  })
  const savedIds = row?.did_ids ?? []
  const dirty = name !== (row?.name ?? '') || description !== (row?.description ?? '') ||
    campaign !== (row?.campaign_id ? String(row.campaign_id) : '') || active !== (row?.active === false ? '0' : '1') ||
    routing !== (row?.call_routing ?? 'longest_idle') || didIds.length !== savedIds.length || didIds.some(id => !savedIds.includes(id))
  const chosen = didIds.map(id => numbers.find(choice => choice.id === id) ?? row?.dids?.find(choice => choice.id === id)).filter((choice): choice is GroupNumber => !!choice)
  const free = numbers.filter(choice => !didIds.includes(choice.id) && (!choice.group || choice.group.id === row?.id))
  const topCampaigns = (campaigns ?? []).filter(item => !item.archived_at && !item.parent_id)
  function addNumber() {
    const text = didText.trim().toLowerCase()
    const digits = text.replace(/\D/g, '')
    if (!text) return
    const match = numbers.find(choice => numberText(choice).toLowerCase() === text || choice.name.toLowerCase() === text ||
      (digits.length >= 4 && choice.number.replace(/\D/g, '') === digits))
    if (!match) { setDidProblem('No approved number matches that. Pick one from the list.'); return }
    if (match.group && match.group.id !== row?.id) { setDidProblem(match.name + ' already belongs to "' + match.group.name + '".'); return }
    if (!didIds.includes(match.id)) setDidIds(current => [...current, match.id])
    setDidText(''); setDidProblem('')
  }
  const pending = save.isPending || assignment.isPending
  function requestClose() {
    if (pending) return
    if (dirty) setConfirmDiscard(true)
    else close()
  }
  const fields = save.error instanceof ApiError ? save.error.fields : {}

  return (
    <Modal editor title={confirmDiscard ? 'Discard changes?' : row?.name ?? 'New user group'} onClose={requestClose}>
      {confirmDiscard ? <>
        <p>Unsaved group settings will be lost.</p>
        <div className="actions"><Button onClick={() => setConfirmDiscard(false)}>Keep editing</Button><Button onClick={close} variant="danger">Discard</Button></div>
      </> : (
        <form className="form-stack" noValidate onSubmit={event => {
          event.preventDefault()
          if (!canManage || pending) return
          if (!name.trim()) {
            setTab('Overview')
            setValidation('Enter a group name.')
            return
          }
          setValidation('')
          save.mutate()
        }}>
          <Tabs label="User group sections" tabs={['Overview', ...(row ? ['Members', 'VICIdial settings'] : [])].map(id => ({ id, label: id }))} value={tab} onChange={setTab} />
          {tab === 'Overview' && <div className="grid gap-3">
            <Field label="Name" error={fields.name}>
              <input value={name} onChange={event => setName(event.target.value)} disabled={!canManage} required maxLength={100} />
            </Field>
            <Field label="What it is for" error={fields.description}>
              <textarea value={description} onChange={event => setDescription(event.target.value)} disabled={!canManage} maxLength={500} rows={2} />
            </Field>
            <Field label="Campaign" error={fields.campaign_id}>
              <select value={campaign} onChange={event => setCampaign(event.target.value)} disabled={!canManage || campaigns === null}>
                <option value="">{campaigns === null ? 'Campaigns are not available to you' : 'No campaign'}</option>
                {topCampaigns.map(top => {
                  const groups = (campaigns ?? []).filter(item => !item.archived_at && item.parent_id === top.id)
                  return groups.length ? <optgroup key={top.id} label={top.name}>
                    <option value={top.id}>{top.name}</option>
                    {groups.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
                  </optgroup> : <option key={top.id} value={top.id}>{top.name}</option>
                })}
              </select>
            </Field>
            <Field label="Status" error={fields.active}>
              <select value={active} onChange={event => setActive(event.target.value)} disabled={!canManage}>
                <option value="1">Active</option><option value="0">Inactive</option>
              </select>
            </Field>
            <Field label="Who gets an incoming call first" error={fields.call_routing}>
              <select value={routing} onChange={event => setRouting(event.target.value)} disabled={!canManage}>
                {callRouting.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
            </Field>
            <small className="text-muted">{callRouting.find(([value]) => value === routing)?.[2]} This choice is saved with the group; the dialer applies it to the calls on the group's numbers.</small>
            <div className="grid gap-2">
              <span className="font-medium">Numbers (DID) of this group</span>
              {chosen.length === 0 ? <small className="text-muted">No number yet.</small> : <ul className="flex flex-wrap gap-2" aria-label="Group numbers">
                {chosen.map(choice => <li key={choice.id} className="panel flex items-center gap-2 px-2 py-1">
                  <strong>{choice.name}</strong><span className="text-muted">{choice.number}</span>
                  {canManage && <button type="button" className="link-button" aria-label={'Remove ' + choice.name} onClick={() => setDidIds(current => current.filter(id => id !== choice.id))}>Remove</button>}
                </li>)}
              </ul>}
              {canManage && <div className="flex flex-wrap items-end gap-2">
                <div className="min-w-48 flex-1"><Field label="Add a number">
                  <input list="group-number-choices" value={didText} placeholder="Name or number" autoComplete="off" maxLength={60}
                    onChange={event => { setDidText(event.target.value); setDidProblem('') }}
                    onKeyDown={event => { if (event.key === 'Enter') { event.preventDefault(); addNumber() } }} />
                </Field></div>
                <datalist id="group-number-choices">{free.map(choice => <option key={choice.id} value={numberText(choice)} />)}</datalist>
                <Button onClick={addNumber} disabled={!didText.trim()}>Add number</Button>
              </div>}
              {didProblem && <small role="alert">{didProblem}</small>}
              {fields.did_ids && <small role="alert">{fields.did_ids}</small>}
            </div>
          </div>}
          {tab === 'Members' && row && <section className="grid gap-3" aria-label="Group members">
            <p className="text-muted">Member changes are saved when you add or remove an agent.</p>
            {membersLoading ? <Skeleton label="Loading group members" /> : membersError ? <ErrorState message={membersError} /> : <>
              {canManage && <div className="flex flex-wrap items-end gap-2">
                <div className="min-w-48 flex-1"><Field label="Unassigned agent">
                  <select value={memberId} onChange={event => setMemberId(event.target.value)} disabled={pending || !candidates.length}>
                    <option value="">{candidates.length ? 'Select an agent' : 'No unassigned agents'}</option>
                    {candidates.map(member => <option key={member.id} value={member.id}>{member.name}</option>)}
                  </select>
                </Field></div>
                <Button disabled={!memberId || pending} onClick={() => assignment.mutate({ id: Number(memberId), team: row.id })}>Add agent</Button>
              </div>}
              {agents.length === 0 ? <EmptyState title="No group members" /> : <ul className="divide-y divide-[var(--line)]">
                {agents.map(member => <li key={member.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                  <span className="flex flex-wrap items-center gap-2">{member.name} <Status>{member.active === false ? 'Inactive' : member.is_agent ? 'Agent' : member.role}</Status></span>
                  {canManage && member.is_agent && member.active && <Button aria-label={'Remove ' + member.name} disabled={pending}
                    onClick={() => assignment.mutate({ id: member.id, team: null })}>Remove</Button>}
                </li>)}
              </ul>}
            </>}
            {assignment.isError && <ErrorState message={assignment.error.message} />}
          </section>}
          {tab === 'VICIdial settings' && row && <GroupVicidialSettings base={base} team={row.id} writable={canManage} />}
          {validation && <ErrorState message={validation} />}
          {save.isError && <ErrorState message={save.error.message} />}
          <DirtyFormGuard dirty={dirty && !save.isSuccess} />
          <div className="actions">
            {canManage && <Button type="submit" variant="primary" disabled={pending || (!!row && !dirty)}>
              {save.isPending ? 'Saving…' : row ? 'Save changes' : 'Create group'}
            </Button>}
            <Button onClick={requestClose} disabled={pending}>{canManage ? 'Cancel' : 'Close'}</Button>
          </div>
        </form>
      )}
    </Modal>
  )
}
