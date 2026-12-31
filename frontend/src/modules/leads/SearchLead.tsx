import { Pagination } from '../../Pagination'
import { useEffect, useState, type FormEvent } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Download, Search, Layers3, FilePlus2 } from 'lucide-react'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Field, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { downloadInventory } from '../inventory-csv'
import { LeadHopper } from './LeadHopper'
import { relabel, useDisplaySettings } from '../system/display-settings'
import './search-lead.css'

const leadFields = {
  phone_number: 'Phone number',
  alt_phone: 'Alternate phone',
  last_name: 'Last name',
  email: 'Email',
  lead_id: 'Lead ID',
  first_name: 'First name',
  city: 'City',
  state: 'State',
  zip: 'ZIP',
  address: 'Address',
}
type Contact = Partial<Record<Exclude<keyof typeof leadFields, 'lead_id'>, string>>
type Metadata = {
  list_id: number
  contact: Contact
  status: 'Suppressed' | 'On file' | null
  calls: number | null
  updated_at: string | null
}
type Result = { id: number; subject_ref: string; list_name: string; provenance: string; workspace: Metadata }
type LeadDetails = Result & {
  custom_data: Record<string, string>
  call_history: { id: number; state: string; outcome: string; recorded_at: string }[] | null
  consents: { scope: string; source: string; expires_at: string; revoked_at: string | null }[] | null
  edits: { actor_id: number | null; recorded_at: string }[] | null
}
/** The boxes VICIdial's Lead Search has besides the contact card, in its order. alt_phone_search and log_phone are not lead fields. */
const vicidialFields: Record<string, string> = { vendor_lead_code: 'Vendor ID (vendor lead code)', status: 'Status', list_id: 'List ID', user: 'User', owner: 'Owner' }
const contactKeys = Object.keys(leadFields).filter((key): key is keyof Contact => key !== 'lead_id')
/** Where the system settings' screen labels apply: our field name -> the setting's label name. */
const labelSetting: Record<keyof typeof leadFields, string> = { phone_number: 'phone_number', alt_phone: 'alt_phone', last_name: 'last_name', email: 'email', lead_id: 'lead_id', first_name: 'first_name', city: 'city', state: 'state', zip: 'postal_code', address: 'address1' }
const titleOf = (row: Result) => [row.workspace.contact.first_name, row.workspace.contact.last_name].filter(Boolean).join(' ') || row.subject_ref
const locationOf = (contact: Contact) => [contact.city, contact.state, contact.zip].filter(Boolean).join(', ')
const dateLabel = (value: string | null) => value ? new Date(value).toLocaleString() : '—'
const resultHeaders = ['Lead', 'Phone', 'Email', 'Location', 'List', 'Status', 'Calls', 'Updated']
type Criteria = Record<string, string | number | boolean>
type CallMatch = { source: 'softphone' | 'observed'; id: number; live: boolean; direction: string; number: string; agent: string | null; outcome: string
  disposition: string | null; disposition_label: string | null; duration_seconds: number | null; started_at: string | null
  recording: { label: string; playable: boolean } | null }
type CallSearch = { calls: CallMatch[]; live: number }
const digitsOf = (value: unknown) => String(value ?? '').replace(/\D/g, '')

const callPrefix = (path: string) => path.startsWith('/tools/') ? '/tools' : '/admin'
const recordingUrl = (org: number | null, id: number) => '/api/v1/organizations/' + org + '/call-history/' + id + '/recording'
const lengthLabel = (seconds: number | null) => seconds === null ? '—' : String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')

/** The recording of one call: a player and a download link, only for people who may listen to it. */
function RecordingCell({ org, call }: { org: number | null; call: CallMatch }) {
  if (!call.recording) return <span className="lead-search-note">None</span>
  if (!call.recording.playable || call.source !== 'softphone') return <span className="lead-search-note">Admin or agent only</span>
  const url = recordingUrl(org, call.id)
  return <span className="lead-recording">
    <audio controls preload="none" src={url} aria-label={'Recording of ' + call.number}/>
    <a className="btn btn-secondary" href={url} download={'call-' + call.id + '.wav'} aria-label={'Download recording of call ' + call.id}><Download size={13} aria-hidden/>Download</a>
  </span>
}

/** VICIdial's "Calls to this lead": each call with its disposition (opens the call), length, agent and recording. */
function CallsTable({ rows, org, recordingsOnly = false }: { rows: CallMatch[]; org: number | null; recordingsOnly?: boolean }) {
  const prefix = callPrefix(useLocation().pathname)
  const shown = recordingsOnly ? rows.filter(call => call.recording) : rows
  if (!shown.length) return <EmptyState title={recordingsOnly ? 'No recordings for this number' : 'No calls for this number'}/>
  return <div className="table-scroll lead-result-table" tabIndex={0} aria-label="Calls table">
    <table><thead><tr>{['#', 'Date/time', 'Direction', 'Agent', 'Result', 'Disposition', 'Length', 'Recording'].map(label => <th key={label} scope="col">{label}</th>)}</tr></thead>
      <tbody>{shown.map((call, index) => <tr key={call.source + call.id}>
        <td>{index + 1}</td><td>{dateLabel(call.started_at)}</td><td>{call.direction}</td><td>{call.agent ?? '—'}</td>
        <td>{call.live ? <Status tone="good">On a call now</Status> : call.outcome}</td>
        <td>{call.source === 'softphone' ? <Link className="lead-result-name" to={prefix + '/call-history?call=' + call.id}>{call.disposition_label ?? 'No disposition'}</Link> : (call.disposition_label ?? '—')}</td>
        <td>{lengthLabel(call.duration_seconds)}</td>
        <td><RecordingCell org={org} call={call}/></td>
      </tr>)}</tbody>
    </table>
  </div>
}

/** VICIdial's Lead Search Options: each group has its own Submit and searches by its own boxes only. */
const searchGroups: string[][] = [['vendor_lead_code'], ['phone_number', 'alt_phone_search'], ['lead_id'], ['status', 'list_id', 'user', 'owner'], ['first_name', 'last_name'], ['email']]
/** VICIdial's Log Search Options: a lead's calls by its Lead ID, or the calls with a number. */
const logGroups: string[][] = [['log_lead_id'], ['log_phone']]
const boxLabel: Record<string, string> = {
  vendor_lead_code: 'Vendor ID (vendor lead code)', phone_number: 'Phone', alt_phone_search: 'Alt. Phone search', lead_id: 'Lead ID', status: 'Status',
  list_id: 'List ID', user: 'User', owner: 'Owner', first_name: 'First', last_name: 'Last', email: 'Email', log_lead_id: 'Lead ID', log_phone: 'Phone Dialed',
}
const withoutLog = ({ log_phone: _log, ...rest }: Criteria) => rest
export function SearchLead() {
  const { orgId, session } = useWorkspace()
  const display = useDisplaySettings()
  const base = '/api/v1/organizations/' + orgId
  const [params, setParams] = useSearchParams()
  const [inputs, setInputs] = useState<Record<string, string>>({})
  const [criteria, setCriteria] = useState<Criteria | null>(null)
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(25)
  const [exporting, setExporting] = useState(false)
  const [exportError, setExportError] = useState('')
  const [inputError, setInputError] = useState('')
  // A Log Search by Lead ID opens that lead's calls once it is found.
  const [openCalls, setOpenCalls] = useState(false)
  const list = params.get('list')
  const lead = params.get('lead')
  const hopper = params.get('view') === 'hopper'
  const canReadHopper = ['campaigns.read', 'monitoring.read'].every(permission => session?.permissions.includes(permission))
  const requestSearch = (fields: Criteria, target: number, size: number, signal?: AbortSignal) => apiRequest<Result[]>(base + '/lead-search', {
    method: 'POST', body: JSON.stringify({ ...withoutLog(fields), view: 'workspace', page: target, per_page: size }), signal,
  })
  const matches = useQuery<Awaited<ReturnType<typeof requestSearch>>>({
    queryKey: ['lead-search', orgId, criteria, page, pageSize],
    // Keep the current results on screen while another page of the same search loads.
    placeholderData: (previous, query) => (query?.queryKey[1] === orgId && query.queryKey[2] === criteria ? previous : undefined),
    enabled: !!orgId && !!criteria && Object.keys(withoutLog(criteria)).length > 0 && !lead && !hopper,
    queryFn: ({ signal }) => requestSearch(criteria ?? {}, page, pageSize, signal),
  })
  const rows = matches.data?.data ?? []
  // A number that was dialed or answered is found here even when it is not a lead; a call still going on is flagged and refreshed.
  const phoneCriterion = String(criteria?.log_phone ?? criteria?.phone_number ?? criteria?.alt_phone ?? '')
  const requestCalls = (signal?: AbortSignal) => apiRequest<CallSearch>(base + '/lead-search/calls', { method: 'POST', body: JSON.stringify({ phone_number: phoneCriterion }), signal })
  const calls = useQuery<Awaited<ReturnType<typeof requestCalls>>>({
    queryKey: ['lead-search-calls', orgId, digitsOf(phoneCriterion)],
    enabled: !!orgId && digitsOf(phoneCriterion).length >= 4 && !lead && !hopper,
    refetchInterval: query => (query.state.data?.data.live ? 10_000 : false),
    queryFn: ({ signal }) => requestCalls(signal),
  })
  const callRows = calls.data?.data.calls ?? []
  const total = matches.data?.meta.total ?? 0

  useEffect(() => {
    if (!openCalls || !matches.isSuccess) return
    setOpenCalls(false)
    const only = matches.data.data.length === 1 ? matches.data.data[0] : undefined
    if (only) setParams({ list: String(only.workspace.list_id), lead: String(only.id), tab: 'calls' })
  }, [openCalls, matches.isSuccess, matches.data, setParams])

  /** One group's Submit: only that group's boxes are searched, as on VICIdial. */
  function submit(event: FormEvent, keys: string[]) {
    event.preventDefault()
    const fields: Criteria = {}
    const log = keys[0] === 'log_lead_id'
    for (const key of keys) {
      const value = (inputs[key] ?? '').trim()
      if (!value) continue
      if (key === 'lead_id' || key === 'list_id' || key === 'log_lead_id') {
        const id = Number(value)
        if (!/^\d+$/.test(value) || !Number.isSafeInteger(id) || id < 1) {
          setInputError(key === 'list_id' ? 'Enter a valid List ID.' : 'Enter a valid positive Lead ID.')
          return
        }
        fields[key === 'log_lead_id' ? 'lead_id' : key] = id
      } else if (key === 'alt_phone_search') {
        if (value === 'Yes') fields.alt_phone_search = true
      } else {
        fields[key] = value
      }
    }
    if (!Object.keys(fields).some(key => key !== 'alt_phone_search')) {
      setInputError('Fill in a box of this group first.')
      return
    }
    setInputError('')
    setExportError('')
    setOpenCalls(log)
    if (JSON.stringify(fields) === JSON.stringify(criteria) && page === 1) void matches.refetch()
    else {
      setPage(1)
      setCriteria(fields)
    }
  }

  async function exportResults() {
    if (!criteria || exporting) return
    setExporting(true)
    setExportError('')
    try {
      const perPage = 100
      const records: Result[] = []
      for (let current = 1; current <= 10; current += 1) {
        const result = await requestSearch(criteria, current, perPage)
        records.push(...result.data)
        if (records.length >= (result.meta.total ?? 0) || result.data.length < perPage) break
      }
      downloadInventory('lead-search.csv', [
        ['Lead ID', 'Subject reference', ...resultHeaders],
        ...records.map(row => [row.id, row.subject_ref, titleOf(row), row.workspace.contact.phone_number ?? '',
          row.workspace.contact.email ?? '', locationOf(row.workspace.contact), row.list_name, row.workspace.status,
          row.workspace.calls, row.workspace.updated_at]),
      ])
    } catch (error) {
      setExportError(error instanceof Error ? error.message : 'Could not export results.')
    } finally {
      setExporting(false)
    }
  }

  const box = (key: string) => key === 'alt_phone_search'
    ? <select aria-label={boxLabel[key]} value={inputs[key] ?? 'No'} onChange={event => setInputs(previous => ({ ...previous, [key]: event.target.value }))}>
        <option>No</option><option>Yes</option></select>
    : <input aria-label={boxLabel[key]} value={inputs[key] ?? ''} autoComplete="off" maxLength={100}
        type={key === 'phone_number' || key === 'log_phone' ? 'tel' : key === 'email' ? 'email' : 'text'}
        inputMode={['lead_id', 'list_id', 'log_lead_id'].includes(key) ? 'numeric' : undefined}
        className={['status', 'lead_id', 'log_lead_id', 'vendor_lead_code'].includes(key) ? 'ls-short' : undefined}
        onChange={event => { setInputs(previous => ({ ...previous, [key]: event.target.value })); setInputError('') }}/>
  const labelOf = (key: string) => ['phone_number', 'first_name', 'last_name', 'email', 'lead_id'].includes(key)
    ? relabel(display, labelSetting[key as keyof typeof leadFields], boxLabel[key]!) : boxLabel[key]!
  // A plain function, not a component: the boxes keep their focus while typing.
  const searchSection = (title: string, groups: string[][]) => <section className="ls-section" aria-label={title}>
    <h2>{title}:</h2>
    {groups.map(keys => <form key={keys.join()} role="search" className="ls-group" onSubmit={event => submit(event, keys)}>
      <div className="ls-rows">{keys.map(key => <label key={key} className="ls-row"><span>{labelOf(key)}:</span>{box(key)}</label>)}</div>
      <div className="ls-submit"><Button type="submit" disabled={matches.isFetching}>Submit</Button></div>
    </form>)}
  </section>

  if (hopper) return <LeadHopper organization={base} allowed={canReadHopper} back={() => setParams({})}/>
  if (list && lead && /^\d+$/.test(list) && /^\d+$/.test(lead)) {
    return <LeadDetail key={list+'-'+lead} url={base+'/lead-lists/'+list+'/records/'+lead} back={() => setParams({})} startOn={params.get('tab') === 'calls' ? 'Calls' : undefined}/>
  }

  return <section className="lead-search-workspace">
    <PageHeader title={criteria ? 'Lead search results' : 'Search Lead'} description={criteria ? 'Searched for ' + (Object.entries(withoutLog(criteria)).map(([key, value]) => (vicidialFields[key] ?? leadFields[key as keyof typeof leadFields] ?? key.replace(/_/g, ' ')) + ' ' + value).concat(criteria.log_phone ? ['Phone dialed ' + criteria.log_phone] : []).join(', ')) : undefined}>
      {criteria && <Button onClick={() => { setCriteria(null); setPage(1); setInputError(''); setExportError('') }}><FilePlus2 size={14} aria-hidden/>New search</Button>}
      {canReadHopper && <Button onClick={() => setParams({ view: 'hopper' })}><Layers3 size={14} aria-hidden/>Hopper</Button>}
      {total > 0 && <Button disabled={exporting || matches.isFetching || total > 1000} onClick={() => void exportResults()}>
        <Download size={14} aria-hidden/>{exporting ? 'Exporting…' : 'Export'}
      </Button>}
    </PageHeader>
    {criteria && <RegisterSummary metrics={[
      { label: 'Results', value: matches.isSuccess ? total : '—' },
      { label: 'On this page', value: rows.length },
      { label: 'Filters', value: Object.keys(criteria).length },
    ]}/>}
    {exportError && <ErrorState message={exportError}/>}
    {total > 1000 && <p className="lead-search-note">Refine your search to export up to 1,000 matches.</p>}
    {!criteria && <div className="ls-page">
      {searchSection('Lead Search Options', searchGroups)}
      {searchSection('Log Search Options', logGroups)}
      {inputError && <p className="ls-error" role="alert">{inputError}</p>}
    </div>}
    {criteria && callRows.length > 0 && <section className="panel" aria-label="Calls with this number">
      <header className="panel-heading"><h2>Calls with this number</h2>{!!calls.data?.data.live && <Status tone="good">On a call now</Status>}</header>
      <CallsTable rows={callRows} org={orgId}/>
      {rows.length === 0 && total === 0 && <p className="lead-search-note px-4 pb-3">This number is not a lead in your lists, but it was called.</p>}
    </section>}
    {criteria && (matches.isPending ? <Skeleton label="Searching leads"/> : matches.isError ?
      <ErrorState message={matches.error.message} retry={() => void matches.refetch()}/> :
      rows.length === 0 && total === 0 ? (callRows.length ? null : <EmptyState title="No leads match">Try a different value or remove a filter.</EmptyState>) :
      <section className="panel" aria-label="Search results">
        <div className="table-scroll lead-result-table" tabIndex={0} aria-label="Lead result table">
          <table><thead><tr>{['#', 'Lead ID', 'Status', 'Subject ref', 'List ID', 'List', 'Phone', 'Name', 'City', 'Calls', 'Last call'].map(label => <th key={label} scope="col">{label}</th>)}</tr></thead>
            <tbody>{rows.map((row, index) => <tr key={row.id}>
              <td>{(page - 1) * pageSize + index + 1}</td>
              <td><Link className="lead-result-name" to={'?list='+row.workspace.list_id+'&lead='+row.id}>{row.id}</Link></td>
              <td>{row.workspace.status ? <Status tone={row.workspace.status==='Suppressed'?'warn':'neutral'}>{row.workspace.status}</Status> : '—'}</td>
              <td>{row.subject_ref}</td>
              <td>{row.workspace.list_id}</td>
              <td>{row.list_name}</td>
              <td>{row.workspace.contact.phone_number || '—'}</td>
              <td>{[row.workspace.contact.first_name, row.workspace.contact.last_name].filter(Boolean).join(' ') || '—'}</td>
              <td>{row.workspace.contact.city || '—'}</td>
              <td>{row.workspace.calls ?? '—'}</td>
              <td>{dateLabel(row.workspace.updated_at)}</td>
            </tr>)}</tbody>
          </table>
        </div>
        <Pagination page={page} size={pageSize} baseSize={25} total={total} records={total === 1 ? 'lead' : 'leads'}
          busy={matches.isFetching} onPage={setPage} onSize={next => { setPageSize(next); setPage(1) }}/>
      </section>)}
  </section>
}

type DetailTab = 'Overview' | 'Contact details' | 'Custom data' | 'Calls' | 'Recordings' | 'Notes' | 'Consent' | 'Edit history'
const detailTabs: DetailTab[] = ['Overview', 'Contact details', 'Calls', 'Recordings', 'Custom data', 'Notes', 'Consent', 'Edit history']

function LeadDetail({ url, back, startOn }: { url: string; back: () => void; startOn?: DetailTab }) {
  const display = useDisplaySettings()
  const [tab, setTab] = useState<DetailTab>(startOn ?? 'Overview')
  const listRoot = useLocation().pathname.startsWith('/tools/') ? '/tools/leads' : '/admin/leads'
  const lead = useQuery({ queryKey: ['lead-details', url], queryFn: ({ signal }) => apiRequest<LeadDetails>(url, { signal }) })
  const row = lead.data?.data
  const { orgId } = useWorkspace()
  const phone = digitsOf(row?.workspace.contact.phone_number)
  const leadCalls = useQuery({ queryKey: ['lead-calls', orgId, phone], enabled: !!orgId && phone.length >= 4,
    queryFn: ({ signal }) => apiRequest<CallSearch>('/api/v1/organizations/' + orgId + '/lead-search/calls', { method: 'POST', body: JSON.stringify({ phone_number: phone }), signal }) })
  const callsOfLead = leadCalls.data?.data.calls ?? []
  function content(record: LeadDetails) {
    switch (tab) {
      case 'Overview': return <Facts items={[
        ['Lead ID', record.id], ['Subject reference', record.subject_ref], ['List', record.list_name], ['Source', record.provenance],
        ['Status', record.workspace.status ?? '—'], ['Linked calls', record.workspace.calls ?? '—'], ['Last saved', dateLabel(record.workspace.updated_at)],
      ]}/>
      case 'Contact details': return <Facts items={contactKeys.map(key => [relabel(display, labelSetting[key], leadFields[key]), record.workspace.contact[key] ?? '—'])}/>
      case 'Custom data': return Object.keys(record.custom_data).length ? <Facts items={Object.entries(record.custom_data)}/> : <EmptyState title="No custom data"/>
      case 'Notes': return record.custom_data.notes ? <p className="lead-detail-note">{record.custom_data.notes}</p> : <EmptyState title="No notes on file"/>
      case 'Calls': return leadCalls.isPending && phone.length >= 4 ? <Skeleton label="Loading calls"/> : callsOfLead.length || record.call_history === null ? <CallsTable rows={callsOfLead} org={orgId}/> :
        record.call_history.length ? <Facts items={record.call_history.map(call => ['Call #'+call.id+' · '+dateLabel(call.recorded_at),call.outcome+' · '+call.state])}/> :
        <EmptyState title="No linked call outcomes"/>
      case 'Recordings': return leadCalls.isPending && phone.length >= 4 ? <Skeleton label="Loading recordings"/> : <CallsTable rows={callsOfLead} org={orgId} recordingsOnly/>
      case 'Consent': return record.consents === null ? <EmptyState title="Compliance access required"/> :
        record.consents.length ? <Facts items={record.consents.map(consent => [consent.scope+' · '+consent.source,
          consent.revoked_at?'Revoked '+dateLabel(consent.revoked_at):'Expires '+dateLabel(consent.expires_at)])}/> : <EmptyState title="No consent records"/>
      case 'Edit history': return record.edits === null ? <EmptyState title="Audit access required"/> :
        record.edits.length ? <Facts items={record.edits.map(event => [dateLabel(event.recorded_at),event.actor_id?'Saved by member #'+event.actor_id:'Saved by system'])}/> :
        <EmptyState title="No saved changes recorded"/>
    }
  }
  return <section className="lead-search-workspace">
    <PageHeader title={row ? titleOf(row) : 'Lead details'} description={row ? row.list_name + ' · Lead #' + row.id : undefined}>
      <Button onClick={back}>Back to search</Button>
      {row && <Link className="btn btn-secondary" to={listRoot+'?list='+row.workspace.list_id+'&tab=leads'}>Open lead list</Link>}
    </PageHeader>
    {lead.isPending ? <Skeleton label="Loading lead details"/> : lead.isError ?
      <ErrorState message={lead.error.message} retry={()=>void lead.refetch()}/> : row && <>
        <Tabs label="Lead details" value={tab} onChange={setTab} tabs={detailTabs.map(id=>({id,label:id}))}/>
        <section className="panel lead-detail-panel"><h2>{tab}</h2>{content(row)}</section>
      </>}
  </section>
}

function Facts({items}:{items:[string,string|number][]}) {
  return <dl className="lead-detail-facts">{items.map(([label,value],index)=><div key={label+'-'+index}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
}
