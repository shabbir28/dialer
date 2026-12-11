import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, Skeleton } from '../../ui'
import { readDirectory } from './directory'

type Field = { key: string; label: string; type: 'text' | 'choice'; default: string; max?: number; options?: string[]; note?: string }
type View = {
  sections: { name: string; fields: Field[] }[]
  reports: Record<string, string>
  users: number
  active_users: number
  version: number
  settings: Record<string, string>
  lists: Record<'campaigns' | 'allowed_reports' | 'agent_status_viewable_groups' | 'admin_viewable_groups' | 'shifts', string[]>
}
type Named = { id: number; name: string }

const pick = (set: (v: string[]) => void) => (e: React.ChangeEvent<HTMLSelectElement>) => set(Array.from(e.target.selectedOptions, (o) => o.value))

/** The VICIdial Modify User Group screen of one team. An empty list means "all". */
export function GroupVicidialSettings({ base, team, writable }: { base: string; team: number; writable: boolean }) {
  const cache = useQueryClient()
  const url = base + '/' + team + '/vicidial'
  const orgBase = base.replace(/\/teams$/, '')
  const key = ['group-vicidial', url]
  const view = useQuery({ queryKey: key, queryFn: async ({ signal }) => (await apiRequest<View>(url, { signal })).data })
  const campaigns = useQuery({ queryKey: ['gv-campaigns', orgBase], queryFn: ({ signal }) => readDirectory<Named>(orgBase + '/campaigns', signal) })
  const teams = useQuery({ queryKey: ['gv-teams', orgBase], queryFn: ({ signal }) => readDirectory<Named>(base, signal) })
  const shifts = useQuery({ queryKey: ['gv-shifts', orgBase], retry: false, queryFn: ({ signal }) => readDirectory<{ code: string; name: string | null }>(orgBase + '/admin/shifts', signal) })
  const [settings, setSettings] = useState<Record<string, string>>({})
  const [lists, setLists] = useState<View['lists'] | null>(null)
  const [saved, setSaved] = useState(false)
  useEffect(() => { if (view.data) { setSettings(view.data.settings); setLists(view.data.lists) } }, [view.data])
  const save = useMutation({
    mutationFn: async () => (await apiRequest<View>(url, { method: 'PUT', body: JSON.stringify({
      expected_version: view.data!.version, settings,
      lists: { ...lists, campaigns: lists!.campaigns.map(Number), agent_status_viewable_groups: lists!.agent_status_viewable_groups.map(Number), admin_viewable_groups: lists!.admin_viewable_groups.map(Number) } }) })).data,
    onSuccess: (next) => { cache.setQueryData(key, next); setSaved(true) },
  })
  if (view.isPending || !lists) return <Skeleton />
  if (view.isError) return <ErrorState message={view.error.message} retry={() => void view.refetch()} />
  const multi = (label: string, k: keyof View['lists'], options: { value: string; label: string }[]) => (
    <label className="grid gap-1">
      <span>{label}</span>
      <select multiple size={Math.min(6, options.length + 1)} aria-label={label} disabled={!writable} value={lists[k]}
        onChange={pick((v) => { setSaved(false); setLists({ ...lists, [k]: v.filter(Boolean) }) })}>
        <option value="">-- ALL --</option>
        {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
      </select>
    </label>
  )
  return (
    <div className="grid gap-4">
      <p className="text-muted">{view.data.users} users in this group, {view.data.active_users} active. Settings the VICIdial screen has but this workspace cannot run yet are marked "Stored only".</p>
      {view.data.sections.map((section) => (
        <fieldset key={section.name} className="grid gap-3 sm:grid-cols-2">
          <legend className="mb-2 font-semibold">{section.name}</legend>
          {section.fields.map((f) => (
            <label key={f.key} className="grid gap-1">
              <span>{f.label}</span>
              {f.type === 'choice'
                ? <select value={settings[f.key] ?? f.default} disabled={!writable} onChange={(e) => { setSaved(false); setSettings({ ...settings, [f.key]: e.target.value }) }}>
                    {f.options!.map((o) => <option key={o} value={o}>{o}</option>)}
                  </select>
                : <input value={settings[f.key] ?? ''} maxLength={f.max} disabled={!writable} onChange={(e) => { setSaved(false); setSettings({ ...settings, [f.key]: e.target.value }) }} />}
              {f.note && <small className="text-muted">{f.note}</small>}
            </label>
          ))}
        </fieldset>
      ))}
      <fieldset className="grid gap-3 sm:grid-cols-2">
        <legend className="mb-2 font-semibold">What this group can reach</legend>
        {multi('Allowed Campaigns', 'campaigns', (campaigns.data ?? []).map((c) => ({ value: String(c.id), label: c.name })))}
        {multi('Allowed Reports', 'allowed_reports', Object.entries(view.data.reports).map(([k, label]) => ({ value: k, label })))}
        {multi('Agent Status Viewable Groups', 'agent_status_viewable_groups', (teams.data ?? []).map((t) => ({ value: String(t.id), label: t.name })))}
        {multi('Shifts (used with Shift Enforcement)', 'shifts', (shifts.data ?? []).map((x) => ({ value: x.code, label: x.code + ' - ' + (x.name ?? '') })))}
        {multi('Allowed User Groups', 'admin_viewable_groups', (teams.data ?? []).map((t) => ({ value: String(t.id), label: t.name })))}
      </fieldset>
      {save.isError && <ErrorState message={save.error.message} />}
      {writable && <div className="actions"><Button variant="primary" disabled={save.isPending} onClick={() => { setSaved(false); save.mutate() }}>SUBMIT</Button>{saved && <span role="status">Saved</span>}</div>}
    </div>
  )
}
