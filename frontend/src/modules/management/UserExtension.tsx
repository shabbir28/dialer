import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, Field, Skeleton } from '../../ui'
import { readDirectory } from '../organizations/directory'

type Profile = { id: number; version: number; name: string; fields: Record<string, string | number> }
type Endpoint = { code: string; kind: string; name: string; archived_at: string | null }

export function extensionProfilesUrl(workspaceId: number | null | undefined) {
  return `/api/v1/organizations/${workspaceId}/configuration/extension-profiles`
}

export function useExtensionInventory(workspaceId: number | null | undefined, browse = false) {
  const { session, organizations } = useWorkspace()
  const workspace = organizations.find(item => item.id === workspaceId)
  const allowed = !!workspace && ['owner', 'manager'].includes(workspace.role) &&
    ['carriers.read', 'carriers.manage'].every(permission => session?.permissions.includes(permission))
  const readable = !!workspace && !!session?.permissions.includes('carriers.read') && !!session?.permissions.includes('organizations.read')
  const enabled = allowed || (browse && readable)
  const assetsUrl = `/api/v1/organizations/${workspaceId}/carrier-assets`
  const profilesUrl = extensionProfilesUrl(workspaceId)
  const inventory = useQuery({
    queryKey: ['registry', assetsUrl], enabled, refetchOnMount: 'always',
    queryFn: ({ signal }) => readDirectory<Endpoint>(assetsUrl, signal),
  })
  const profiles = useQuery({
    queryKey: ['register', profilesUrl, 'all'], enabled, refetchOnMount: 'always',
    queryFn: ({ signal }) => readDirectory<Profile>(profilesUrl, signal),
  })
  const activeCodes = new Set(inventory.data?.filter(item => item.kind === 'endpoint' && !item.archived_at).map(item => item.code))
  const existing = enabled ? profiles.data?.filter(p => activeCodes.has(String(p.fields.asset_code))) ?? [] : []
  const configuredCodes = new Set(existing.map(profile => String(profile.fields.asset_code)))
  return {
    allowed,
    readable: enabled,
    ownAssignmentId: enabled ? profiles.data?.find(p => Number(p.fields.assigned_user_id) === session?.id)?.id ?? null : null,
    unconfigured: enabled ? inventory.data?.filter(item => activeCodes.has(item.code) && !configuredCodes.has(item.code)) ?? [] : [],
    profiles: existing,
    available: existing.filter(p => p.fields.status === 'Active' && p.fields.assigned_user_id == null),
    pending: inventory.isPending || profiles.isPending,
    failed: inventory.isError || profiles.isError,
    retry: () => { void inventory.refetch(); void profiles.refetch() },
  }
}

function extensionLabel(profile: Profile) {
  return `${profile.name} · ${profile.fields.number ?? profile.fields.asset_code}`
}

function ExtensionSelect({ options, value, onChange, error }: {
  options: Profile[]; value: string; onChange: (value: string) => void; error?: string
}) {
  return (
    <>
      <Field label="Available extension" error={error}>
        <select value={value} onChange={event => onChange(event.target.value)} aria-invalid={!!error} disabled={!options.length && !value}>
          <option value="">{options.length ? 'Select extension' : 'No available extensions'}</option>
          {value && !options.some(profile => String(profile.id) === value) && <option value={value} disabled>Extension no longer available</option>}
          {options.map(profile => <option key={profile.id} value={profile.id}>{extensionLabel(profile)}</option>)}
        </select>
      </Field>
      {!options.length && <p>Active, unassigned extensions appear here. <Link className="text-link" to="/admin/phones">Open Extensions</Link></p>}
    </>
  )
}

export function NewUserExtension({ workspaceId, value, onChange, error }: {
  workspaceId: number | undefined; value: number | undefined; onChange: (id: number | undefined) => void; error?: string
}) {
  const inventory = useExtensionInventory(workspaceId)
  if (!workspaceId) return <p>Choose a workspace to see its available extensions.</p>
  if (!inventory.allowed) return <p>Extension assignment requires carrier management access in this workspace.</p>
  if (inventory.failed) return <ErrorState message="Available extensions could not be loaded." retry={inventory.retry} />
  if (inventory.pending) return <Skeleton label="Loading extensions" />
  return <ExtensionSelect options={inventory.available} value={value?.toString() ?? ''} error={error}
    onChange={next => onChange(next ? Number(next) : undefined)} />
}

export function UserExtension({ userId }: { userId: number }) {
  const { orgId, notify } = useWorkspace()
  const [selected, select] = useState('')
  const cache = useQueryClient()
  const inventory = useExtensionInventory(orgId)
  const url = extensionProfilesUrl(orgId)
  const membershipUrl = `/api/v1/organizations/${orgId}/memberships`
  const members = useQuery({
    queryKey: ['directory', membershipUrl], enabled: inventory.allowed,
    queryFn: ({ signal }) => readDirectory<{ id: number }>(membershipUrl, signal),
  })
  const current = inventory.profiles.find(profile => profile.fields.assigned_user_id === userId)
  const selectedProfile = inventory.available.find(profile => String(profile.id) === selected)
  const save = useMutation({
    mutationFn: async () => {
      const target = current ?? selectedProfile
      if (!target) throw new Error('Select an available extension.')
      const fields = { ...target.fields }
      if (current) delete fields.assigned_user_id
      else fields.assigned_user_id = userId
      await apiRequest(`${url}/${target.id}`, {
        method: 'PATCH', body: JSON.stringify({ name: target.name, fields, expected_version: target.version }),
      })
    },
    onSuccess: async () => {
      select('')
      await Promise.all([
        cache.invalidateQueries({ queryKey: ['register', url] }),
        cache.invalidateQueries({ queryKey: ['softphone', orgId] }),
      ])
      notify('Extension assignment saved')
    },
    onError: () => inventory.retry(),
  })
  if (!inventory.allowed) return <p>Extension assignment requires carrier management access in the selected workspace.</p>
  if (members.isError || inventory.failed) return <ErrorState message="Extension assignments could not be loaded." retry={() => {
    void members.refetch()
    inventory.retry()
  }} />
  if (members.isPending || inventory.pending) return <Skeleton label="Loading extensions" />
  if (!members.data.some(member => member.id === userId)) return <p>Add this user to the workspace before assigning an extension.</p>
  return (
    <div className="grid gap-2">
      {current ? <p>{extensionLabel(current)}</p> : <ExtensionSelect options={inventory.available} value={selected} onChange={select} />}
      {(current || inventory.available.length > 0) && (
        <Button disabled={save.isPending || (!current && !selectedProfile)} onClick={() => save.mutate()}>
          {current ? 'Unassign extension' : 'Assign extension'}
        </Button>
      )}
      {save.isError && <ErrorState message={save.error.message} />}
    </div>
  )
}
