import { Fragment, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ApiError, apiRequest, initializeCsrf } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'

type Effect = 'live' | 'builtin' | 'stored' | 'external' | 'info'
interface SettingField {
  key: string; label: string; kind: string; effect: Effect; default?: string; help?: string; options?: string[]; option_labels?: Record<string, string>; min?: number; max?: number
  value: string | string[] | null; set?: boolean
}
interface Section { id: string; title: string; note: string; fields: SettingField[] }
interface View { revision: number; sections: Section[] }
type Draft = Record<string, string | string[] | null>

const url = '/api/v1/system/platform-settings'
const effectText: Record<Effect, [string, 'good' | 'neutral']> = {
  live: ['Works now', 'good'], builtin: ['Always on', 'good'], stored: ['Saved only', 'neutral'], external: ['Other system', 'neutral'], info: ['Read-only', 'neutral'],
}

function Control({ field, value, onChange }: { field: SettingField; value: string | string[] | null; onChange: (next: string | string[] | null) => void }) {
  const text = typeof value === 'string' ? value : ''
  const common = { id: 'ps-' + field.key, 'aria-label': field.label }
  switch (field.kind) {
    case 'ro': return <span>{String(field.value ?? '')}</span>
    case 'tog': return <select {...common} value={text} onChange={e => onChange(e.target.value)}><option value="0">0</option><option value="1">1</option></select>
    case 'yn': return <select {...common} value={text} onChange={e => onChange(e.target.value)}><option value="Y">Y</option><option value="N">N</option></select>
    case 'sel': return <select {...common} value={text} onChange={e => onChange(e.target.value)}>{field.options?.map(item => <option key={item} value={item}>{field.option_labels?.[item] ?? item}</option>)}</select>
    case 'int': return <input {...common} type="number" inputMode="numeric" min={field.min} max={field.max} value={text} onChange={e => onChange(e.target.value)} />
    case 'gmt': return <input {...common} type="number" step="0.25" min={-12} max={14} value={text} onChange={e => onChange(e.target.value)} />
    case 'time': return <input {...common} inputMode="numeric" maxLength={4} pattern="[0-2][0-9][0-5][0-9]" value={text} onChange={e => onChange(e.target.value)} />
    case 'text': return <textarea {...common} rows={7} maxLength={4000} value={text} onChange={e => onChange(e.target.value)} />
    case 'secret': return <input {...common} type="password" autoComplete="new-password" maxLength={255} value={text}
      placeholder={field.set ? 'Saved — type to replace' : 'Not set'} onChange={e => onChange(e.target.value)} />
    case 'multi': {
      const chosen = Array.isArray(value) ? value : []
      if (!field.options?.length) return <input {...common} placeholder="Comma separated" value={chosen.join(', ')} onChange={e => onChange(e.target.value.split(',').map(item => item.trim()).filter(Boolean))} />
      return <span className="flex flex-wrap gap-2">{field.options.map(option => <label key={option} className="flex items-center gap-1">
        <input type="checkbox" checked={chosen.includes(option)} onChange={e => onChange(e.target.checked ? [...chosen, option] : chosen.filter(item => item !== option))} />{option}</label>)}</span>
    }
    default: return <input {...common} maxLength={255} value={text} onChange={e => onChange(e.target.value)} />
  }
}

/** Every system setting of the original page, grouped the same way, each marked with what it does in this application. */
export default function PlatformSettings() {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [draft, setDraft] = useState<Draft>({})
  const [search, setSearch] = useState('')
  const [group, setGroup] = useState('')
  const view = useQuery({ queryKey: ['platform-settings'], queryFn: async ({ signal }) => (await apiRequest<View>(url, { signal })).data })
  const save = useMutation({
    mutationFn: async () => { await initializeCsrf(); return apiRequest<View>(url, { method: 'PATCH', body: JSON.stringify({ expected_revision: view.data?.revision, values: draft }) }) },
    onSuccess: async result => { cache.setQueryData(['platform-settings'], result.data); setDraft({}); notify('System settings saved.'); await cache.invalidateQueries({ queryKey: ['display-settings'] }) },
  })
  const needle = search.trim().toLowerCase()
  const sections = useMemo(() => (view.data?.sections ?? []).filter(section => !group || section.id === group).map(section => ({ ...section, fields: section.fields.filter(field => !needle || field.label.toLowerCase().includes(needle) || field.key.includes(needle)) })).filter(section => section.fields.length), [view.data, needle, group])
  const total = sections.reduce((sum, section) => sum + section.fields.length, 0)
  const changed = Object.keys(draft).length
  const conflict = save.error instanceof ApiError && save.error.status === 409
  return <div className="page-stack">
    <PageHeader title="System Settings" description="Platform-wide settings. A badge on each one says whether this application uses it yet.">
      <Button variant="primary" disabled={!changed || save.isPending} onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : changed ? `Save ${changed} change${changed === 1 ? '' : 's'}` : 'Save'}</Button>
      {changed > 0 && <Button disabled={save.isPending} onClick={() => setDraft({})}>Discard changes</Button>}
    </PageHeader>
    <div className="flex flex-wrap items-center gap-3">
      <input type="search" aria-label="Find a setting" placeholder="Find a setting" value={search} onChange={e => setSearch(e.target.value)} className="min-w-[14rem] flex-1" />
      <select aria-label="Group" value={group} onChange={e => setGroup(e.target.value)}>
        <option value="">All groups</option>
        {view.data?.sections.map(section => <option key={section.id} value={section.id}>{section.title}</option>)}
      </select>
      {view.data && <span className="text-muted">{total} setting{total === 1 ? '' : 's'}</span>}
    </div>
    {save.isError && <ErrorState message={conflict ? 'Someone else changed the settings. Reload and make your changes again.' : save.error.message} retry={conflict ? () => { setDraft({}); void view.refetch() } : undefined} />}
    {view.isError ? <ErrorState message={view.error.message} retry={() => void view.refetch()} /> : !view.data ? <Skeleton label="Loading system settings" /> : !sections.length ? <p className="text-muted">No setting matches.</p> : <div className="table-scroll">
      <table aria-label="System settings">
        <thead><tr><th scope="col">Setting</th><th scope="col">Value</th><th scope="col">Status</th></tr></thead>
        <tbody>
          {sections.map(section => <Fragment key={section.id}>
            <tr><th colSpan={3} scope="colgroup" className="text-left">{section.title}{section.note && <small className="block font-normal text-muted">{section.note}</small>}</th></tr>
            {section.fields.map(field => {
              const [label, tone] = effectText[field.effect]
              const value = field.key in draft ? draft[field.key]! : field.value
              return <tr key={field.key}>
                <td><label htmlFor={'ps-' + field.key}>{field.label}</label></td>
                <td>{field.kind === 'ro' ? <Control field={field} value={null} onChange={() => undefined} /> : <Control field={field} value={value} onChange={next => setDraft(current => ({ ...current, [field.key]: next }))} />}
                  {field.help && <small className="block text-muted">{field.help}</small>}</td>
                <td><Status tone={tone}>{label}</Status></td>
              </tr>
            })}
          </Fragment>)}
        </tbody>
      </table>
    </div>}
    {view.data && sections.length > 0 && <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-3 border-t border-[var(--line)] bg-[var(--panel,#fff)] px-4 py-3" role="group" aria-label="Save settings">
      <span className="mr-auto text-muted">{changed ? `${changed} unsaved change${changed === 1 ? '' : 's'}` : 'No unsaved changes'}</span>
      <Button disabled={!changed || save.isPending} onClick={() => setDraft({})}>Cancel</Button>
      <Button variant="primary" disabled={!changed || save.isPending} onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : 'Save settings'}</Button>
    </div>}
  </div>
}
