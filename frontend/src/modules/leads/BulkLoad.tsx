import { useMemo, useState } from 'react'
import { Button, ErrorState, Field, Modal } from '../../ui'
import { apiRequest } from '../../workspace-api'
import './bulk-load.css'
import { TARGETS, guessTarget, mapRows, parsePasted, partsOf, readSheetFile, sendParts, uniqueByPhone, type ParsedSheet, type Target } from './bulk-load'

interface Totals { accepted: number; duplicates: number; quarantined: number }
interface BulkResult { accepted: number; duplicates: number; quarantined_total: number }

/**
 * Loads phone numbers into a lead list: pasted in bulk, or read from a CSV/XLSX file whose columns are matched to
 * fields. The server removes repeats and suppressed numbers; this screen only prepares the rows and sends them in parts.
 */
export function BulkLoad({ kind, base, lists, initialList, onClose, onDone }: {
  kind: 'paste' | 'file'; base: string; lists: { id: number; name: string }[]; initialList?: number
  onClose: () => void; onDone: (totals: Totals) => void
}) {
  const [destination, setDestination] = useState(initialList ? String(initialList) : '')
  const [name, setName] = useState('')
  const [text, setText] = useState('')
  const [sheet, setSheet] = useState<ParsedSheet | null>(null)
  const [targets, setTargets] = useState<Target[]>([])
  const [duplicates, setDuplicates] = useState(false)
  // How the auto dialer works through this list. Asked at upload; an existing list keeps its order unless a choice is made.
  const [order, setOrder] = useState<'keep' | 'top' | 'random'>(initialList ? 'keep' : 'top')
  const [confirmed, setConfirmed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState('')
  const [error, setError] = useState('')
  const [totals, setTotals] = useState<Totals | null>(null)

  const pasted = useMemo(() => parsePasted(text), [text])
  const mapped = useMemo(() => (sheet ? mapRows(sheet, targets) : []), [sheet, targets])
  const hasPhone = targets.includes('phone_number')
  const rowCount = kind === 'paste' ? (duplicates ? pasted.all.length : pasted.unique.length) : mapped.length
  const ready = destination !== '' && rowCount > 0 && confirmed && (destination !== 'new' || name.trim() !== '') && (kind === 'paste' || hasPhone)

  async function choose(file: File | undefined) {
    if (!file) return
    setError('')
    try {
      const parsed = await readSheetFile(file)
      setSheet(parsed)
      const guessed = parsed.header.map(guessTarget)
      // Only one column may be the phone number; later guesses become the alternate phone.
      let seen = false
      setTargets(guessed.map(t => (t === 'phone_number' ? (seen ? 'alt_phone' : ((seen = true), t)) : t)))
    } catch (cause) {
      setSheet(null)
      setError(cause instanceof Error ? cause.message : 'Could not read the file.')
    }
  }
  function retarget(index: number, value: Target) {
    setTargets(current => current.map((t, i) => (i === index ? value : value === 'phone_number' && t === 'phone_number' ? 'ignore' : t)))
  }

  async function run() {
    setBusy(true); setError('')
    const sum: Totals = { accepted: 0, duplicates: 0, quarantined: 0 }
    try {
      let list = destination
      if (list === 'new') {
        setProgress('Creating the list…')
        const created = await apiRequest<{ id: number }>(base, { method: 'POST', body: JSON.stringify({ name: name.trim(), fields: [] }) })
        list = String(created.data.id)
      }
      const all = kind === 'paste' ? (duplicates ? pasted.all : pasted.unique).map(phone_number => ({ phone_number })) : mapped
      // Repeats are dropped here when they would be skipped anyway; the parts go up three at a time.
      const rows = duplicates ? all : uniqueByPhone(all)
      sum.duplicates = all.length - rows.length
      let done = 0
      setProgress('Loading 0 of ' + rows.length.toLocaleString() + '…')
      await sendParts(partsOf(rows), part => apiRequest<BulkResult>(base + '/' + list + '/bulk-imports', { method: 'POST',
        body: JSON.stringify({ mode: 'apply', provenance: 'authorized-import', allow_duplicates: duplicates, rows: part }) }).then(r => r.data),
      (count, data) => {
        sum.accepted += data.accepted; sum.duplicates += data.duplicates; sum.quarantined += data.quarantined_total
        done += count; setProgress('Loading ' + done.toLocaleString() + ' of ' + rows.length.toLocaleString() + '…')
      })
      if (order !== 'keep' || destination === 'new') {
        await apiRequest(base + '/' + list + '/dial-order', { method: 'PUT', body: JSON.stringify({ order: order === 'keep' ? 'top' : order }) })
      }
      setTotals(sum)
      onDone(sum)
    } catch (cause) {
      // Parts already loaded stay loaded; say so, so the same file can be sent again safely (repeats are skipped).
      setError((cause instanceof Error ? cause.message : 'Could not load the numbers.') + (sum.accepted ? ' ' + sum.accepted.toLocaleString() + ' numbers were already loaded; sending the file again skips them.' : ''))
    } finally { setBusy(false); setProgress('') }
  }

  return <Modal title={kind === 'paste' ? 'Paste bulk phone numbers' : 'Import leads from a file'} onClose={() => { if (!busy) onClose() }}>
    {totals ? <div className="grid gap-3">
      <p role="status">{totals.accepted.toLocaleString()} numbers loaded · {totals.duplicates.toLocaleString()} repeats skipped · {totals.quarantined.toLocaleString()} rejected (invalid or suppressed).</p>
      <p className="list-note">Switch the list on in the Dialing column and agents will start receiving these numbers.</p>
      <div className="actions"><Button variant="primary" onClick={onClose}>Close</Button></div>
    </div> : <form className="bl-form" onSubmit={event => { event.preventDefault(); if (ready && !busy) void run() }}>
      <Field label="Lead list">
        <select value={destination} disabled={busy} onChange={event => { setDestination(event.target.value); setOrder(event.target.value === 'new' || event.target.value === '' ? 'top' : 'keep') }}>
          <option value="" disabled>Choose a list…</option>
          {lists.map(list => <option key={list.id} value={list.id}>{list.name}</option>)}
          <option value="new">New list…</option>
        </select>
      </Field>
      {destination === 'new' && <Field label="New list name"><input value={name} maxLength={100} disabled={busy} onChange={event => setName(event.target.value)} /></Field>}
      {kind === 'paste' ? <div className="bl-paste">
        <label htmlFor="bl-numbers"><span>Phone numbers</span><small>One per line, or separated by commas or spaces</small></label>
        <textarea id="bl-numbers" rows={8} disabled={busy} value={text} onChange={event => setText(event.target.value)} spellCheck={false}
          placeholder={'+18175550144\n8175550145\n(214) 555-0199'} />
        <div className="bl-counts" aria-live="polite">
          <span><b>{pasted.total.toLocaleString()}</b> pasted</span>
          <span className="good"><b>{pasted.unique.length.toLocaleString()}</b> unique</span>
          <span className={pasted.all.length - pasted.unique.length ? 'warn' : ''}><b>{(pasted.all.length - pasted.unique.length).toLocaleString()}</b> repeated</span>
          <span className={pasted.invalid ? 'bad' : ''}><b>{pasted.invalid.toLocaleString()}</b> not a number</span>
        </div>
      </div> : <>
        <Field label="File (.csv or .xlsx, first row is the header)">
          <input type="file" disabled={busy} accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" onChange={event => void choose(event.target.files?.[0])} />
        </Field>
        {sheet && <>
          <p className="list-note">{sheet.rows.length.toLocaleString()} rows found. Match each column to a field:</p>
          <div className="grid gap-2" style={{ maxHeight: 260, overflow: 'auto' }}>
            {sheet.header.map((header, index) => <div key={index} style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 8, alignItems: 'center' }}>
              <span title={sheet.rows[0]?.[index]}><strong>{header}</strong><br /><small className="text-muted">{sheet.rows[0]?.[index] || '—'}</small></span>
              <select aria-label={'Field for ' + header} value={targets[index]} disabled={busy} onChange={event => retarget(index, event.target.value as Target)}>
                {TARGETS.map(target => <option key={target.value} value={target.value}>{target.label}</option>)}
              </select>
            </div>)}
          </div>
          {!hasPhone && <ErrorState message="Match one column to Phone number." />}
        </>}
      </>}
      <Field label="How should the numbers be dialed?">
        <select value={order} disabled={busy} onChange={event => setOrder(event.target.value as 'keep' | 'top' | 'random')}>
          {destination !== 'new' && destination !== '' && <option value="keep">Keep this list's current order</option>}
          <option value="top">Top to bottom, in the order uploaded</option>
          <option value="random">Random order</option>
        </select>
      </Field>
      <label className="bl-check"><input type="checkbox" checked={duplicates} disabled={busy} onChange={event => setDuplicates(event.target.checked)} />
        <span><b>Keep duplicate leads</b><small>Load every number, repeats included. Off: repeats and numbers already in any list are skipped.</small></span></label>
      <label className="bl-check"><input type="checkbox" checked={confirmed} disabled={busy} onChange={event => setConfirmed(event.target.checked)} />
        <span><b>These numbers come from an authorised source</b><small>Required. Suppressed and Do Not Call numbers are always refused.</small></span></label>
      {error && <ErrorState message={error} />}
      {progress && <p role="status">{progress}</p>}
      <div className="actions bl-actions">
        <Button disabled={busy} onClick={onClose}>Cancel</Button>
        <Button type="submit" variant="primary" disabled={!ready || busy}>{busy ? 'Loading…' : 'Save ' + rowCount.toLocaleString() + ' numbers'}</Button>
      </div>
    </form>}
  </Modal>
}
