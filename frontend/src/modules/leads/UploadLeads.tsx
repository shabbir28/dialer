import { useMemo, useRef, useState, type DragEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, FileSpreadsheet, ListChecks, UploadCloud, X } from 'lucide-react'
import { Button, EmptyState } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { TARGETS, guessTarget, mapRows, partsOf, readSheetFile, sendParts, uniqueByPhone, type ParsedSheet, type Target } from './bulk-load'
import './upload-leads.css'

interface ListRow { id: number; name: string; summary?: { leads: number; archived: boolean; campaign: string | null; dial_order?: 'top' | 'random' } }
interface BulkResult { accepted: number; duplicates: number; quarantined_total: number }
interface Totals { accepted: number; duplicates: number; rejected: number }

/**
 * Add A New Lead: leads come in from a file into a list made on Add A New List. Pick the list by its ID (its name shows
 * beside it), choose a .csv or .xlsx file, check which column is which, upload. The server skips repeats and refuses
 * suppressed numbers; the rows go up in parts.
 */
export function UploadLeads({ onOpenList, onNewList }: { onOpenList?: (id: number) => void; onNewList?: () => void }) {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const canAdd = !!session?.permissions.includes('leads.manage') && ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const lists = useQuery({ queryKey: ['register', base, 'directory'], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<ListRow>(base + '?include_archived=1', signal) })
  const open = (lists.data ?? []).filter((l) => !l.summary?.archived).sort((a, b) => b.id - a.id)
  const [listId, setListId] = useState('')
  const list = open.find((l) => String(l.id) === listId)
  const [sheet, setSheet] = useState<ParsedSheet | null>(null)
  const [fileName, setFileName] = useState('')
  const [targets, setTargets] = useState<Target[]>([])
  const [dragging, setDragging] = useState(false)
  const [skipRepeats, setSkipRepeats] = useState(true)
  const [order, setOrder] = useState<'keep' | 'top' | 'random'>('keep')
  const [confirmed, setConfirmed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null)
  const [error, setError] = useState('')
  const [totals, setTotals] = useState<Totals | null>(null)
  const picker = useRef<HTMLInputElement>(null)
  const mapped = useMemo(() => (sheet ? mapRows(sheet, targets) : []), [sheet, targets])
  const hasPhone = targets.includes('phone_number')
  const ready = !!list && mapped.length > 0 && hasPhone && confirmed && !busy

  if (!orgId) return <EmptyState title="Select an organization" />

  async function choose(file: File | undefined) {
    if (!file) return
    setError(''); setTotals(null)
    try {
      const parsed = await readSheetFile(file)
      setSheet(parsed); setFileName(file.name)
      let seen = false   // only one column is the phone number; later guesses become the other phone
      setTargets(parsed.header.map(guessTarget).map((t) => (t === 'phone_number' ? (seen ? 'alt_phone' : ((seen = true), t)) : t)))
    } catch (cause) {
      setSheet(null); setFileName('')
      setError(cause instanceof Error ? cause.message : 'The file could not be read.')
    }
  }
  const drop = (event: DragEvent) => { event.preventDefault(); setDragging(false); if (canAdd && !busy) void choose(event.dataTransfer.files?.[0]) }
  const retarget = (index: number, value: Target) =>
    setTargets((current) => current.map((t, i) => (i === index ? value : value === 'phone_number' && t === 'phone_number' ? 'ignore' : t)))
  const reset = () => { setSheet(null); setFileName(''); setTargets([]); setConfirmed(false); setTotals(null); setError(''); if (picker.current) picker.current.value = '' }

  async function upload() {
    if (!ready || !list) return
    setBusy(true); setError('')
    const sum: Totals = { accepted: 0, duplicates: 0, rejected: 0 }
    try {
      // Repeats inside the file are dropped here when they would be skipped anyway; the rest goes up three parts at a time.
      const rows = skipRepeats ? uniqueByPhone(mapped) : mapped
      sum.duplicates = mapped.length - rows.length
      let done = 0
      setProgress({ done: 0, total: rows.length })
      await sendParts(partsOf(rows), (part) => apiRequest<BulkResult>(base + '/' + list.id + '/bulk-imports', { method: 'POST',
        body: JSON.stringify({ mode: 'apply', provenance: 'authorized-import', allow_duplicates: !skipRepeats, rows: part }) }).then((r) => r.data),
      (count, data) => {
        sum.accepted += data.accepted; sum.duplicates += data.duplicates; sum.rejected += data.quarantined_total
        done += count; setProgress({ done, total: rows.length })
      })
      if (order !== 'keep') await apiRequest(base + '/' + list.id + '/dial-order', { method: 'PUT', body: JSON.stringify({ order }) })
      setTotals(sum)
      await cache.invalidateQueries({ queryKey: ['register'] })
    } catch (cause) {
      // Parts already sent stay loaded; sending the same file again skips them.
      setError((cause instanceof ApiError ? (Object.values(cause.fields)[0] ?? cause.message) : 'The upload stopped.')
        + (sum.accepted ? ' ' + sum.accepted.toLocaleString() + ' leads were already loaded; uploading the file again skips them.' : ''))
    } finally { setBusy(false); setProgress(null) }
  }

  return (
    <div className="ul">
      <header className="ul-head">
        <div><h1>Add a new lead</h1><p>Load leads from a file into a list. Make the list first on Add A New List.</p></div>
      </header>

      {totals && list ? (
        <section className="ul-card ul-done" aria-live="polite">
          <span className="ul-done-icon" aria-hidden="true"><CheckCircle2 /></span>
          <div>
            <h2>{totals.accepted.toLocaleString()} {totals.accepted === 1 ? 'lead' : 'leads'} added to #{list.id} {list.name}</h2>
            <p className="ul-chips">
              <span className="ok">{totals.accepted.toLocaleString()} added</span>
              <span>{totals.duplicates.toLocaleString()} {totals.duplicates === 1 ? 'repeat' : 'repeats'} skipped</span>
              <span className={totals.rejected ? 'bad' : ''}>{totals.rejected.toLocaleString()} rejected</span>
            </p>
            <p className="ul-muted">Rejected rows had no valid phone number or are suppressed. Switch the list on in Show Lists to start dialing it.</p>
          </div>
          <div className="ul-done-actions">
            {onOpenList && <Button onClick={() => onOpenList(list.id)}>Open list</Button>}
            <Button variant="primary" onClick={reset}>Load another file</Button>
          </div>
        </section>
      ) : (
        <form className="ul-card" onSubmit={(e) => { e.preventDefault(); void upload() }}>
          {/* 1. The list */}
          <div className="ul-step">
            <span className="ul-num">1</span>
            <div className="ul-row">
              <label className="ul-field ul-id"><span>List ID</span>
                <select value={listId} onChange={(e) => setListId(e.target.value)} disabled={!canAdd || busy || lists.isPending}>
                  <option value="">{lists.isPending ? 'Loading…' : open.length ? 'Choose' : 'No lists'}</option>
                  {open.map((l) => <option key={l.id} value={l.id}>{l.id}</option>)}
                </select></label>
              <label className="ul-field ul-name"><span>List name</span>
                <select value={listId} onChange={(e) => setListId(e.target.value)} disabled={!canAdd || busy || lists.isPending} aria-label="List name">
                  <option value="">{open.length ? 'Choose a list' : 'Make a list on Add A New List'}</option>
                  {open.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
                </select></label>
              {list && <div className="ul-listinfo"><ListChecks aria-hidden="true" />
                <span><b>{(list.summary?.leads ?? 0).toLocaleString()}</b> {list.summary?.leads === 1 ? 'lead' : 'leads'} now</span>
                <span>{list.summary?.campaign ?? 'No campaign'}</span></div>}
              {!open.length && !lists.isPending && onNewList && <Button type="button" onClick={onNewList}>Add a new list</Button>}
            </div>
          </div>

          {/* 2. The file */}
          <div className="ul-step">
            <span className="ul-num">2</span>
            <div className="ul-grow">
              {!sheet ? (
                <label className={'ul-drop' + (dragging ? ' is-over' : '') + (!canAdd || !list ? ' is-off' : '')}
                  onDragOver={(e) => { e.preventDefault(); if (list) setDragging(true) }} onDragLeave={() => setDragging(false)} onDrop={drop}>
                  <UploadCloud aria-hidden="true" />
                  <span><b>{list ? 'Choose a file' : 'Choose the list first'}</b>{list && ' or drag it here'}</span>
                  <small>.csv or .xlsx, up to 100 MB · first row holds the column names</small>
                  <input ref={picker} type="file" accept=".csv,.xlsx,.txt,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    disabled={!canAdd || !list || busy} onChange={(e) => void choose(e.target.files?.[0])} />
                </label>
              ) : (
                <div className="ul-file">
                  <div className="ul-file-head">
                    <FileSpreadsheet aria-hidden="true" />
                    <span><b>{fileName}</b><small>{sheet.rows.length.toLocaleString()} rows · {sheet.header.length} columns</small></span>
                    <button type="button" className="ul-x" onClick={reset} disabled={busy} aria-label="Choose another file"><X aria-hidden="true" /></button>
                  </div>
                  <table className="ul-map">
                    <thead><tr><th>Column in the file</th><th>First row</th><th>Goes into</th></tr></thead>
                    <tbody>
                      {sheet.header.map((header, index) => (
                        <tr key={index} className={targets[index] === 'ignore' ? 'is-off' : targets[index] === 'phone_number' ? 'is-phone' : undefined}>
                          <td><b>{header || 'Column ' + (index + 1)}</b></td>
                          <td className="ul-sample">{sheet.rows[0]?.[index] || '—'}</td>
                          <td><select aria-label={'Field for ' + header} value={targets[index]} disabled={busy} onChange={(e) => retarget(index, e.target.value as Target)}>
                            {TARGETS.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
                          </select></td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  {!hasPhone && <p className="ul-err">Set one column to Phone number.</p>}
                </div>
              )}
            </div>
          </div>

          {/* 3. Options and upload */}
          <div className="ul-step">
            <span className="ul-num">3</span>
            <div className="ul-grow ul-options">
              <label className="ul-field"><span>Dial order</span>
                <select value={order} onChange={(e) => setOrder(e.target.value as 'keep' | 'top' | 'random')} disabled={!canAdd || busy}>
                  <option value="keep">Keep the list's order{list?.summary?.dial_order ? ' (' + (list.summary.dial_order === 'random' ? 'random' : 'in order') + ')' : ''}</option>
                  <option value="top">In order, as in the file</option>
                  <option value="random">Random</option>
                </select></label>
              <label className="ul-check"><input type="checkbox" checked={skipRepeats} onChange={(e) => setSkipRepeats(e.target.checked)} disabled={!canAdd || busy} />
                Skip numbers that are already a lead</label>
              <label className="ul-check"><input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} disabled={!canAdd || busy} />
                These numbers come from an authorised source</label>
            </div>
          </div>

          {error && <p className="ul-err ul-err-box" role="alert">{error}</p>}
          {progress && <div className="ul-progress" role="status" aria-label="Uploading">
            <i style={{ width: Math.round(progress.done / Math.max(1, progress.total) * 100) + '%' }} />
            <span>Uploading {progress.done.toLocaleString()} of {progress.total.toLocaleString()}…</span></div>}
          {!canAdd && <p className="ul-muted">You can see the lists but not load leads. Ask a manager.</p>}
          {canAdd && <footer className="ul-foot">
            <span className="ul-muted">{!list ? 'Choose a list.' : !sheet ? 'Choose a file.' : !hasPhone ? 'Set the phone column.' : !confirmed ? 'Confirm the source.' : mapped.length.toLocaleString() + ' leads ready for ' + list.name + '.'}</span>
            <Button type="submit" variant="primary" disabled={!ready}><UploadCloud size={14} aria-hidden="true" />{busy ? 'Uploading…' : 'Upload ' + (mapped.length ? mapped.length.toLocaleString() + ' ' : '') + 'leads'}</Button>
          </footer>}
        </form>
      )}
    </div>
  )
}
