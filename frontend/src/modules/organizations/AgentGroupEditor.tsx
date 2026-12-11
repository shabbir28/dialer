import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Button, DirtyFormGuard, EmptyState, ErrorState, Field, Modal, Skeleton, Status, Tabs } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { GroupVicidialSettings } from './GroupVicidialSettings'
import { dialerPermissions, type DialerPermission } from '../agents/agent-permissions'
import type { DirectoryRow } from './directory'

export type UserGroup = DirectoryRow & {
  description?: string | null
  dialer_restrictions?: DialerPermission[]
}

export function AgentGroupEditor({ base, row, branches, members, membersLoading, membersError, canManage, close, saved }: {
  base: string
  row?: UserGroup
  branches: DirectoryRow[]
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
  const [branch, setBranch] = useState(String(row?.branch_id ?? (branches.length === 1 ? branches[0]?.id : '')))
  const [description, setDescription] = useState(row?.description ?? '')
  const [restrictions, setRestrictions] = useState<DialerPermission[]>(row?.dialer_restrictions ?? [])
  const [memberId, setMemberId] = useState('')
  const [confirmDiscard, setConfirmDiscard] = useState(false)
  const [validation, setValidation] = useState('')
  const membersPath = base.replace(/\/teams$/, '/memberships')
  const agents = row ? members.filter(member => member.team_id === row.id) : []
  const candidates = members.filter(member => member.is_agent && member.active && member.team_id === null)
  const save = useMutation({
    mutationFn: () => apiRequest<DirectoryRow>(row ? `${base}/${row.id}` : base, {
      method: row ? 'PATCH' : 'POST',
      body: JSON.stringify({ name: name.trim(), branch_id: Number(branch), description: description.trim() || null, dialer_restrictions: restrictions }),
    }),
    onSuccess: (response) => saved(row ? 'edit' : 'create', response.data.id),
    onError: (error) => {
      if (error instanceof ApiError && (error.fields.name || error.fields.branch_id || error.fields.description)) setTab('Overview')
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
  const dirty = name !== (row?.name ?? '') || description !== (row?.description ?? '') ||
    branch !== String(row?.branch_id ?? (branches.length === 1 ? branches[0]?.id : '')) ||
    restrictions.length !== (row?.dialer_restrictions?.length ?? 0) || restrictions.some(key => !row?.dialer_restrictions?.includes(key))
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
          if (!name.trim() || !branches.some(choice => String(choice.id) === branch)) {
            setTab('Overview')
            setValidation('Enter a group name and select a branch.')
            return
          }
          setValidation('')
          save.mutate()
        }}>
          <Tabs label="User group sections" tabs={['Overview', 'Dialer permissions', ...(row ? ['Members', 'VICIdial settings'] : [])].map(id => ({ id, label: id }))} value={tab} onChange={setTab} />
          {tab === 'Overview' && <div className="grid gap-3">
            <Field label="Name" error={fields.name}>
              <input value={name} onChange={event => setName(event.target.value)} disabled={!canManage} required maxLength={100} />
            </Field>
            <Field label="What it is for" error={fields.description}>
              <textarea value={description} onChange={event => setDescription(event.target.value)} disabled={!canManage} maxLength={500} rows={2} />
            </Field>
            <Field label="Branch" error={fields.branch_id}>
              <select value={branch} onChange={event => setBranch(event.target.value)} disabled={!canManage} required>
                <option value="">Select a branch</option>
                {branches.map(choice => <option key={choice.id} value={choice.id}>{choice.name}</option>)}
              </select>
            </Field>
            {canManage && branches.length === 0 && <p>Create a branch before adding a user group. <Link className="text-link" to="/admin/organization-structure">Open organization structure</Link></p>}
          </div>}
          {tab === 'Dialer permissions' && <fieldset className="grid gap-x-4 gap-y-2 sm:grid-cols-2">
            <legend className="mb-2">Changes apply on the next server request.</legend>
            {dialerPermissions.map(([code, label, hint]) => (
              <label key={code} className="panel flex items-start gap-3 p-3">
                <input type="checkbox" role="switch" aria-label={label} disabled={!canManage}
                  checked={!restrictions.includes(code)} onChange={event => setRestrictions(current => event.target.checked
                    ? current.filter(key => key !== code) : [...current, code])} />
                <span className="grid gap-1"><strong>{label}</strong><small className="text-muted">{hint}</small></span>
              </label>
            ))}
          </fieldset>}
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
            {canManage && <Button type="submit" variant="primary" disabled={pending || branches.length === 0 || (!!row && !dirty)}>
              {save.isPending ? 'Saving…' : row ? 'Save changes' : 'Create group'}
            </Button>}
            <Button onClick={requestClose} disabled={pending}>{canManage ? 'Cancel' : 'Close'}</Button>
          </div>
        </form>
      )}
    </Modal>
  )
}
