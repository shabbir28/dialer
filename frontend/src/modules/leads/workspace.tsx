import { useEffect, useState } from 'react'
import { ResourceSettingsEditor } from '../ResourceSettingsEditor'
import { ClipboardList, Download, FilePlus2, ListPlus, Upload } from 'lucide-react'
import { z } from 'zod'
import { useQueryClient, useQuery } from '@tanstack/react-query'
import { Link, Navigate, useLocation, useSearchParams } from 'react-router-dom'
import { readDirectory } from '../organizations/directory'
import { ActionForm, Register, type InputField } from '../RegisterTools'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import '../call-times/call-times.css'
import { DataTable } from '../../DataTable'
import { LeadLoader } from './LeadLoader'
import { downloadInventory } from '../inventory-csv'
import { ListReset, ListSettings, ListStatistics } from './ListVicidialPanels'
import { BulkLoad } from './BulkLoad'
import '../list-register.css'
import type { WorkspacePage } from '../../workspace-types'

interface List {
  summary?:{consent?:{attested:boolean;evidence:string|null;attested_at:string|null};dial_order?:'top'|'random';campaign_id?:number|null;leads:number;active:boolean|null;timezone:string|null;campaign:string|null;archived:boolean;description:string|null;timezone_from:string|null;call_time?:string;last_call_at?:string|null}
  id: number
  name: string
  fields: string[]
}
interface Lead {
  id: number
  subject_ref: string
  attributes: Record<string, string>
  provenance: string
}
interface ImportReport {
  accepted: number
  duplicates: number
  applied: boolean
  quarantined: { row: number; reason: string }[]
}
interface Comparison {
  total_differences: number
  differences: { subject_ref: string; reason: string }[]
}
function listStatus(list: List) {
  if (list.summary?.archived) return 'Archived'
  return list.summary?.active === false ? 'Disabled' : 'Enabled'
}
const subject = z
  .string()
  .regex(/^sub_[a-z0-9][a-z0-9_-]{0,74}$/, 'Enter a valid synthetic subject reference')
export function Leads() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const [params, setParams] = useSearchParams()
  const [tab, setTab] = useState(params.get('tab') === 'leads' ? 'Leads' : 'Overview')
  const lists = useQuery({ queryKey: ['register', base, 'directory'],
    queryFn: ({ signal }) => readDirectory<List>(base + '?include_archived=1', signal) })
  const rows = lists.data ?? []
  const list = rows.find(row => String(row.id) === params.get('list'))
  const setList = (row: {id:number} | null) => {
    setTab('Overview')
    setParams(row ? {list:String(row.id)} : {})
  }
  const [form, setForm] = useState('')
  const action = params.get('action')
  useEffect(() => {
    if (!action || !lists.isSuccess) return
    const next = new URLSearchParams(params)
    next.delete('action')
    setParams(next, { replace: true })
    if (action === 'new-list') setForm('list')
    if (action === 'load') setForm(list ? 'import' : 'choose-import-list')
    if (action === 'new-lead') setForm(list ? 'lead' : 'choose-lead-list')
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [action, lists.isSuccess])
  const prefix = useLocation().pathname.startsWith('/tools/') ? '/tools' : '/admin'
  const [editing, setEditing] = useState<Lead | null>(null)
  const [result, setResult] = useState<{ title: string; summary: string; rows: string[] } | null>(null)
  const cache = useQueryClient()
  const canManage =
    session?.permissions.includes('leads.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const listUrl = base + '/' + list?.id
  const editable = canManage && (!list || listStatus(list) !== 'Archived')
  const preferences = useQuery({queryKey:['resource-preferences',listUrl+'/settings'],enabled:!!list&&tab==='Overview',
    queryFn:({signal})=>apiRequest<{version:number;settings:Record<string,string|number|boolean>}>(listUrl+'/settings',{signal}).then(response=>response.data)})
  const [exporting,setExporting]=useState(false)
  const [toggling,setToggling]=useState<number|null>(null)
  const [consentFor,setConsentFor]=useState<List|null>(null)
  const [consentEvidence,setConsentEvidence]=useState('')
  const isSuperAdmin=session?.role==='super_admin'
  async function saveConsent(row:List,attested:boolean) {
    setToggling(row.id)
    try {
      await apiRequest(base+'/'+row.id+'/consent',{method:'PUT',body:JSON.stringify(attested?{attested,evidence:consentEvidence.trim()}:{attested})})
      setConsentFor(null);setConsentEvidence('')
      await changed(attested?row.name+': consent attested. Numbers on it can now be dialed (Do Not Call and calling hours still apply)':row.name+': consent attestation withdrawn. Its numbers are no longer dialed')
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not save the consent') }
    finally { setToggling(null) }
  }
  async function exportLeads(row:List) {
    if(exporting)return
    setExporting(true)
    try {
      const records=await readDirectory<Lead>(base+'/'+row.id+'/records?include_archived=1',AbortSignal.timeout(30000))
      downloadInventory('lead-list-'+row.id+'.csv', [['subject_ref',...row.fields],...records.map(lead=>[lead.subject_ref,...row.fields.map(key=>lead.attributes[key]??'')])])
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not export leads') }
    finally {setExporting(false)}
  }
  type Source='bots'|'lead_files'|'both'
  const sourceUrl='/api/v1/organizations/'+orgId+'/lead-source'
  const source=useQuery({queryKey:['lead-source',orgId],queryFn:({signal})=>apiRequest<{source:Source}>(sourceUrl,{signal}).then(r=>r.data.source)})
  const [savingSource,setSavingSource]=useState(false)
  async function chooseSource(value:Source) {
    if(savingSource||value===source.data)return
    setSavingSource(true)
    try {
      await apiRequest(sourceUrl,{method:'PUT',body:JSON.stringify({source:value})})
      await source.refetch()
      notify(value==='bots'?'Dialer set to bot calls':value==='both'?'Dialer set to bot calls and lead files':'Dialer set to lead files')
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not change the setting') }
    finally { setSavingSource(false) }
  }
  const [assigning,setAssigning]=useState<number|null>(null)
  const canPickCampaign=!!canManage&&session?.permissions.includes('campaigns.read')===true
  const campaigns=useQuery({queryKey:['register','/api/v1/organizations/'+orgId+'/campaigns','lead-list-picker'],enabled:canPickCampaign,
    queryFn:({signal})=>readDirectory<{id:number;name:string;parent_id?:number|null;archived_at?:string|null}>('/api/v1/organizations/'+orgId+'/campaigns',signal)})
  const liveCampaigns=(campaigns.data??[]).filter(item=>!item.archived_at)
  const byName=(a:{name:string},b:{name:string})=>a.name.localeCompare(b.name)
  const campaignParents=liveCampaigns.filter(item=>!item.parent_id).sort(byName)
  const campaignGroups=liveCampaigns.filter(item=>item.parent_id).sort(byName)
  async function setCampaign(row:List,value:string) {
    setAssigning(row.id)
    try {
      await apiRequest(base+'/'+row.id+'/campaign',{method:'PUT',body:JSON.stringify({campaign_id:value===''?null:Number(value)})})
      await changed(value===''?row.name+' removed from its campaign':row.name+' assigned to a campaign')
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not change the campaign') }
    finally { setAssigning(null) }
  }
  async function setDialOrder(row:List,order:'top'|'random') {
    setToggling(row.id)
    try {
      await apiRequest(base+'/'+row.id+'/dial-order',{method:'PUT',body:JSON.stringify({order})})
      await changed(row.name+(order==='random'?' is dialed in random order':' is dialed from the top, as uploaded'))
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not change the dial order') }
    finally { setToggling(null) }
  }
  async function setDialing(row:List,active:boolean) {
    setToggling(row.id)
    try {
      await apiRequest(base+'/'+row.id+'/active',{method:'PUT',body:JSON.stringify({active})})
      await changed(active?row.name+' is on: agents now dial from it':row.name+' is paused')
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not change the list') }
    finally { setToggling(null) }
  }
  const changed = async (message: string) => {
    await cache.invalidateQueries({ queryKey: ['register'] })
    notify(message)
  }
  const close = () => {
    setForm('')
    setEditing(null)
  }
  const definitionsUrl='/api/v1/organizations/'+orgId+'/configuration-references/custom-fields'
  const definitions=useQuery({queryKey:['register',definitionsUrl,'all'],enabled:!!list && (form==='lead'||form==='edit'),
    queryFn:({signal})=>readDirectory<{name:string;fields:Record<string,string|number>}>(definitionsUrl,signal)})
  const definitionsByKey=new Map((definitions.data??[]).map(d=>[String(d.fields.key),d]))
  const customFields:InputField[]=[...(list?.fields??[])].sort((a,b)=>Number(definitionsByKey.get(a)?.fields.position??1000)-Number(definitionsByKey.get(b)?.fields.position??1000)).map(k=>{
    const d=definitionsByKey.get(k), f=d?.fields
    return {name:'custom_'+k,label:d?.name??k,optional:f?.required!=='Yes',readOnly:f?.read_only==='Yes'&&session?.role!=='super_admin',
      type:f?.type==='Date'?'date':f?.type==='Number'?'number':f?.type==='Long text'?'multiline':
        f?.type==='Email address'?'email':f?.type==='Phone number'?'tel':f?.type==='Web address'?'url':'text',
      options:f?.type==='Yes / no'?['','Yes','No']:
        f?.type==='Choice'&&f.choices?['',...String(f.choices).split(/\r?\n/).map(s=>s.trim()).filter(Boolean)]:undefined,
      initial:editing?editing.attributes[k]??'':String(f?.default_value??'')}
  })
  async function compare() {
    try {
      const { data } = await apiRequest<Comparison>(listUrl + '/comparison')
      setResult({title:'Simulated provider comparison',summary:data.total_differences+' differences',
        rows:data.differences.map(item=>item.subject_ref+' · '+item.reason)})
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Comparison unavailable') }
  }
  if (lists.isPending) return <Skeleton label="Loading lead lists"/>
  if (lists.isError) return <ErrorState message={lists.error.message} retry={()=>void lists.refetch()}/>
  if (params.has('list') && !list) return <EmptyState title="List unavailable"><Button onClick={()=>setList(null)}>Back to Lead Lists</Button></EmptyState>
  if (form==='list'||form==='settings') return <ResourceSettingsEditor kind="list"
    id={form==='settings'?list?.id:undefined} name={list?.name}
    writable={!!editable} close={close} saved={async created=>{
      await changed('List saved')
      if(created)setList(created)
      close()
    }}/>
  const activeRows=rows.filter(row=>listStatus(row)!=='Archived')
  const activeTotal=activeRows.reduce((sum,row)=>sum+(row.summary?.leads??0),0)
  const prefs=preferences.data?.settings
  return <div className="list-workspace">
    {list && <Button className="justify-self-start" variant="quiet" onClick={()=>setList(null)}>‹ Lead Lists</Button>}
    <PageHeader title={list?.name??'Lead Lists'} description={list?
      (list.summary?.leads??0)+' leads · '+(list.summary?.campaign??'No campaign'):
      activeRows.length+' lists holding '+activeTotal+' leads.'}>
      {!list&&<Button disabled={lists.isFetching} onClick={()=>void lists.refetch()}>Refresh</Button>}
      {!list&&<Link to={prefix+'/search-lead'} className="btn btn-secondary">Search leads</Link>}
      {list&&editable&&<Button onClick={()=>setForm('settings')}>Edit</Button>}
      {editable&&<Button onClick={()=>setForm('paste')}>Paste numbers</Button>}
      {editable&&<Button onClick={()=>setForm('file')}>Import file</Button>}
      {editable&&<Button onClick={()=>setForm(list?'import':'choose-import-list')}>Import leads</Button>}
      {list&&<Button disabled={exporting} onClick={()=>void exportLeads(list)}>Export</Button>}
      {!list&&canManage&&<Button variant="primary" onClick={()=>setForm('list')}>New list</Button>}
    </PageHeader>
    {!list ? <>
      <section className="panel list-source" aria-label="Dialer source">
        <div><strong>Agents are working on</strong>
          <p className="list-note">{source.data==='bots'?'Bot calls only: agents take the calls the bots transfer to them. Lead files are not dialed.'
            :source.data==='both'?'Bot calls and lead files: bots call, connected people go to agents, and lead lists switched on are dialed as well.'
            :'Lead files only: agents dial the lists that are switched on. Bots are not connected yet, so bot calls start only when they are.'}</p></div>
        <div className="list-source-options" role="group" aria-label="Dialer source">
          {([['bots','Bot calls'],['lead_files','Lead files'],['both','Both']] as const).map(([value,label])=>
            <Button key={value} aria-pressed={source.data===value} variant={source.data===value?'primary':'secondary'}
              disabled={!canManage||savingSource||source.isPending} onClick={()=>void chooseSource(value)}>{label}</Button>)}
        </div>
      </section>
      <RegisterSummary metrics={[{label:'Lists',value:activeRows.length},{label:'Enabled',value:activeRows.filter(row=>listStatus(row)==='Enabled').length},
        {label:'Leads',value:activeTotal},{label:'Lists dialing',value:activeRows.filter(row=>row.summary?.active!==false).length}]}/>
      <DataTable title="Lists" rows={rows} rowId={row=>row.id} pageSize={25} empty="No lead lists"
        searchPlaceholder="Search list, description or campaign" searchValue={row=>[row.name,row.summary?.description,row.summary?.campaign].join(' ')}
        filter={{label:'Status',segmented:true,options:['Enabled','Disabled','Archived'].map(value=>({value,label:value})),match:(row,value)=>listStatus(row)===value}}
        initialSort={{id:'name',direction:'asc'}} actionLabel={row=>row.name}
        columns={[
          {id:'id',label:'List ID',value:row=>row.id,render:row=><Button className="text-link" variant="quiet" onClick={()=>setList(row)}>{row.id}</Button>},
          {id:'name',label:'List name',value:row=>row.name},
          {id:'description',label:'Description',value:row=>row.summary?.description??'—'},
          {id:'leads',label:'Leads count',value:row=>row.summary?.leads??0},
          {id:'call_time',label:'Call time',value:row=>row.summary?.call_time??'campaign'},
          {id:'active',label:'Active',value:row=>row.summary?.active!==false?'Y':'N',render:row=><label className="checkbox-row">
            <input type="checkbox" aria-label={'Dial from '+row.name} checked={row.summary?.active!==false}
              disabled={!canManage||listStatus(row)==='Archived'||toggling===row.id} onChange={event=>void setDialing(row,event.target.checked)}/>
            {' '}{row.summary?.active!==false?'Y':'N'}</label>},
          {id:'dial_order',label:'Dial order',value:row=>row.summary?.dial_order==='random'?'Random':'Top to bottom',render:row=><select aria-label={'Dial order for '+row.name}
            value={row.summary?.dial_order??'top'} disabled={!canManage||listStatus(row)==='Archived'||toggling===row.id} onChange={event=>void setDialOrder(row,event.target.value as 'top'|'random')}>
            <option value="top">Top to bottom</option><option value="random">Random</option></select>},
          {id:'consent',label:'Consent',value:row=>row.summary?.consent?.attested?'Attested':'Not attested',render:row=><span className="nowrap">
            {row.summary?.consent?.attested?<span title={row.summary.consent.evidence??''}>Attested</span>:'Not attested'}
            {isSuperAdmin&&listStatus(row)!=='Archived'&&<>{' '}<Button className="text-link" variant="quiet" disabled={toggling===row.id} onClick={()=>{setConsentEvidence(row.summary?.consent?.evidence??'');setConsentFor(row)}}>{row.summary?.consent?.attested?'CHANGE':'ATTEST'}</Button></>}
          </span>},
          {id:'last_call',label:'Last call date',value:row=>row.summary?.last_call_at??'',render:row=>row.summary?.last_call_at?new Date(row.summary.last_call_at).toLocaleString():'—'},
          {id:'campaign',label:'Campaign',value:row=>row.summary?.campaign??'Not on a campaign',render:row=>canPickCampaign&&listStatus(row)!=='Archived'?
            <select aria-label={'Campaign for '+row.name} value={row.summary?.campaign_id??''} disabled={assigning===row.id||campaigns.isPending}
              onChange={event=>void setCampaign(row,event.target.value)}>
              <option value="">Not on a campaign</option>
              {campaignParents.map(parent=><optgroup key={parent.id} label={parent.name}>
                <option value={parent.id}>{parent.name} (whole campaign)</option>
                {campaignGroups.filter(group=>group.parent_id===parent.id).map(group=><option key={group.id} value={group.id}>{parent.name} › {group.name}</option>)}
              </optgroup>)}
            </select>:(row.summary?.campaign??'Not on a campaign')},
          {id:'modify',label:'Modify',value:()=>'',render:row=>canManage&&listStatus(row)!=='Archived'?<Button className="text-link nowrap" variant="quiet" onClick={()=>{setList(row);setForm('settings')}}>MODIFY</Button>:<Button className="text-link" variant="quiet" onClick={()=>setList(row)}>VIEW</Button>},
          {id:'download',label:'Download',value:()=>'',render:row=><button type="button" className="icon-btn" aria-label={'Download leads of '+row.name} title="Download leads (CSV)"
            disabled={exporting} onClick={()=>void exportLeads(row)}><Download aria-hidden="true" size={16}/></button>},
        ]} actions={row=><>
          <Button onClick={()=>setList(row)}>Open</Button>
          {canManage&&listStatus(row)!=='Archived'&&<>
            <Button onClick={()=>{setList(row);setForm('settings')}}>Edit</Button>
            <Button onClick={()=>{setList(row);setForm('import')}}>Import leads into this list</Button>
            <Button onClick={()=>{setList(row);setForm('archiveList')}}>Archive list…</Button>
          </>}
          {canManage&&<Button variant="danger" onClick={()=>{setList(row);setForm('deleteList')}}>Delete list…</Button>}
          <Button disabled={exporting} onClick={()=>void exportLeads(row)}>Export leads</Button>
        </>}/>
      <p className="list-note">Tick Dialing to switch a list on: active agents are handed its numbers one at a time. Sales counters require a campaign-level dialer feed.</p>
    </> : <>
      {list.summary?.description&&<p className="list-note">{list.summary.description}</p>}
      <Tabs label="Lead list details" value={tab} onChange={setTab}
        tabs={[{id:'Overview',label:'Overview'},{id:'Leads',label:'Leads · '+(list.summary?.leads??0)},
          {id:'Statistics',label:'Statuses & counts'},{id:'Settings',label:'Modify list'},{id:'Reset',label:'Reset'}]}/>
      {tab==='Overview'&&<>
        <RegisterSummary metrics={[{label:'Total leads',value:list.summary?.leads??0},{label:'Dialled',value:'—'},
          {label:'Remaining',value:'—'},{label:'Sales',value:'—'}]}/>
        {preferences.isError?<ErrorState message={preferences.error.message} retry={()=>void preferences.refetch()}/>:preferences.isPending?<Skeleton/>:
        <div className="list-detail-panels">
          {Object.entries({
            'List information': {Status:listStatus(list),Campaign:list.summary?.campaign??'Not on a campaign','Bought on':prefs?.bought_on??'—',
              'Total cost':prefs?.total_cost_cents===undefined?'—':String(prefs.total_cost_cents)+' cents','Expires':prefs?.expires_on??'Never'},
            'Calling rules': {'Timezone from':prefs?.timezone_from??prefs?.timezone??'—',
              'Calling window':prefs?.opens?String(prefs.opens)+'–'+String(prefs.closes)+' '+String(prefs.timezone):'Use campaign window',
              'Caller ID override':prefs?.caller_id??'Use campaign caller ID','Dial order':prefs?.dial_order??0},
          }).map(([title,facts])=><section className="panel list-detail-panel" key={title}><h2>{title}</h2>
            <dl>{Object.entries(facts).map(([label,value])=><div key={label}><dt>{label}</dt><dd>{String(value)}</dd></div>)}</dl>
          </section>)}
        </div>}
        {listStatus(list)!=='Archived'&&<Button className="justify-self-start" onClick={()=>void compare()}>Compare fixture</Button>}
      </>}
      {tab==='Statistics'&&<ListStatistics base={listUrl+'/vicidial'}/>}
      {tab==='Settings'&&<ListSettings base={listUrl+'/vicidial'} writable={!!editable}/>}
      {tab==='Reset'&&<ListReset base={listUrl+'/vicidial'} writable={!!editable}/>}
      {tab==='Leads'&&<>
          {editable&&<Button className="justify-self-start" onClick={()=>setForm('lead')}>Add record</Button>}
          <Register<Lead>
            title="Lead records"
            url={listUrl + '/records' + (listStatus(list)==='Archived'?'?include_archived=1':'')}
            empty="No lead records"
            columns={[
              { id: 'subject', label: 'Subject', value: (r) => r.subject_ref },
              { id: 'source', label: 'Provenance', value: (r) => r.provenance },
              ...list.fields.map((k) => ({ id: k, label: k, value: (r: Lead) => r.attributes[k] ?? '—' })),
            ]}
            actions={
              editable
                ? (r) => (
                    <>
                      <Button
                        onClick={() => {
                          setEditing(r)
                          setForm('edit')
                        }}
                      >
                        Edit
                      </Button>
                      <Button
                        onClick={() => {
                          setEditing(r)
                          setForm('archive')
                        }}
                      >
                        Archive
                      </Button>
                    </>
                  )
                : undefined
            }
          />
      </>}
    </>}
      {(form === 'lead' || form === 'edit') && (definitions.isPending?<Skeleton/>:definitions.isError?
        <ErrorState message={definitions.error.message} retry={()=>void definitions.refetch()}/>:(
        <ActionForm
          title={editing ? 'Edit lead' : 'Add lead'}
          fields={[
            ...(editing ? [] : [{ name: 'subject_ref', label: 'Synthetic subject reference' }]),
            ...customFields,
          ]}
          schema={editing ? z.object({}) : z.object({ subject_ref: subject })}
          onClose={close}
          onSave={async (v) => {
            const attributes = Object.fromEntries(
              (list?.fields ?? []).filter((k) => Boolean(v['custom_' + k])).map((k) => [k, v['custom_' + k]]),
            )
            try {await apiRequest(listUrl + '/records' + (editing ? '/' + editing.id : ''), {
              method: editing ? 'PATCH' : 'POST',
              body: JSON.stringify(
                editing ? { attributes } : { attributes, subject_ref: v.subject_ref, provenance: 'operator' },
              ),
            })}catch(e){if(e instanceof ApiError)throw new ApiError(e.status,e.message,e.requestId,Object.fromEntries(
              Object.entries(e.fields).map(([key,msg])=>[key.replace(/^attributes\./,'custom_'),msg])));throw e}
            await changed('Lead saved')
          }}
        />
      ))}
      {consentFor&&<Modal title={'Consent for '+consentFor.name} onClose={()=>{if(toggling===null)setConsentFor(null)}}>
        <form onSubmit={event=>{event.preventDefault();void saveConsent(consentFor,true)}}>
          <p>By attesting, you confirm that the people on this list agreed to be called, and where that agreement is kept. The dialer will then call real numbers from this list. Do Not Call, suppression and calling hours still apply to every number. This is recorded under your name.</p>
          <Field label="Where the consent is kept (file, form or contract reference)"><input required minLength={5} maxLength={200} value={consentEvidence} onChange={e=>setConsentEvidence(e.target.value)}/></Field>
          <div className="form-actions">
            <Button type="submit" variant="primary" disabled={toggling!==null||consentEvidence.trim().length<5}>Attest consent</Button>
            {consentFor.summary?.consent?.attested&&<Button type="button" variant="danger" disabled={toggling!==null} onClick={()=>void saveConsent(consentFor,false)}>Withdraw attestation</Button>}
            <Button type="button" onClick={()=>setConsentFor(null)}>Cancel</Button>
          </div>
        </form>
      </Modal>}
      {form === 'choose-lead-list' && <Modal title="Add a new lead" onClose={close}>
        {activeRows.length ? <label className="field">Add the lead to list<select defaultValue="" onChange={event=>{
            const target=activeRows.find(item=>item.id===Number(event.target.value))
            if(target){setList(target);setForm('lead')}
          }}><option value="">Choose a list</option>{activeRows.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}</select></label>
          : <><p>Create a list before adding a lead.</p><Button onClick={()=>setForm('list')}>New list</Button></>}
      </Modal>}
      {form === 'choose-import-list' && <Modal title="Import leads" onClose={close}>
        {activeRows.length ? <label className="field">Destination list<select defaultValue="" onChange={event=>{
            const target=activeRows.find(item=>item.id===Number(event.target.value))
            if(target){setList(target);setForm('import')}
          }}><option value="">Choose a list</option>{activeRows.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}</select></label>
          : <><p>Create a destination list before importing leads.</p><Button onClick={()=>setForm('list')}>New list</Button></>}
      </Modal>}
      {(form==='paste'||form==='file')&&<BulkLoad kind={form} base={base} lists={activeRows.map(row=>({id:row.id,name:row.name}))} initialList={list?.id}
        onClose={close} onDone={()=>void changed('Numbers loaded')}/>}
      {form==='import'&&list&&<LeadImport url={listUrl+'/imports'} close={close} saved={()=>changed('Leads imported')}/>}
      {(form === 'archive' || form === 'archiveList') && (
        <ActionForm
          title={form === 'archiveList' ? 'Archive this list?' : 'Archive this record?'}
          fields={[]}
          submitLabel="Archive"
          schema={z.object({})}
          onClose={close}
          onSave={async () => {
            await apiRequest(form === 'archiveList' ? listUrl : listUrl + '/records/' + editing?.id, {
              method: 'DELETE',
            })
            if (form === 'archiveList') setList(null)
            await changed('Archived')
          }}
        />
      )}
      {form === 'deleteList' && list && (
        <ActionForm
          title={'Delete the list ' + (list.name || '#' + list.id) + ' for good?'}
          description={'This removes the list and its ' + (list.summary?.leads ?? 'all') + ' leads, with their callbacks and dispositions. It cannot be undone. A list that is switched on (Active) cannot be deleted. Type DELETE to confirm.'}
          fields={[{ name: 'confirm', label: 'Type DELETE' }]}
          submitLabel="Delete list"
          schema={z.object({ confirm: z.literal('DELETE', { message: 'Type DELETE in capital letters.' }) })}
          onClose={close}
          onSave={async (values) => {
            await apiRequest(listUrl + '/permanent', { method: 'DELETE', body: JSON.stringify({ confirm: values.confirm }) })
            setList(null)
            await changed('List deleted')
          }}
        />
      )}
      {result && (
        <Modal title={result.title} onClose={() => setResult(null)}>
          <p>{result.summary}</p>
          {result.rows.length > 0 && (
            <ul>
              {result.rows.map((s, i) => (
                <li key={i}>{s}</li>
              ))}
            </ul>
          )}
        </Modal>
      )}
    </div>
}
function LeadImport({url,close,saved}:{url:string;close:()=>void;saved:()=>Promise<void>}) {
  const [csv,setCsv]=useState('')
  const [report,setReport]=useState<ImportReport|null>(null)
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  async function submit(mode:'preview'|'apply') {
    setBusy(true)
    setError('')
    try {
      const {data}=await apiRequest<ImportReport>(url,{method:'POST',body:JSON.stringify({mode,csv,provenance:'authorized-import'})})
      setReport(data)
      if(data.applied)await saved()
    } catch(cause) {setError(cause instanceof Error?cause.message:'Could not import leads')}
    finally {setBusy(false)}
  }
  return <Modal title="Import leads" onClose={()=>{if(!busy)close()}}>
    <form className="grid gap-3" onSubmit={event=>{event.preventDefault();void submit(report?'apply':'preview')}}>
      {!report?<><p>Start the CSV with subject_ref, followed by the list’s declared field names.</p>
        <Field label="CSV file"><input type="file" accept=".csv,text/csv" disabled={busy} onChange={async event=>{
          const file=event.target.files?.[0]
          if(!file)return
          if(file.size>65536){setError('Choose a CSV under 64 KiB.');return}
          try {setCsv(await file.text());setError('')} catch {setError('Could not read the CSV.')}
        }}/></Field>
        <Field label="CSV data"><textarea required maxLength={65536} rows={6} disabled={busy} value={csv} onChange={e=>setCsv(e.target.value)}/></Field></>:
      <><p role="status">{report.applied?'Import complete · ':''}{report.accepted} accepted · {report.duplicates} duplicates · {report.quarantined.length} quarantined</p>
        {report.quarantined.length>0&&<ul>{report.quarantined.map(row=><li key={row.row}>Row {row.row} · {row.reason}</li>)}</ul>}</>}
      {error&&<ErrorState message={error}/>}
      <div className="actions"><Button disabled={busy} onClick={close}>{report?.applied?'Close':'Cancel'}</Button>
        {report&&!report.applied&&<Button disabled={busy} onClick={()=>setReport(null)}>Back</Button>}
        {!report?.applied&&<Button type="submit" variant="primary" disabled={busy||!csv.trim()||(report?.accepted===0)}>{report?'Apply import':'Preview import'}</Button>}
      </div>
    </form>
  </Modal>
}
export default [
  {
    path: '/leads',
    title: 'Show Lists',
    group: 'Lists',
    icon: ClipboardList,
    requiresOrg: true,
    authenticated: true,
    permission: 'leads.read',
    Component: Leads,
  },
  { path: '/lists/add', title: 'Add A New List', group: 'Lists', icon: ListPlus, requiresOrg: true, authenticated: true, permission: 'leads.manage' as const,
    Component: () => <Navigate to={(useLocation().pathname.startsWith('/tools/') ? '/tools' : '/admin') + '/leads?action=new-list'} replace /> },
  { path: '/lists/load-leads', title: 'Add Lead', group: 'Lists', icon: Upload, requiresOrg: true, authenticated: true, permission: 'leads.manage' as const, Component: LeadLoader },
] satisfies WorkspacePage[]
