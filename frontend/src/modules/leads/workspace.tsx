import { createPortal } from 'react-dom'
import { useEffect, useRef, useState } from 'react'
import { ResourceSettingsEditor } from '../ResourceSettingsEditor'
import { ClipboardList, Download, Eye, FilePlus2, ListPlus, MoreHorizontal, Pencil, Trash2 } from 'lucide-react'
import { z } from 'zod'
import { useQueryClient, useQuery } from '@tanstack/react-query'
import { Navigate, useLocation, useSearchParams } from 'react-router-dom'
import { readDirectory } from '../organizations/directory'
import { ActionForm, Register, type InputField } from '../RegisterTools'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import '../call-times/call-times.css'
import { DataTable } from '../../DataTable'
import { downloadInventory } from '../inventory-csv'
import { ListReset, ListSettings, ListStatistics } from './ListVicidialPanels'
import { BulkLoad } from './BulkLoad'
import { AddLead } from './AddLead'
import '../list-register.css'
import type { WorkspacePage } from '../../workspace-types'

interface List {
  summary?:{consent?:{attested:boolean;evidence:string|null;attested_at:string|null};dial_order?:'top'|'random';campaign_id?:number|null;vendor?:string|null;vendor_id?:number|null;leads:number;active:boolean|null;timezone:string|null;campaign:string|null;archived:boolean;description:string|null;timezone_from:string|null;call_time?:string;last_call_at?:string|null;dialed?:number}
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
/** A list's actions behind one "…" button: a small menu that closes on a pick, a click outside, Escape or scrolling. */
function ListActions({ name, items }: { name: string; items: { label: string; icon: typeof Eye; danger?: boolean; disabled?: boolean; run: () => void }[] }) {
  const button = useRef<HTMLButtonElement>(null)
  const [at, setAt] = useState<{ top: number; right: number } | null>(null)
  useEffect(() => {
    if (!at) return
    const close = () => setAt(null)
    const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') { close(); button.current?.focus() } }
    const away = (event: MouseEvent) => { if (!(event.target as Element).closest('.ll-menu, .ll-more')) close() }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', escape)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', escape); window.removeEventListener('scroll', close, true); window.removeEventListener('resize', close) }
  }, [at])
  return <>
    <button ref={button} type="button" className="ll-more" aria-haspopup="menu" aria-expanded={!!at} aria-label={'Actions for ' + name} title="Actions"
      onClick={() => { const r = button.current?.getBoundingClientRect(); setAt(at || !r ? null : { top: r.bottom + 4, right: window.innerWidth - r.right }) }}>
      <MoreHorizontal aria-hidden="true" />
    </button>
    {at && createPortal(<div className="ll-menu" role="menu" aria-label={'Actions for ' + name} style={{ top: at.top, right: at.right }}>
      {items.map(item => <button key={item.label} type="button" role="menuitem" className={item.danger ? 'danger' : undefined} disabled={item.disabled}
        onClick={() => { setAt(null); item.run() }}><item.icon aria-hidden="true" />{item.label}</button>)}
    </div>, document.body)}
  </>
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
    if (action === 'new-lead') setForm(list ? 'lead' : 'choose-lead-list')
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [action, lists.isSuccess])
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
  // Delete asks once, in a plain "are you sure" popup, without leaving the list of lists.
  const [deleting,setDeleting]=useState<List|null>(null)
  const [deleteBusy,setDeleteBusy]=useState(false)
  const [deleteError,setDeleteError]=useState('')
  async function deleteList(row:List) {
    setDeleteBusy(true); setDeleteError('')
    try {
      await apiRequest(base+'/'+row.id+'/permanent',{method:'DELETE',body:JSON.stringify({confirm:'DELETE'})})
      setDeleting(null)
      if(list?.id===row.id)setList(null)
      await changed(row.name+' deleted')
    } catch (cause) { setDeleteError(cause instanceof Error ? cause.message : 'The list could not be deleted.') }
    finally { setDeleteBusy(false) }
  }
  const [toggling,setToggling]=useState<number|null>(null)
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
  // A KPI card per campaign: its lists (a user group's list counts under its campaign); a click shows only that campaign's lists.
  const [campaignPick,setCampaignPick]=useState('')
  const campaignOf=(row:List):{key:string;name:string}=>{
    const id=row.summary?.campaign_id
    if(id===null||id===undefined)return{key:'none',name:'No campaign'}
    const own=liveCampaigns.find(item=>item.id===id)
    const top=own?.parent_id?liveCampaigns.find(item=>item.id===own.parent_id)??own:own
    return top?{key:String(top.id),name:top.name}:{key:'name:'+(row.summary?.campaign??id),name:row.summary?.campaign??'Campaign '+id}
  }
  const [vendoring,setVendoring]=useState<number|null>(null)
  const canPickVendor=!!canManage&&session?.permissions.includes('leads.read')===true
  const vendors=useQuery({queryKey:['preference-directory','/api/v1/organizations/'+orgId+'/configuration/lead-vendors'],enabled:canPickVendor,
    queryFn:({signal})=>readDirectory<{id:number;name:string;archived_at?:string|null}>('/api/v1/organizations/'+orgId+'/configuration/lead-vendors',signal)})
  const liveVendors=(vendors.data??[]).filter(item=>!item.archived_at).sort(byName)
  async function setVendor(row:List,value:string) {
    setVendoring(row.id)
    try {
      await apiRequest(base+'/'+row.id+'/vendor',{method:'PUT',body:JSON.stringify({vendor_id:value===''?null:Number(value)})})
      await changed(value===''?row.name+' is no longer linked to a vendor':row.name+' linked to its vendor')
    } catch (cause) { notify(cause instanceof Error ? cause.message : 'Could not change the vendor') }
    finally { setVendoring(null) }
  }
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
  const dialingCount=activeRows.filter(row=>row.summary?.active!==false).length
  const count=(n:number,one:string,many:string)=>n.toLocaleString()+' '+(n===1?one:many)
  type CampaignCard={key:string;name:string;lists:number;leads:number;dialed:number;dialing:number}
  const cardMap=new Map<string,CampaignCard>()
  for(const row of activeRows){
    const {key,name}=campaignOf(row)
    const card=cardMap.get(key)??{key,name,lists:0,leads:0,dialed:0,dialing:0}
    card.lists++;card.leads+=row.summary?.leads??0;card.dialed+=row.summary?.dialed??0;if(row.summary?.active!==false)card.dialing++
    cardMap.set(key,card)
  }
  const campaignCards=[...cardMap.values()].sort((a,b)=>a.key==='none'?1:b.key==='none'?-1:a.name.localeCompare(b.name))
  const picked=campaignCards.some(card=>card.key===campaignPick)?campaignPick:''
  const shownRows=picked?rows.filter(row=>campaignOf(row).key===picked):rows
  const percent=(part:number,whole:number)=>whole>0?Math.min(100,Math.round(part/whole*100)):0
  const kpiCard=(card:CampaignCard,all=false)=>{
    const on=all?picked==='':picked===card.key
    return <button key={card.key} type="button" className={'ll-kpi'+(on?' on':'')} aria-pressed={on}
      title={all?'Show the lists of every campaign':'Show only the lists of '+card.name}
      onClick={()=>setCampaignPick(all||on?'':card.key)}>
      <span className="ll-kpi-name">{card.name}</span>
      <span className="ll-kpi-value"><b>{card.leads.toLocaleString()}</b> leads</span>
      <span className="ll-kpi-bar" aria-hidden="true"><i style={{width:percent(card.dialed,card.leads)+'%'}}/></span>
      <span className="ll-kpi-meta">{count(card.lists,'list','lists')} · {card.dialing} dialing · {percent(card.dialed,card.leads)}% dialed</span>
    </button>
  }
  const prefs=preferences.data?.settings
  return <div className="list-workspace">
    {list && <Button className="justify-self-start" variant="quiet" onClick={()=>setList(null)}>‹ Lead Lists</Button>}
    <PageHeader title={list?.name??'Lead Lists'} description={list?
      (list.summary?.leads??0)+' leads · '+(list.summary?.campaign??'No campaign'):
      count(activeRows.length,'list','lists')+' · '+count(activeTotal,'lead','leads')+' · '+dialingCount+' dialing'}>
      {list&&editable&&<Button onClick={()=>setForm('settings')}>Edit</Button>}
      {editable&&<Button onClick={()=>setForm('paste')}>Paste numbers</Button>}
      {editable&&<Button onClick={()=>setForm('file')}>Import file</Button>}
      {list&&<Button disabled={exporting} onClick={()=>void exportLeads(list)}>Export</Button>}
    </PageHeader>
    {!list&&campaignCards.length>0&&<div className="ll-kpis" role="group" aria-label="Lists by campaign">
      {kpiCard({key:'',name:'All campaigns',lists:activeRows.length,leads:activeTotal,dialed:activeRows.reduce((sum,row)=>sum+(row.summary?.dialed??0),0),dialing:dialingCount},true)}
      {campaignCards.map(card=>kpiCard(card))}
    </div>}
    {!list ? <div className="ll-merged">
      <section className="panel list-source" aria-label="Dialer source">
        <div><strong>Agents work on</strong>
          <p className="list-note">{source.data==='bots'?'Calls the bots transfer to them. Lead lists are not dialed.'
            :source.data==='both'?'Bot transfers, and the lead lists switched on below.'
            :'The lead lists switched on below.'}</p></div>
        <div className="list-source-options" role="group" aria-label="Dialer source">
          {([['bots','Bot calls'],['lead_files','Lead files'],['both','Both']] as const).map(([value,label])=>
            <Button key={value} aria-pressed={source.data===value} variant={source.data===value?'primary':'secondary'}
              disabled={!canManage||savingSource||source.isPending} onClick={()=>void chooseSource(value)}>{label}</Button>)}
        </div>
      </section>
      <DataTable title="Lists" className="ll-table" rows={shownRows} rowId={row=>row.id} pageSize={25} empty="No lead lists"
        searchPlaceholder="Search list, description or campaign" searchValue={row=>[row.name,row.summary?.description,row.summary?.campaign].join(' ')}
        initialFilter="Active" filter={{label:'Status',segmented:true,options:['Active','Enabled','Disabled','Archived'].map(value=>({value,label:value})),match:(row,value)=>value==='Active'?listStatus(row)!=='Archived':listStatus(row)===value}}
        initialSort={{id:'id',direction:'asc'}} actionLabel={row=>row.name}
        columns={[
          {id:'id',label:'List',value:row=>row.id,render:row=><button type="button" className="ll-name" title={'Open '+row.name+(row.summary?.description?'\n'+row.summary.description:'')} onClick={()=>setList(row)}>
            <span className="ll-id">#{row.id}</span><span><b>{row.name}</b>
              <small>{[row.summary?.last_call_at?'Last call '+new Date(row.summary.last_call_at).toLocaleString(undefined,{day:'numeric',month:'short',hour:'numeric',minute:'2-digit'}):'Not called yet',
                row.summary?.call_time&&row.summary.call_time!=='campaign'?'Calls '+row.summary.call_time:null,row.summary?.description].filter(Boolean).join(' · ')}</small></span></button>},
          {id:'leads',label:'Leads dialed',value:row=>row.summary?.leads??0,render:row=>{const dialed=row.summary?.dialed??0,total=row.summary?.leads??0
            const percent=total>0?Math.min(100,Math.round(dialed/total*100)):0
            return <span className="ll-progress" title={dialed.toLocaleString()+' of '+total.toLocaleString()+' leads have been called'}>
              <span><b>{dialed.toLocaleString()}</b> / {total.toLocaleString()}<small>{total>0?percent+'%':''}</small></span>
              <i aria-hidden="true"><i style={{width:percent+'%'}}/></i></span>}},
          {id:'active',label:'Dialing',value:row=>row.summary?.active!==false?'Y':'N',render:row=><div className="ll-stack">
            <label className={'ll-switch'+(row.summary?.active!==false?' on':'')} title={row.summary?.active!==false?'Agents dial from this list':'This list is paused'}>
              <input type="checkbox" role="switch" aria-label={'Dial from '+row.name} checked={row.summary?.active!==false}
                disabled={!canManage||listStatus(row)==='Archived'||toggling===row.id} onChange={event=>void setDialing(row,event.target.checked)}/>
              <i aria-hidden="true"/><span>{row.summary?.active!==false?'On':'Paused'}</span></label>
            <select className="ll-subselect" aria-label={'Dial order for '+row.name} title="Dial order"
              value={row.summary?.dial_order??'top'} disabled={!canManage||listStatus(row)==='Archived'||toggling===row.id} onChange={event=>void setDialOrder(row,event.target.value as 'top'|'random')}>
              <option value="top">In order</option><option value="random">Random</option></select></div>},
          {id:'campaign',label:'Campaign · group · vendor',value:row=>row.summary?.campaign??'Not on a campaign',render:row=>{const open=listStatus(row)!=='Archived'
            // The list's campaign, and under it a user group of that campaign only (or the whole campaign).
            const chosen=liveCampaigns.find(item=>item.id===row.summary?.campaign_id)
            const parentId=chosen?(chosen.parent_id??chosen.id):null
            const groups=parentId===null?[]:campaignGroups.filter(group=>group.parent_id===parentId)
            const busy=assigning===row.id||campaigns.isPending
            return <div className="ll-stack">
              {canPickCampaign&&open?<select aria-label={'Campaign for '+row.name} value={parentId??''} disabled={busy}
                onChange={event=>void setCampaign(row,event.target.value)}>
                <option value="">No campaign</option>
                {campaignParents.map(parent=><option key={parent.id} value={parent.id}>{parent.name}</option>)}
              </select>:<span>{row.summary?.campaign??<span className="muted">No campaign</span>}</span>}
              <span className="ll-subrow">
                {canPickCampaign&&open&&parentId!==null&&<select className="ll-subselect" aria-label={'User group for '+row.name} title="User group"
                  value={chosen?.parent_id?chosen.id:''} disabled={busy||groups.length===0} onChange={event=>void setCampaign(row,event.target.value||String(parentId))}>
                  <option value="">{groups.length?'All groups':'No groups'}</option>
                  {groups.map(group=><option key={group.id} value={group.id}>{group.name}</option>)}
                </select>}
                {canPickVendor&&open?<select className="ll-subselect" aria-label={'Lead vendor for '+row.name} title="Lead vendor" value={row.summary?.vendor_id??''} disabled={vendoring===row.id||vendors.isPending}
                  onChange={event=>void setVendor(row,event.target.value)}>
                  <option value="">No vendor</option>
                  {liveVendors.map(vendor=><option key={vendor.id} value={vendor.id}>{vendor.name}</option>)}
                </select>:<small className="muted">{row.summary?.vendor??'No vendor'}</small>}
              </span>
            </div>}},
          {id:'actions',label:'Actions',sortable:false,value:()=>'',render:row=><ListActions name={row.name} items={[
            {label:'Open list',icon:Eye,run:()=>setList(row)},
            ...(canManage&&listStatus(row)!=='Archived'?[{label:'Edit settings',icon:Pencil,run:()=>{setList(row);setForm('settings')}}]:[]),
            {label:exporting?'Exporting…':'Export leads',icon:Download,disabled:exporting,run:()=>void exportLeads(row)},
            ...(canManage?[{label:'Delete list',icon:Trash2,danger:true,run:()=>{setDeleteError('');setDeleting(row)}}]:[]),
          ]}/>},
        ]}/>
    </div> : <>
      {list.summary?.description&&<p className="list-note">{list.summary.description}</p>}
      <Tabs label="Lead list details" value={tab} onChange={setTab}
        tabs={[{id:'Overview',label:'Overview'},{id:'Leads',label:'Leads · '+(list.summary?.leads??0)},
          {id:'Statistics',label:'Statuses & counts'},{id:'Settings',label:'Modify list'},{id:'Reset',label:'Reset'}]}/>
      {tab==='Overview'&&<>
        <RegisterSummary metrics={[{label:'Total leads',value:list.summary?.leads??0},{label:'Dialled',value:list.summary?.dialed??0},
          {label:'Remaining',value:Math.max(0,(list.summary?.leads??0)-(list.summary?.dialed??0))},{label:'Sales',value:'—'}]}/>
        {preferences.isError?<ErrorState message={preferences.error.message} retry={()=>void preferences.refetch()}/>:preferences.isPending?<Skeleton/>:
        <div className="list-detail-panels">
          {Object.entries({
            'List information': {Status:listStatus(list),Campaign:list.summary?.campaign??'Not on a campaign','Lead vendor':list.summary?.vendor??'No vendor','Bought on':prefs?.bought_on??'—',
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
      {(form === 'lead' || form === 'choose-lead-list') && <Modal title="Add a new lead" onClose={close}>
        <AddLead bare initialList={list?.id} onDone={() => void lists.refetch()} />
      </Modal>}
      {form === 'edit' && (definitions.isPending?<Skeleton/>:definitions.isError?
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
      {(form==='paste'||form==='file')&&<BulkLoad kind={form} base={base} lists={activeRows.map(row=>({id:row.id,name:row.name}))} initialList={list?.id}
        onClose={close} onDone={()=>void changed('Numbers loaded')}/>}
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
      {deleting && (
        <Modal title="Delete this list?" onClose={() => { if (!deleteBusy) setDeleting(null) }}>
          <div className="ll-confirm">
            <p>Are you sure you want to delete <b>{deleting.name || '#' + deleting.id}</b>? Its {(deleting.summary?.leads ?? 0).toLocaleString()} leads, with their callbacks and dispositions, are removed for good. This cannot be undone.</p>
            {deleteError && <p className="ll-confirm-error" role="alert">{deleteError}</p>}
            <div className="actions">
              <Button disabled={deleteBusy} onClick={() => setDeleting(null)}>Cancel</Button>
              <Button variant="danger" disabled={deleteBusy} onClick={() => void deleteList(deleting)}>{deleteBusy ? 'Deleting…' : 'Delete'}</Button>
            </div>
          </div>
        </Modal>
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
] satisfies WorkspacePage[]
