import { useMemo, useState, type FormEvent } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { CHUNK, TARGETS, guessTarget, mapRows, normalisePhone, readSheetFile, type ParsedSheet, type Target } from './bulk-load'
import '../scripts/scripts.css'
import '../call-times/call-times.css'

/** VICIdial's standard file format: the columns in this order. */
const STANDARD: Target[] = ['vendor_lead_code', 'source_id', 'ignore', 'phone_code', 'phone_number', 'title', 'first_name', 'middle_initial', 'last_name', 'address', 'address2', 'address3',
  'city', 'state', 'province', 'zip', 'country_code', 'ignore', 'date_of_birth', 'alt_phone', 'email', 'ignore', 'comments', 'rank', 'owner']
const STANDARD_LIST_COLUMN = 2
const COUNTRY_CODES = [['1', 'USA / Canada'], ['44', 'United Kingdom'], ['61', 'Australia'], ['52', 'Mexico'], ['91', 'India'], ['92', 'Pakistan'], ['971', 'United Arab Emirates'], ['49', 'Germany'], ['33', 'France']]
interface ListRow { id: number; name: string; summary?: { archived?: boolean } }
interface TemplateRow { code: string; name: string | null; revision: number }
interface TemplateFull extends TemplateRow { settings: Record<string, string> }
interface BulkResult { accepted: number; duplicates: number; quarantined_total: number; quarantined: { reason: string }[] }
const REASON_LABEL: Record<string, string> = { invalid_phone: 'bad phone number or length', suppressed: 'suppressed', invalid_area_code: 'invalid area code', unknown_list: 'list not found' }

/** VICIdial's List Loader (4th Gen): a file, the list and phone code to use, the file layout and the duplicate, area code, state and length checks. */
export function LeadLoader() {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const canEdit = !!session?.permissions.includes('leads.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const lists = useQuery({ queryKey: ['loader-lists', orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<ListRow>(base, signal) })
  const [sheet, setSheet] = useState<ParsedSheet | null>(null)
  const [fileName, setFileName] = useState('')
  const NEW_LIST = '__new'
  const [listId, setListId] = useState(NEW_LIST)
  const [newName, setNewName] = useState('')
  const [phoneCode, setPhoneCode] = useState('')
  const [layout, setLayout] = useState<'standard' | 'custom'>('standard')
  const [targets, setTargets] = useState<Target[]>([])
  const [dupcheck, setDupcheck] = useState<'none' | 'list' | 'system'>('list')
  const [usacan, setUsacan] = useState<'none' | 'areacode'>('none')
  const [stateConv, setStateConv] = useState(false)
  const [length, setLength] = useState('10')
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState('')
  const [error, setError] = useState('')
  const [done, setDone] = useState<{ accepted: number; duplicates: number; rejected: number; reasons: Record<string, number> } | null>(null)

  const tplBase = '/api/v1/organizations/' + orgId + '/loader-templates'
  const templates = useQuery({ queryKey: ['loader-templates', orgId], enabled: !!orgId, queryFn: async ({ signal }) => (await apiRequest<TemplateRow[]>(tplBase + '?per_page=100', { signal })).data })
  const [templateCode, setTemplateCode] = useState('')
  const [templateName, setTemplateName] = useState('')
  const [pendingMap, setPendingMap] = useState<Record<string, string> | null>(null)
  const applyMap = (header: string[], map: Record<string, string>) => header.map((h) => {
    const t = map[h.trim().toLowerCase()]
    return TARGETS.some((x) => x.value === t) ? t as Target : 'ignore'
  })

  async function applyTemplate(code: string) {
    setTemplateCode(code); setError('')
    if (!code) return
    try {
      const { data } = await apiRequest<TemplateFull>(tplBase + '/' + code)
      const t = data.settings
      setListId(t.list_id || NEW_LIST); setPhoneCode(t.phone_code ?? ''); setLayout(t.layout === 'custom' ? 'custom' : 'standard')
      setDupcheck((['none', 'list', 'system'].includes(t.dupcheck ?? '') ? t.dupcheck : 'system') as typeof dupcheck)
      setUsacan(t.usacan_check === 'areacode' ? 'areacode' : 'none'); setStateConv(t.state_conversion === 'on'); setLength(t.phone_length || '10')
      const map: Record<string, string> = {}
      for (const line of (t.mapping ?? '').split(/\r?\n/)) { const at = line.lastIndexOf('='); if (at > 0) map[line.slice(0, at).trim().toLowerCase()] = line.slice(at + 1).trim() }
      setPendingMap(map)
      if (sheet) setTargets(applyMap(sheet.header, map))
    } catch (cause) { setError(cause instanceof Error ? cause.message : 'The template could not be loaded.') }
  }

  async function saveTemplate() {
    const code = templateName.trim().toUpperCase().replace(/[^A-Z0-9_-]+/g, '_').slice(0, 30)
    if (!code) return
    const settings = { template_name: templateName.trim().slice(0, 100), list_id: listId, phone_code: phoneCode, layout, dupcheck, usacan_check: usacan, state_conversion: stateConv ? 'on' : 'off', phone_length: length,
      mapping: sheet && layout === 'custom' ? sheet.header.map((h, i) => h.trim() + ' = ' + targets[i]).join('\n') : '' }
    try {
      try { await apiRequest(tplBase, { method: 'POST', body: JSON.stringify({ code, settings }) }) }
      catch (cause) {
        if (!(cause instanceof ApiError) || cause.status !== 422) throw cause
        const { data } = await apiRequest<TemplateRow>(tplBase + '/' + code)   // it exists: replace it
        await apiRequest(tplBase + '/' + code, { method: 'PUT', body: JSON.stringify({ expected_revision: data.revision, settings }) })
      }
      setTemplateCode(code); setTemplateName('')
      await cache.invalidateQueries({ queryKey: ['loader-templates'] })
    } catch (cause) { setError(cause instanceof ApiError ? (Object.values(cause.fields)[0] ?? cause.message) : 'The template could not be saved.') }
  }

  const effective = useMemo<Target[]>(() => (!sheet ? [] : layout === 'standard' ? STANDARD.slice(0, sheet.header.length) : targets), [sheet, layout, targets])
  // A standard file has no header row; the first row is data unless its phone cell is not a number.
  const allRows = useMemo(() => {
    if (!sheet) return [] as string[][]
    if (layout === 'custom') return sheet.rows
    const first = sheet.header
    return normalisePhone(first[4] ?? '') !== null ? [first, ...sheet.rows] : sheet.rows
  }, [sheet, layout])
  const mapped = useMemo(() => (sheet ? mapRows({ header: sheet.header, rows: allRows }, effective) : []), [sheet, allRows, effective])
  const hasPhone = effective.includes('phone_number')
  const ready = !!sheet && hasPhone && mapped.length > 0 && !busy && (listId !== '' || layout === 'standard')

  async function choose(file: File | undefined) {
    if (!file) return
    setError(''); setDone(null)
    try {
      const parsed = await readSheetFile(file)
      setSheet(parsed); setFileName(file.name)
      let seen = false
      setTargets(pendingMap ? applyMap(parsed.header, pendingMap) : parsed.header.map(guessTarget).map((t) => (t === 'phone_number' ? (seen ? 'alt_phone' : ((seen = true), t)) : t)))
    } catch (cause) { setSheet(null); setError(cause instanceof Error ? cause.message : 'Could not read the file.') }
  }

  async function load(event: FormEvent) {
    event.preventDefault()
    if (!ready || !lists.data) return
    setBusy(true); setError('')
    const sum = { accepted: 0, duplicates: 0, rejected: 0, reasons: {} as Record<string, number> }
    try {
      const open = lists.data.filter((l) => !l.summary?.archived)
      let targetList = listId
      if (listId === NEW_LIST) {   // a brand-new list: nothing already loaded is touched
        const name = (newName.trim() || fileName.replace(/\.[^.]+$/, '') || 'New list').slice(0, 120)
        const { data: created } = await apiRequest<ListRow>(base, { method: 'POST', body: JSON.stringify({ name }) })
        open.push(created); targetList = String(created.id)
      }
      const groups = new Map<string, Record<string, string>[]>()
      const columnOfList = layout === 'standard' ? STANDARD_LIST_COLUMN : -1
      allRows.forEach((row, i) => {
        const target = targetList !== '' ? targetList : (row[columnOfList] ?? '').trim()
        if (!open.some((l) => String(l.id) === target)) { sum.rejected++; sum.reasons.unknown_list = (sum.reasons.unknown_list ?? 0) + 1; return }
        groups.set(target, [...(groups.get(target) ?? []), mapped[i]!])
      })
      for (const [list, rows] of groups) {
        for (let from = 0; from < rows.length; from += CHUNK) {
          setProgress('Loading list ' + list + ': ' + Math.min(from + CHUNK, rows.length).toLocaleString() + ' of ' + rows.length.toLocaleString() + '…')
          const { data } = await apiRequest<BulkResult>(base + '/' + list + '/bulk-imports', { method: 'POST', body: JSON.stringify({
            mode: 'apply', provenance: 'authorized-import', dupcheck, usacan_check: usacan, state_conversion: stateConv, phone_length: Number(length) || null, phone_code: phoneCode || null,
            rows: rows.slice(from, from + CHUNK) }) })
          sum.accepted += data.accepted; sum.duplicates += data.duplicates; sum.rejected += data.quarantined_total
          for (const q of data.quarantined) sum.reasons[q.reason] = (sum.reasons[q.reason] ?? 0) + 1
        }
      }
      setDone(sum)
      await cache.invalidateQueries({ queryKey: ['register'] })
    } catch (cause) {
      setError((cause instanceof Error ? cause.message : 'Could not load the leads.') + (sum.accepted ? ' ' + sum.accepted.toLocaleString() + ' leads were already loaded; loading the file again skips them.' : ''))
    } finally { setBusy(false); setProgress('') }
  }

  if (!orgId) return <EmptyState title="Select an organization" />
  if (lists.isPending) return <Skeleton />
  if (lists.isError) return <ErrorState message={lists.error.message} retry={() => void lists.refetch()} />
  const open = lists.data.filter((l) => !l.summary?.archived)
  return (
    <div className="sc">
      <PageHeader title="Load New Leads" description="Load leads into a list from a .csv or .xlsx file. Numbers on the DNC list or suppressed are never loaded." />
      {done ? (
        <div className="sc-form">
          <h2>Leads loaded</h2>
          <p role="status">{done.accepted.toLocaleString()} loaded · {done.duplicates.toLocaleString()} duplicates skipped · {done.rejected.toLocaleString()} rejected
            {Object.keys(done.reasons).length > 0 && ' (' + Object.entries(done.reasons).map(([k, n]) => n + ' ' + (REASON_LABEL[k] ?? k)).join(', ') + ')'}.</p>
          <div className="sc-actions"><Button onClick={() => { setDone(null); setSheet(null); setFileName('') }}>Load another file</Button></div>
        </div>
      ) : (
        <form className="sc-form" onSubmit={(e) => void load(e)}>
          <label><span>Template</span>
            <select value={templateCode} onChange={(e) => void applyTemplate(e.target.value)} disabled={!canEdit || busy}>
              <option value="">No template (use the settings below)</option>
              {templates.data?.map((t) => <option key={t.code} value={t.code}>{t.code} - {t.name}</option>)}
            </select></label>
          <label><span>Load leads from this file</span><input type="file" accept=".csv,.xlsx,.txt" disabled={!canEdit || busy} onChange={(e) => void choose(e.target.files?.[0])} /></label>
          <label><span>Destination list</span>
            <select value={listId} onChange={(e) => setListId(e.target.value)} disabled={!canEdit || busy}>
              <option value={NEW_LIST}>+ Create a new list (recommended)</option>
              {layout === 'standard' && <option value="">Load from Lead File</option>}
              {layout === 'custom' && <option value="">Choose a list</option>}
              {open.map((l) => <option key={l.id} value={l.id}>{l.id} - {l.name}</option>)}
            </select></label>
          {listId === NEW_LIST && <label><span>New list name</span>
            <input value={newName} maxLength={120} placeholder={fileName ? fileName.replace(/\.[^.]+$/, '') : 'e.g. December leads'} onChange={(e) => setNewName(e.target.value)} disabled={!canEdit || busy} /></label>}
          {listId !== NEW_LIST && listId !== '' && <p className="muted">Leads will be added to the existing list {listId}. Pick “Create a new list” to keep older lists untouched.</p>}
          <label><span>Phone Code Override</span>
            <select value={phoneCode} onChange={(e) => setPhoneCode(e.target.value)} disabled={!canEdit || busy}>
              <option value="">Load from Lead File</option>
              {COUNTRY_CODES.map(([c, n]) => <option key={c} value={c}>{c} - {n}</option>)}
            </select></label>
          <fieldset className="ct-days" disabled={!canEdit || busy}>
            <legend>File layout to use</legend>
            <label className="ct-pick"><input type="radio" name="layout" checked={layout === 'standard'} onChange={() => setLayout('standard')} />Standard Format</label>
            <label className="ct-pick"><input type="radio" name="layout" checked={layout === 'custom'} onChange={() => setLayout('custom')} />Custom layout (first row is the header; match the columns below)</label>
          </fieldset>
          {sheet && layout === 'custom' && (
            <fieldset className="ct-days">
              <legend>Match each column to a field ({sheet.rows.length.toLocaleString()} rows found in {fileName})</legend>
              {sheet.header.map((header, i) => (
                <div className="ct-day" key={i}>
                  <b title={sheet.rows[0]?.[i]}>{header}</b>
                  <select aria-label={'Field for ' + header} value={targets[i]} onChange={(e) => setTargets(targets.map((t, at) => at === i ? e.target.value as Target : e.target.value === 'phone_number' && t === 'phone_number' ? 'ignore' : t))}>
                    {TARGETS.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
                  </select>
                </div>
              ))}
            </fieldset>
          )}
          {sheet && layout === 'standard' && <p className="list-note">Standard Format: vendor_lead_code, source_id, list_id, phone_code, phone_number, title, first_name, middle_initial, last_name, address1-3, city, state, province, postal_code, country_code, gender, date_of_birth, alt_phone, email, security_phrase, comments, rank, owner. {allRows.length.toLocaleString()} rows.</p>}
          <label><span>Lead Duplicate Check</span>
            <select value={dupcheck} onChange={(e) => setDupcheck(e.target.value as typeof dupcheck)} disabled={!canEdit || busy}>
              <option value="none">NO DUPLICATE CHECK</option>
              <option value="list">CHECK FOR DUPLICATES BY PHONE IN LIST ID</option>
              <option value="system">CHECK FOR DUPLICATES BY PHONE IN ALL LISTS</option>
            </select></label>
          <label><span>USA-Canada Check</span>
            <select value={usacan} onChange={(e) => setUsacan(e.target.value as typeof usacan)} disabled={!canEdit || busy}>
              <option value="none">NO USACAN VALID CHECK</option>
              <option value="areacode">CHECK FOR VALID AREACODE</option>
            </select></label>
          <label><span>State Abbreviation Lookup</span>
            <select value={stateConv ? 'on' : 'off'} onChange={(e) => setStateConv(e.target.value === 'on')} disabled={!canEdit || busy}>
              <option value="off">DISABLED</option>
              <option value="on">FULL STATE NAME TO ABBREVIATION</option>
            </select></label>
          <label><span>Required Phone Number Length</span><input type="number" min={6} max={14} value={length} onChange={(e) => setLength(e.target.value)} disabled={!canEdit || busy} /></label>
          {canEdit && (
            <div className="sc-actions">
              <label><span>Save these settings as a template</span><input value={templateName} maxLength={100} onChange={(e) => setTemplateName(e.target.value)} placeholder="Template name" /></label>
              <Button onClick={() => void saveTemplate()} disabled={!templateName.trim() || busy}>Save template</Button>
            </div>
          )}
          {sheet && !hasPhone && <p className="sc-error" role="alert">Match one column to Phone number.</p>}
          {error && <p className="sc-error" role="alert">{error}</p>}
          {progress && <p role="status">{progress}</p>}
          <div className="sc-actions">{canEdit && <Button type="submit" variant="primary" disabled={!ready}>{busy ? 'Loading…' : 'SEND'}</Button>}</div>
        </form>
      )}
    </div>
  )
}
