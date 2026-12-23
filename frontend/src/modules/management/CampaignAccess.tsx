import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { MultiSelect } from '@mantine/core'
import { ApiError, apiRequest, initializeCsrf } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState } from '../../ui'
import { isCustomRole } from '../../workspace-types'
import './campaign-access.css'

export type CampaignAssignment = { user_id: number; campaign_id: number; campaign_name: string; parent_id: number | null }
type Campaign = { id: number; name: string; parent_id?: number | null; archived_at: string | null }
type Target = { id: number; role: string; active: boolean }

const assignmentsKey = (orgId: number | null) => ['campaign-assignments', orgId] as const

/** Every member's campaign assignments in the current organization (only campaigns the viewer can see). */
export function useCampaignAssignments() {
  const { orgId, session } = useWorkspace()
  return useQuery({
    queryKey: assignmentsKey(orgId),
    enabled: orgId !== null && !!session?.permissions.includes('identity.users.read'),
    queryFn: ({ signal }) => apiRequest<CampaignAssignment[]>('/api/v1/organizations/' + orgId + '/campaign-assignments', { signal }).then((r) => r.data),
  })
}

/** Super Admin assigns anyone; an Admin assigns the agent and custom-role users they may create. */
export function canAssignCampaigns(permissions: string[], target: Target) {
  return target.active && target.role !== 'super_admin' && (permissions.includes('identity.users.manage')
    || (permissions.includes('identity.users.create_custom') && (target.role === 'agent' || isCustomRole(target.role)))
    || (permissions.includes('identity.users.manage_campaign') && (target.role === 'agent' || target.role === 'team_lead')))
}

/** Users table cell: the campaigns a member is assigned to. */
export function CampaignsCell({ user, assignments }: { user: Target; assignments: CampaignAssignment[] | undefined }) {
  if (user.role === 'super_admin') return <span className="campaign-cell-all">All campaigns</span>
  if (!assignments) return <span className="campaign-cell-none">—</span>
  const mine = assignments.filter((a) => a.user_id === user.id)
  if (!mine.length) return <span className="campaign-cell-none">No campaign</span>
  const shown = mine.slice(0, 2)
  return (
    <span className="campaign-cell" title={mine.map((a) => a.campaign_name).join(', ')}>
      {shown.map((a) => <span key={a.campaign_id} className="campaign-chip">{a.campaign_name}</span>)}
      {mine.length > shown.length && <span className="campaign-chip more">+{mine.length - shown.length}</span>}
    </span>
  )
}

/** Dropdown of the organization's campaigns. Groups are listed under their campaign; picking a campaign covers its groups. */
export function CampaignSelect({ campaigns, value, onChange, disabled, loading }: {
  campaigns: Campaign[]; value: Set<number>; onChange: (next: Set<number>) => void; disabled?: boolean; loading?: boolean
}) {
  const live = campaigns.filter((c) => !c.archived_at)
  const byName = (a: Campaign, b: Campaign) => a.name.localeCompare(b.name)
  const parents = live.filter((c) => !c.parent_id).sort(byName)
  const options = parents.flatMap((c) => [
    { value: String(c.id), label: c.name },
    ...live.filter((g) => g.parent_id === c.id).sort(byName).map((g) => ({ value: String(g.id), label: c.name + ' › ' + g.name })),
  ])
  return (
    <MultiSelect
      aria-label="Campaign access"
      data={options}
      value={[...value].map(String)}
      onChange={(next) => {
        const ids = new Set(next.map(Number))
        // A selected campaign already includes its groups, so drop any group chips under it.
        for (const g of live) if (g.parent_id && ids.has(g.parent_id)) ids.delete(g.id)
        onChange(ids)
      }}
      placeholder={loading ? 'Loading campaigns…' : options.length ? (value.size ? '' : 'Select campaigns') : 'No campaigns yet'}
      disabled={disabled || loading || !options.length}
      searchable clearable hidePickedOptions={false} checkIconPosition="right" maxDropdownHeight={180}
      comboboxProps={{ withinPortal: false, position: 'bottom-start', middlewares: { flip: true, shift: false } }}
      className="campaign-select"
    />
  )
}

/** Edit user, Access tab: the member's campaigns, saved with their own button. */
export function CampaignAccessEditor({ user }: { user: Target }) {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId
  const assignments = useCampaignAssignments()
  const campaigns = useQuery({
    queryKey: ['campaign-access-campaigns', orgId],
    enabled: orgId !== null,
    queryFn: ({ signal }) => readDirectory<Campaign>(base + '/campaigns', signal),
  })
  const current = useMemo(() => new Set((assignments.data ?? []).filter((a) => a.user_id === user.id).map((a) => a.campaign_id)), [assignments.data, user.id])
  const [picked, setPicked] = useState<Set<number> | null>(null)
  const chosen = picked ?? current
  const dirty = picked !== null && (picked.size !== current.size || [...picked].some((id) => !current.has(id)))
  const editable = canAssignCampaigns(session?.permissions ?? [], user)
  const save = useMutation({
    mutationFn: async () => {
      await initializeCsrf()
      return apiRequest(base + '/campaign-assignments/' + user.id, { method: 'PUT', body: JSON.stringify({ campaign_ids: [...chosen] }) })
    },
    onSuccess: async () => {
      setPicked(null)
      await cache.invalidateQueries({ queryKey: assignmentsKey(orgId) })
      notify('Campaign access saved')
    },
  })
  if (orgId === null) return null
  if (user.role === 'super_admin') return <p className="campaign-access-note">Super Admin has access to all campaigns.</p>
  return (
    <div className="campaign-field">
      <span className="campaign-field-label">Campaign access</span>
      {campaigns.isError || assignments.isError
        ? <ErrorState message="Campaigns could not be loaded." retry={() => { void campaigns.refetch(); void assignments.refetch() }} />
        : <CampaignSelect campaigns={campaigns.data ?? []} value={chosen} onChange={setPicked} disabled={!editable || save.isPending} loading={campaigns.isPending || assignments.isPending} />}
      {save.isError && <ErrorState message={save.error instanceof ApiError && save.error.status === 404
        ? 'This user is not in this workspace yet. Save the user with workspace access first, then save campaign access.'
        : save.error instanceof Error ? save.error.message : 'Campaign access could not be saved.'} />}
      {editable && dirty && (
        <div className="campaign-access-actions">
          <Button variant="primary" disabled={save.isPending} onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : 'Save campaign access'}</Button>
          <Button disabled={save.isPending} onClick={() => setPicked(null)}>Undo</Button>
        </div>
      )}
    </div>
  )
}

/** Save a new member's campaigns right after the account is created. */
export async function assignCampaigns(organization: number, user: number, campaignIds: number[]) {
  await initializeCsrf()
  return apiRequest('/api/v1/organizations/' + organization + '/campaign-assignments/' + user, { method: 'PUT', body: JSON.stringify({ campaign_ids: campaignIds }) })
}

/** "Add user": one dropdown field. The campaigns come from the workspace the user is being added to. */
export function NewUserCampaignPicker({ organization, role, value, onChange, disabled }: {
  organization: number; role: string; value: Set<number>; onChange: (next: Set<number>) => void; disabled: boolean
}) {
  const { session } = useWorkspace()
  const campaigns = useQuery({
    queryKey: ['campaign-access-campaigns', organization],
    queryFn: ({ signal }) => readDirectory<Campaign>('/api/v1/organizations/' + organization + '/campaigns', signal),
  })
  if (role === 'super_admin') return null
  if (!canAssignCampaigns(session?.permissions ?? [], { id: 0, role, active: true })) return null
  return (
    <div className="campaign-field">
      <span className="campaign-field-label">Campaign access</span>
      {campaigns.isError
        ? <ErrorState message="Campaigns could not be loaded." retry={() => void campaigns.refetch()} />
        : <CampaignSelect campaigns={campaigns.data ?? []} value={value} onChange={onChange} disabled={disabled} loading={campaigns.isPending} />}
    </div>
  )
}
