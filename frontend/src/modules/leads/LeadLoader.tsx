import { useMemo, useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, EmptyState, PageHeader } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { CHUNK, guessTarget, mapRows, normalisePhone, readSheetFile, type ParsedSheet, type Target } from './bulk-load'
import './lead-loader.css'

/** VICIdial's standard file format: the columns in this order (used when the file has no header row). */
const STANDARD: Target[] = ['vendor_lead_code', 'source_id', 'ignore', 'phone_code', 'phone_number', 'title', 'first_name', 'middle_initial', 'last_name', 'address', 'address2', 'address3',
  'city', 'state', 'province', 'zip', 'country_code', 'ignore', 'date_of_birth', 'alt_phone', 'email', 'ignore', 'comments', 'rank', 'owner']
interface ListRow { id: number; archived_at?: string | null }
interface BulkResult { accepted: number; duplicates: number; quarantined_total: number; quarantined: { reason: string }[] }
const REASON_LABEL: Record<string, string> = { invalid_phone: 'bad phone number', suppressed: 'suppressed', invalid_area_code: 'invalid area code' }

/**
 * Add Lead: a name and a .csv/.xlsx file. The file goes into a new list with that name. A file with a header row is matched by its
 * column names; a file without one is read as VICIdial's standard format. Numbers on the DNC list or suppressed are never loaded.
 */
export function LeadLoader() {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const canEdit = !!session?.permissions.includes('leads.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const [sheet, setSheet] = useState<ParsedSheet | null>(null)
  const [fileName, setFileName] = useState('')
  const [name, setName] = useState('')
  const [campaignId, setCampaignId] = useState('')
  const [listId, setListId] = useState<number | null>(null)   // the list that was just created
  const [idText, setIdText] = useState('')
  const [idEdited, setIdEdited] = useState(false)
  const base0 = '/api/v1/organizations/' + orgId + '/lead-lists'
  const existing = useQuery({ queryKey: ['loader-list-ids', orgId], enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<ListRow>(base0 + '?include_archived=1', signal) })
  // List IDs run on from 1001: the next one after the highest in use (the server has the last word).
  const nextId = Math.max(1000, ...(existing.data ?? []).map((l) => l.id)) + 1
  const idValue = idEdited ? idText : String(nextId)
  const canPickCampaign = !!session?.permissions.includes('campaigns.read')
  const campaigns = useQuery({ queryKey: ['loader-campaigns', orgId], enabled: !!orgId && canPickCampaign,
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string; parent_id?: number | null; archived_at?: string | null }>('/api/v1/organizations/' + orgId + '/campaigns', signal) })
  const liveCampaigns = (campaigns.data ?? []).filter((c) => !c.archived_at).sort((a, b) => a.name.localeCompare(b.name))
  const [dupcheck, setDupcheck] = useState<'none' | 'list' | 'system'>('system')
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState('')
  const [error, setError] = useState('')
  const [done, setDone] = useState<{ accepted: number; duplicates: number; rejected: number; reasons: Record<string, number> } | null>(null)

  // A header row is recognised when one of its cells names the phone number; otherwise the first row is data in the standard layout.
  const guessed = useMemo<Target[]>(() => {
    if (!sheet) return []
    let seen = false
    return sheet.header.map(guessTarget).map((t) => (t === 'phone_number' ? (seen ? 'alt_phone' : ((seen = true), t)) : t))
  }, [sheet])
  const hasHeader = guessed.includes('phone_number')
  const targets = hasHeader ? guessed : STANDARD.slice(0, sheet?.header.length ?? 0)
  const allRows = useMemo(() => {
    if (!sheet) return [] as string[][]
    return hasHeader ? sheet.rows : normalisePhone(sheet.header[4] ?? '') !== null ? [sheet.header, ...sheet.rows] : sheet.rows
  }, [sheet, hasHeader])
  const mapped = useMemo(() => (sheet ? mapRows({ header: sheet.header, rows: allRows }, targets) : []), [sheet, allRows, targets])
  const ready = !!sheet && targets.includes('phone_number') && mapped.length > 0 && !busy

  async function choose(file: File | undefined) {
    if (!file) return
    setError(''); setDone(null)
    try {
      setSheet(await readSheetFile(file)); setFileName(file.name)
    } catch (cause) { setSheet(null); setError(cause instanceof Error ? cause.message : 'Could not read the file.') }
  }

  async function load(event: FormEvent) {
    event.preventDefault()
    if (!ready) return
    setBusy(true); setError('')
    const sum = { accepted: 0, duplicates: 0, rejected: 0, reasons: {} as Record<string, number> }
    try {
      const listName = (name.trim() || fileName.replace(/\.[^.]+$/, '') || 'New list').slice(0, 120)
      const wanted = Number(idValue)
      if (!Number.isInteger(wanted) || wanted < 1001) throw new Error('List ID must be a whole number from 1001.')
      let created: ListRow | null = null
      // An ID the person typed must be free; one we suggested moves on to the next free ID if another list took it meanwhile.
      for (let attempt = 0; created === null; attempt++) {
        try {
          created = (await apiRequest<ListRow>(base, { method: 'POST', body: JSON.stringify({ name: listName, list_id: wanted + attempt }) })).data
        } catch (cause) {
          const clash = cause instanceof ApiError && cause.status === 422 && 'list_id' in cause.fields
          if (!clash) throw cause
          if (idEdited) throw new Error('List ID ' + wanted + ' is already used by another list.')
          if (attempt >= 20) throw cause
        }
      }
      setListId(created.id)
      if (campaignId) await apiRequest(base + '/' + created.id + '/campaign', { method: 'PUT', body: JSON.stringify({ campaign_id: Number(campaignId) }) })
      for (let from = 0; from < mapped.length; from += CHUNK) {
        setProgress('Loading ' + Math.min(from + CHUNK, mapped.length).toLocaleString() + ' of ' + mapped.length.toLocaleString() + '…')
        const { data } = await apiRequest<BulkResult>(base + '/' + created.id + '/bulk-imports', { method: 'POST', body: JSON.stringify({
          mode: 'apply', provenance: 'authorized-import', dupcheck, usacan_check: 'none', state_conversion: false, phone_length: null, phone_code: null,
          rows: mapped.slice(from, from + CHUNK) }) })
        sum.accepted += data.accepted; sum.duplicates += data.duplicates; sum.rejected += data.quarantined_total
        for (const q of data.quarantined) sum.reasons[q.reason] = (sum.reasons[q.reason] ?? 0) + 1
      }
      setDone(sum)
      await cache.invalidateQueries({ queryKey: ['register'] }); await cache.invalidateQueries({ queryKey: ['loader-list-ids'] })
    } catch (cause) {
      setError((cause instanceof Error ? cause.message : 'Could not load the leads.') + (sum.accepted ? ' ' + sum.accepted.toLocaleString() + ' leads were already loaded.' : ''))
    } finally { setBusy(false); setProgress('') }
  }

  if (!orgId) return <EmptyState title="Select an organization" />
  return (
    <div className="ll">
      <PageHeader title="Load new leads" description="Load a .csv or .xlsx file into a new list. Numbers on the DNC list or suppressed are never loaded." />
      <div className="ll-card">
        {done ? (
          <>
            <h2>Leads added{listId !== null && ' to list ' + listId}</h2>
            <div className="ll-stats" role="status">
              <div><b>{done.accepted.toLocaleString()}</b><span>added</span></div>
              <div><b>{done.duplicates.toLocaleString()}</b><span>duplicates skipped</span></div>
              <div><b>{done.rejected.toLocaleString()}</b><span>rejected</span></div>
            </div>
            {Object.keys(done.reasons).length > 0 && <p className="ll-hint">Rejected: {Object.entries(done.reasons).map(([k, n]) => n + ' ' + (REASON_LABEL[k] ?? k)).join(', ')}.</p>}
            <div className="ll-actions"><Button onClick={() => { setDone(null); setSheet(null); setFileName(''); setName(''); setListId(null); setIdEdited(false); setIdText('') }}>Add another file</Button></div>
          </>
        ) : (
          <form onSubmit={(e) => void load(e)}>
            <div className="panel-body">
              <label className="ll-drop">
                <b>{fileName || 'Choose a .csv or .xlsx file'}</b>
                <span>{fileName ? 'Click to pick a different file' : 'Columns are matched by their headings, or read as the standard VICIdial layout'}</span>
                <input type="file" accept=".csv,.xlsx,.txt" disabled={!canEdit || busy} onChange={(e) => void choose(e.target.files?.[0])} />
              </label>
              <div className="grid-2">
                <label className="ll-field"><span>List ID</span>
                  <input type="number" min={1001} step={1} inputMode="numeric" value={idValue} disabled={!canEdit || busy}
                    onChange={(e) => { setIdText(e.target.value); setIdEdited(true) }} /></label>
                <label className="ll-field"><span>List name</span>
                  <input value={name} maxLength={120} placeholder={fileName ? fileName.replace(/\.[^.]+$/, '') : 'e.g. December leads'} onChange={(e) => setName(e.target.value)} disabled={!canEdit || busy} /></label>
                {canPickCampaign && <label className="ll-field"><span>Campaign</span>
                  <select value={campaignId} onChange={(e) => setCampaignId(e.target.value)} disabled={!canEdit || busy}>
                    <option value="">No campaign</option>
                    {liveCampaigns.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select></label>}
                <label className="ll-field"><span>Duplicate check</span>
                  <select value={dupcheck} onChange={(e) => setDupcheck(e.target.value as typeof dupcheck)} disabled={!canEdit || busy}>
                    <option value="system">Skip numbers already in any list</option>
                    <option value="list">Skip repeats inside this file only</option>
                    <option value="none">No duplicate check</option>
                  </select></label>
              </div>
              {sheet && <p className="ll-hint">{allRows.length.toLocaleString()} rows found in {fileName} · {hasHeader ? 'columns matched by their headings' : 'read as the standard VICIdial layout'}.</p>}
              {sheet && !targets.includes('phone_number') && <p className="sc-error" role="alert">No phone number column was found in this file.</p>}
              {error && <p className="sc-error" role="alert">{error}</p>}
              {progress && <p role="status" className="ll-hint">{progress}</p>}
            </div>
            {canEdit && <div className="panel-foot"><Button type="submit" variant="primary" disabled={!ready}>{busy ? 'Loading…' : 'Load leads'}</Button></div>}
          </form>
        )}
      </div>
    </div>
  )
}
