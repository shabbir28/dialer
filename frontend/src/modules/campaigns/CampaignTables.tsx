import { useMemo, useState } from 'react'
import { usePaging } from '../../usePaging'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { Button, EmptyState } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import type { CampaignRow } from '../configuration-review/CampaignWorkspace'
import catalog from '../../../../backend/resources/campaign-vicidial-tables.json'

type Column = { key: string; label: string; type: 'code' | 'text' | 'choice' | 'number' | 'status'; options?: string[]; max?: number; min?: number; pattern?: string; required?: boolean; default?: string; hint?: string }
type Table = { key: string; label: string; title: string; unique: string; max_rows: number; columns: Column[]; hidden?: boolean }
type TableRow = Record<string, string | null>
export const tables = (catalog as { tables: Table[] }).tables.filter((t) => !t.hidden)
const systemStatuses = (catalog as { system_statuses: { status: string; status_name: string }[] }).system_statuses

const tablesOf = (row: CampaignRow) => ((row.configuration.options as Record<string, unknown>).vicidial_tables ?? {}) as Record<string, TableRow[]>
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'
const blank = (table: Table): TableRow => Object.fromEntries(table.columns.map((c) => [c.key, c.default ?? (c.type === 'choice' ? (c.options?.[0] ?? '') : '')]))

/** One line per campaign, like VICIdial's sub-screen listings. The Presets listing shows campaigns only: a campaign's presets belong to all its user groups. */
export function TableListing({ table, rows, onModify }: { table: Table; rows: CampaignRow[]; onModify: (id: number) => void }) {
  const shown = table.key === 'presets' ? rows.filter((r) => !r.parent_id) : rows
  const paged = usePaging(shown, 10, 'campaigns')
  return (
    <div className="vc-card">
      <div className="vc-card-head"><h2>{table.label} listings</h2></div>
      {shown.length === 0 ? <EmptyState title="No campaigns yet" /> : (
        <div className="vc-scroll">
          <table className="vc-table">
            <thead><tr><th>Campaign</th><th>{table.label}</th><th aria-label="Actions" /></tr></thead>
            <tbody>
              {paged.rows.map((r) => {
                const entries = tablesOf(r)[table.key] ?? []
                return (
                  <tr key={r.id}>
                    <td className="vc-name">{r.parent_id ? '↳ ' : ''}<b>{r.name}</b><small>{r.code}</small></td>
                    <td className="vc-statuses">{entries.length ? entries.map((e) => e[table.unique]).join(' ') : 'NONE'}</td>
                    <td><button type="button" className="vc-link" onClick={() => onModify(r.id)}>Modify {table.label.toLowerCase()}</button></td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      {paged.pager}
    </div>
  )
}

function Cell({ column, value, onChange, statuses, disabled }: { column: Column; value: string; onChange: (v: string) => void; statuses: { status: string; status_name: string }[]; disabled: boolean }) {
  if (column.type === 'choice' || column.type === 'status') {
    const options = column.type === 'status' ? statuses.map((s) => ({ value: s.status, label: s.status + ' - ' + s.status_name })) : (column.options ?? []).map((o) => ({ value: o, label: o }))
    return (
      <select aria-label={column.label} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
        {column.type === 'status' && <option value="">Choose…</option>}
        {value && !options.some((o) => o.value === value) && <option value={value}>{value}</option>}
        {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
      </select>
    )
  }
  if (column.key === 'list_mix_container') return <textarea aria-label={column.label} rows={2} value={value} disabled={disabled} maxLength={column.max} onChange={(e) => onChange(e.target.value)} />
  return <input aria-label={column.label} placeholder={column.hint} title={column.hint} value={value} disabled={disabled} maxLength={column.max} inputMode={column.type === 'number' ? 'numeric' : undefined} onChange={(e) => onChange(e.target.value)} />
}

/** The rows of one sub-screen for one campaign: edit, delete and add, then save them all at once. */
export function TableEditor({ base, table, row, canEdit }: { base: string; table: Table; row: CampaignRow; canEdit: boolean }) {
  const cache = useQueryClient()
  const { notify } = useWorkspace()
  const saved = useMemo(() => (tablesOf(row)[table.key] ?? []).map((r) => Object.fromEntries(table.columns.map((c) => [c.key, r[c.key] ?? '']))) as Record<string, string>[], [row, table])
  const [items, setItems] = useState(saved)
  const [draft, setDraft] = useState(() => blank(table) as Record<string, string>)
  const [problem, setProblem] = useState('')
  const own = (tablesOf(row).statuses ?? []).map((s) => ({ status: String(s.status ?? ''), status_name: String(s.status_name ?? '') }))
  const statuses = [...systemStatuses, ...own.filter((s) => s.status && !systemStatuses.some((x) => x.status === s.status))]
  const dirty = JSON.stringify(items) !== JSON.stringify(saved)
  const save = useMutation({
    mutationFn: () => {
      const options = row.configuration.options as Record<string, unknown>
      const current = (options.vicidial_tables ?? {}) as Record<string, unknown>
      return apiRequest(base + '/' + row.id, { method: 'PATCH', body: JSON.stringify({ expected_revision: row.configuration.revision,
        options: { ...options, vicidial_tables: { ...current, [table.key]: items } } }) })
    },
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['registry', base] }); notify(table.label + ' saved') },
  })
  const set = (index: number, key: string, value: string) => setItems((list) => list.map((item, i) => (i === index ? { ...item, [key]: value } : item)))
  const add = () => {
    const missing = table.columns.find((c) => c.required && !String(draft[c.key] ?? '').trim())
    if (missing) return setProblem(missing.label + ' is required.')
    const key = String(draft[table.unique] ?? '').trim().toUpperCase()
    if (items.some((i) => String(i[table.unique] ?? '').toUpperCase() === key)) return setProblem('This ' + table.columns.find((c) => c.key === table.unique)?.label.toLowerCase() + ' is already in the list.')
    if (items.length >= table.max_rows) return setProblem('This list is full.')
    setItems((list) => [...list, Object.fromEntries(Object.entries(draft).map(([k, v]) => [k, String(v ?? '').trim()]))])
    setDraft(blank(table) as Record<string, string>)
    setProblem('')
  }

  return (
    <div className="vc-modify">
      <div className="vc-card">
        <div className="vc-card-head"><h2>{table.title}: <b>{row.code}</b> <span className="vc-sub">· {row.name}</span></h2></div>
        {items.length === 0 ? <p className="vc-muted">Nothing here yet.</p> : (
          <div className="vc-scroll">
            <table className="vc-table vc-edit">
              <thead><tr>{table.columns.map((c) => <th key={c.key}>{c.label}</th>)}{canEdit && <th aria-label="Delete" />}</tr></thead>
              <tbody>
                {items.map((item, index) => (
                  <tr key={index}>
                    {table.columns.map((c) => (
                      <td key={c.key}>{c.key === table.unique && c.type !== 'choice' && c.type !== 'status'
                        ? <span className="vc-code">{item[c.key]}</span>
                        : <Cell column={c} value={item[c.key] ?? ''} statuses={statuses} disabled={!canEdit} onChange={(v) => set(index, c.key, v)} />}</td>
                    ))}
                    {canEdit && <td><button type="button" className="vc-icon" aria-label={'Delete ' + item[table.unique]} onClick={() => setItems((list) => list.filter((_, i) => i !== index))}><Trash2 size={14} /></button></td>}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
      {canEdit && (
        <div className="vc-card">
          <div className="vc-card-head"><h2>Add new</h2></div>
          <div className="vc-grid">
            {table.columns.map((c) => (
              <label key={c.key} className="vc-row"><span className="vc-label">{c.label}</span>
                <Cell column={c} value={draft[c.key] ?? ''} statuses={statuses} disabled={false} onChange={(v) => setDraft((d) => ({ ...d, [c.key]: v }))} /></label>
            ))}
          </div>
          {problem && <p className="vc-error" role="alert">{problem}</p>}
          <div className="vc-actions vc-pad"><Button type="button" onClick={add}>Add to list</Button></div>
        </div>
      )}
      {canEdit && (
        <div className="vc-savebar">
          {save.isError && <span className="vc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this campaign. Reload and try again.' : errorText(save.error)}</span>}
          <Button type="button" variant="primary" disabled={!dirty || save.isPending} onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : 'Submit'}</Button>
        </div>
      )}
    </div>
  )
}
