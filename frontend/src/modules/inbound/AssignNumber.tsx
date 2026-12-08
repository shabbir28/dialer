import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Button, ErrorState, Field, Modal, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { numberRouteLabels, type NumberRouteKind, type Preferences } from '../preference-preview'
import type { useNumberTargets } from './NumberSettingsFields'

type Stored = { version: number; settings: Preferences }
const voiceKeys = ['voice_url', 'voice_method', 'voice_fallback_url', 'voice_secret', 'voice_secret_set', 'voice_timeout_ms']

/**
 * Quick assignment of an inbound number to one extension: calls to the number then ring that extension's softphone.
 * It changes only the route; every other setting of the number is saved back as it was.
 */
export function AssignNumber({ base, id, label, approved, targets, close, saved }: {
  base: string; id: number; label: string; approved: boolean; targets: ReturnType<typeof useNumberTargets>
  close: () => void; saved: (message: string) => Promise<void>
}) {
  const url = base + '/destinations/' + id + '/settings'
  const current = useQuery({ queryKey: ['resource-preferences', url], staleTime: 0, refetchOnWindowFocus: false,
    queryFn: ({ signal }) => apiRequest<Stored>(url, { signal }).then(result => result.data) })
  const extensions = targets.data?.extension ?? []
  const route = current.data?.settings.route_type as NumberRouteKind | undefined
  const routeId = current.data?.settings.route_id
  const [choice, setChoice] = useState<string | null>(null)
  const chosen = choice ?? (route === 'extension' && typeof routeId === 'number' ? String(routeId) : '')
  const [filter, setFilter] = useState('')
  const shown = extensions.filter(item => (item.name + ' ' + (item.number ?? '')).toLowerCase().includes(filter.trim().toLowerCase()) || String(item.id) === chosen)
  const save = useMutation({
    mutationFn: async () => {
      const { queue_id, route_id, route_type, ...rest } = current.data!.settings
      void queue_id; void route_id; void route_type
      for (const key of voiceKeys) delete rest[key]
      const settings = chosen ? { ...rest, route_type: 'extension', route_id: Number(chosen) } : rest
      await apiRequest(url, { method: 'PUT', body: JSON.stringify({ expected_version: current.data!.version, settings }) })
    },
    onSuccess: () => saved(chosen ? 'Number assigned' : 'Number unassigned'),
  })
  const replaces = route !== undefined && route !== 'extension' && chosen !== ''
  return <Modal title={'Assign ' + label} onClose={() => { if (!save.isPending) close() }}>
    {current.isPending || targets.isPending ? <Skeleton /> : current.isError ? <ErrorState message={current.error.message} retry={() => void current.refetch()} /> : <form className="grid gap-3"
      onSubmit={event => { event.preventDefault(); save.mutate() }}>
      <p className="text-muted">Calls to this number ring the softphone of the extension you choose.</p>
      {extensions.length > 6 && <Field label="Find an extension"><input type="search" value={filter} placeholder="Name or number" onChange={event => setFilter(event.target.value)} /></Field>}
      <Field label="Extension"><select aria-label="Extension" value={chosen} onChange={event => setChoice(event.target.value)} disabled={save.isPending}>
        <option value="">Unassigned</option>
        {shown.map(item => <option key={item.id} value={item.id}>{item.name}{item.number ? ' · ' + item.number : ''}</option>)}
      </select></Field>
      {targets.isSuccess && !extensions.length && <p className="text-muted">There are no extensions to assign yet. Add one in Extensions first.</p>}
      {replaces && <p className="text-muted">This replaces the current route ({numberRouteLabels[route!]}).</p>}
      {!approved && <p className="text-muted">This number is still a draft. An owner must approve it before calls are routed.</p>}
      {save.isError && <ErrorState message={save.error.message} />}
      <div className="flex gap-2">
        <Button variant="primary" type="submit" disabled={save.isPending}>{save.isPending ? 'Saving…' : chosen ? 'Assign' : 'Save'}</Button>
        <Button disabled={save.isPending} onClick={close}>Cancel</Button>
      </div>
    </form>}
  </Modal>
}
