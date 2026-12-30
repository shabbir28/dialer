import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { z } from 'zod'
import definitions from '../../../../backend/resources/configuration-catalog.json'
import { Button, EmptyState, ErrorState, PageHeader, RegisterSummary, Skeleton, Status } from '../../ui'
import { DataTable, type Column } from '../../DataTable'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { ActionForm, type InputField, type FormValues } from '../RegisterTools'
import { readDirectory } from '../organizations/directory'
import { downloadInventory } from '../inventory-csv'
import { ExtensionImport } from './ExtensionImport'
import { nextExtensionNumber } from './nextExtensionNumber'
import { RecordForm, Review, type RecordRow } from './workspace'
import { SipHeaderRows, TrunkConditions, TrunkRehearsal, normalizeTrunkConditions, type TrunkCondition } from './TrunkTools'
import { useTrunkPing } from './TrunkLivePing'
import { TrunkHealthPanel, latencyLabel, type TrunkHealthData } from './TrunkHealthPanel'
import '../management/outbound.css'

type Profile = { id: number; name: string; version: number; created_at?: string; fields: Record<string,string|number|TrunkCondition[]> }
type Entry = RecordRow & { profile?: Profile }
type Kind = 'carrier' | 'endpoint'
type Mode = 'create' | 'edit' | 'duplicate'

const configuredStatus = (entry:Entry) => {
  if(entry.archived_at)return 'Archived'
  if (!entry.profile) return 'Unconfigured'
  const status=entry.profile.fields.status
  return status==='ready'?'Active':status==='Active'?'Enabled':status==='draining'?'Draining':'Disabled'
}
const hostname = (entry: Entry) => {
  const fields=entry.profile?.fields
  return fields?.host?String(fields.host)+':'+String(fields.port??5060):'—'
}
const extensionNumber = (entry:Entry) => String(entry.profile?.fields.number ?? entry.code)
const profileValue = (entry:Entry,key:string) => {
  const value=entry.profile?.fields[key]
  return typeof value==='number'?value:typeof value==='string'?value:'—'
}
const profileDate = new Intl.DateTimeFormat('en',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'})

const trunkPanels:Record<string,Record<string,string[]>>={
  Connection:{Identity:['name','status','driver','peer','code','provider_key'],Connection:['host','port','transport'],
    Authentication:['auth','auth_realm','from_domain','anonymous'],'Dialing':['tech_prefix','channel_limit','codec']},
  'Calls & caller ID':{Capacity:['used_channels','calls_per_second'], 'Caller ID':['caller_override']},
  Routing:{'Route settings':['group_id','routing_prefix','three_way'],'Routing filters':['routing_conditions']},
  Billing:{'Rate and currency':['rate_micros','currency','decimal_places'],'Billing increments':['initial_seconds','increment_seconds','rounding']},
  Advanced:{'Media settings':['dtmf','media'],'SIP headers':['sip_headers']},
}

export function OutboundInventory({kind}:{kind:Kind}){
  const {orgId,organizations,session,notify}=useWorkspace()
  const canWrite=['manager','owner'].includes(organizations.find(org=>org.id===orgId)?.role??'')&&session?.permissions.includes('carriers.manage')
  const owner=canWrite&&organizations.find(org=>org.id===orgId)?.role==='owner'
  const trunk=kind==='carrier'
  const noun=trunk?'trunk':'extension'
  const title=trunk?'SIP Trunks':'Extensions'
  const cache=useQueryClient()
  const location=useLocation()
  const prefix=location.pathname.startsWith('/tools/')?'/tools':'/admin'
  const base='/api/v1/organizations/'+orgId
  const conferenceLink=trunk&&session?.permissions.includes('inbound.read')&&
    <Link className="btn btn-secondary" to={prefix+'/conferences'}>Conferences</Link>
  const assetUrl=base+'/carrier-assets'
  const profileUrl=base+'/configuration/'+(trunk?'sip-profiles':'extension-profiles')
  const [params,setParams]=useSearchParams()
  const [importing,setImporting]=useState(false)
  const [archive,setArchive]=useState<Entry|null>(null)
  const [drafting,setDrafting]=useState<Entry|null>(null)
  const [rehearsal,setRehearsal]=useState<Entry|null>(null)
  const [lifecycle,setLifecycle]=useState<Entry|null>(null)
  const [message,setMessage]=useState('')
  const inventory=useQuery({queryKey:['registry',assetUrl],enabled:!!orgId,
    queryFn:({signal})=>readDirectory<RecordRow>(assetUrl,signal)})
  const profiles=useQuery({queryKey:['register',profileUrl,'all'],enabled:!!orgId,
    queryFn:({signal})=>readDirectory<Profile>(profileUrl,signal)})
  const health=useQuery({queryKey:['trunk-health',orgId],enabled:!!orgId&&trunk,refetchInterval:5000,
    queryFn:({signal})=>apiRequest<TrunkHealthData>(base+'/carrier-assets/health',{signal})})
  const pingCell=useTrunkPing(base,!!orgId&&trunk)
  // What the trunk's real calls say (from Trunk health below): outbound and inbound, each ok, failing or no recent call.
  const callsCell=(name:string)=>{
    const t=health.data?.data.trunks.find(item=>item.name===name)
    if(!t||(!t.outbound&&!t.inbound))return <span className="text-muted">—</span>
    const pill=(label:string,h:{state:string;reason:string}|undefined)=>h&&<span key={label} title={h.reason}>
      <Status tone={h.state==='ok'?'good':h.state==='unknown'?'neutral':'error'}>{label+(h.state==='ok'?' OK':h.state==='unknown'?' —':' failing')}</Status></span>
    return <div className="trunk-calls">{pill('Out',t.outbound)}{pill('In',t.inbound)}</div>
  }
  const live=useQuery({queryKey:['extension-presence',orgId],enabled:!!orgId&&!trunk,refetchInterval:30000,
    queryFn:({signal})=>apiRequest<{extensions:Record<string,string>}>(base+'/carrier-assets/extension-presence',{signal})})
  // The owner being signed in on the browser phone is what registers an extension; presence is what that owner is doing now.
  const liveOf=(entry:Entry)=>{const number=String(entry.profile?.fields.number??'');return number?live.data?.data.extensions[number]:undefined}
  const sipLabel=(entry:Entry)=>{const state=liveOf(entry);return state===undefined?(live.isError?'—':'Checking…'):state==='offline'?'Not registered':'Registered'}
  const presenceLabel=(entry:Entry)=>{const state=liveOf(entry);return state===undefined?(live.isError?'—':'Checking…'):({offline:'Offline',available:'Available',paused:'Paused',on_call:'On a call'} as Record<string,string>)[state]??'—'}
  const profileByCode=new Map(profiles.data?.map(profile=>[profile.fields.asset_code,profile]))
  const entries:Entry[]=(inventory.data??[]).filter(item=>item.kind===kind).map(item=>({...item,profile:profileByCode.get(item.code)}))
  const current=entries.filter(entry=>!entry.archived_at)
  const row=entries.find(item=>String(item.id)===params.get('record'))
  const view=params.get('view')
  const activeLabel=trunk?'Active':'Enabled'
  function edit(mode:Mode,row?:Entry){
    setParams(row?{record:String(row.id),view:mode}:{view:mode})
  }
  function open(row:Entry,tab?:string){
    setParams({record:String(row.id),...(tab?{view:tab}:{})})
  }
  async function refresh(){
    await Promise.all([inventory.refetch(),profiles.refetch()])
  }
  async function saved(text:string){
    await Promise.all([cache.invalidateQueries({queryKey:['registry',assetUrl]}),cache.invalidateQueries({queryKey:['register',profileUrl]}),
      cache.invalidateQueries({queryKey:['softphone',orgId]}),cache.invalidateQueries({queryKey:['softphone-lines',orgId]}),cache.invalidateQueries({queryKey:['overview']})])
    notify(text)
  }
  async function setEnabled(entry:Entry){
    if(!entry.profile)return
    setMessage('')
    try {
      const {asset_code,...fields}=entry.profile.fields
      await apiRequest(assetUrl+'/'+entry.id,{method:'PATCH',body:JSON.stringify({
        expected_profile_version:entry.profile.version,profile:{...fields,status:configuredStatus(entry)==='Enabled'?'Inactive':'Active'},
      })})
      await saved('Extension status saved')
    } catch(error){setMessage(error instanceof Error?error.message:'Could not save extension status.')}
  }
  if(inventory.isPending||profiles.isPending)return <Skeleton label={'Loading '+title}/>
  if(inventory.isError||profiles.isError)return <ErrorState message={(inventory.error??profiles.error)?.message??'Could not load records.'} retry={()=>void refresh()}/>
  if(params.has('record')&&!row)return <EmptyState title="Inventory record unavailable"><Button onClick={()=>setParams({})}>Return to {title}</Button></EmptyState>
  if(canWrite&&(view==='create'||(row&&(view==='duplicate'||(view==='edit'&&!row.archived_at)))))return <InventoryEditor
    key={view+':'+row?.id} kind={kind} mode={view} entry={row} assetUrl={assetUrl}
    suggestedNumber={!trunk && view==='create' ? nextExtensionNumber(profiles.data.map(p=>p.fields.number),inventory.data.map(item=>item.code)) : undefined}
    close={()=>row?open(row):setParams({})} saved={saved}/>
  /** Saves a new status straight from the table: a trunk is Active, Draining or Disabled; an extension is Active or Inactive. */
  async function changeStatus(entry:Entry,to:string){
    if(!entry.profile)return
    setMessage('')
    try {
      const {asset_code,...fields}=entry.profile.fields
      await apiRequest(assetUrl+'/'+entry.id,{method:'PATCH',body:JSON.stringify({
        expected_profile_version:entry.profile.version,profile:{...fields,status:to},
      })})
      await saved((trunk?'Trunk':'Extension')+' status saved')
    } catch(error){setMessage(error instanceof Error?error.message:'Could not save the status.');await refresh()}
  }
  const statusChoices=trunk?[{value:'ready',label:'Active'},{value:'draining',label:'Draining'},{value:'offline',label:'Disabled'}]
    :[{value:'Active',label:'Active'},{value:'Inactive',label:'Inactive'}]
  const rawStatus=(entry:Entry)=>{const value=String(entry.profile?.fields.status??'');return trunk?(value==='ready'||value==='draining'?value:'offline'):(value==='Active'?'Active':'Inactive')}
  const statusColumn:Column<Entry>={id:'status',label:'Status',value:configuredStatus,
    render:entry=>canWrite&&entry.profile&&!entry.archived_at
      ? <select className={'status-select '+(rawStatus(entry)==='ready'||rawStatus(entry)==='Active'?'is-active':rawStatus(entry)==='draining'?'is-inactive':'is-draft')}
          aria-label={'Status of '+entry.name} value={rawStatus(entry)} onChange={e=>void changeStatus(entry,e.target.value)}>
          {statusChoices.map(choice=><option key={choice.value} value={choice.value}>{choice.label}</option>)}
        </select>
      : <Status tone={configuredStatus(entry)===activeLabel?'good':configuredStatus(entry)==='Draining'?'warn':'neutral'}>{configuredStatus(entry)}</Status>}
  const columns:Column<Entry>[]=[
    ...(trunk?[]:[{id:'extension',label:'Extension',value:extensionNumber}]),
    {id:'name',label:'Name',value:entry=>entry.name,render:entry=><button type="button" className="text-link"
      onClick={()=>open(entry)}>{entry.name}</button>},
    ...(trunk?[
      {id:'host',label:'Address',value:(entry:Entry)=>profileValue(entry,'host')},
      {id:'port',label:'Port',value:(entry:Entry)=>profileValue(entry,'port')},
      {id:'transport',label:'Transport',value:(entry:Entry)=>profileValue(entry,'transport')},
      {id:'latency',label:'Ping',value:(entry:Entry)=>latencyLabel(health.data?.data,entry.name),render:(entry:Entry)=>pingCell(entry.name)},
      {id:'calls',label:'Calls',value:(entry:Entry)=>{const t=health.data?.data.trunks.find(item=>item.name===entry.name);return t?(t.outbound?.state??'')+(t.inbound?.state??''):''},
        render:(entry:Entry)=>callsCell(entry.name)},
      {id:'auth',label:'Auth',value:(entry:Entry)=>profileValue(entry,'auth')},
      {id:'prefix',label:'Tech prefix',value:(entry:Entry)=>profileValue(entry,'tech_prefix')},
      statusColumn,
    ]:[
      {id:'caller',label:'Caller ID',value:(entry:Entry)=>profileValue(entry,'caller_id')},
      statusColumn,
      {id:'registered',label:'SIP',value:sipLabel},
      {id:'voicemail',label:'Voicemail',value:(entry:Entry)=>entry.profile?.fields.voicemail==='Yes'?'On':entry.profile?.fields.voicemail==='No'?'Off':'—'},
      {id:'presence',label:'Presence',value:presenceLabel},
      {id:'toll',label:'Toll allow',value:(entry:Entry)=>profileValue(entry,'toll_allow')},
      {id:'created',label:'Profile created',value:(entry:Entry)=>entry.profile?.created_at??'',
        render:(entry:Entry)=>entry.profile?.created_at?profileDate.format(new Date(entry.profile.created_at)):'—'},
    ]),
  ]
  const statuses=[activeLabel,...(trunk?['Draining']:[]),'Disabled','Unconfigured','Archived']
  const activeCount=current.filter(entry=>configuredStatus(entry)===activeLabel).length
  return <section className="outbound-register">
    {message&&<ErrorState message={message}/>}
    {row ? <>
      <PageHeader title={trunk?row.name:'Extension '+extensionNumber(row)}
        description={trunk?(row.profile?hostname(row):row.code):row.name}>
        <Button onClick={()=>setParams({})}>Back to {title}</Button>
        {conferenceLink}
        {canWrite&&!row.archived_at&&<Button variant="primary" onClick={()=>edit('edit',row)}>Edit</Button>}
        {trunk&&row.profile&&!row.archived_at&&<Button onClick={()=>setRehearsal(row)}>Test call preview</Button>}
        <Button onClick={()=>open(row,view==='review'?undefined:'review')}>{view==='review'?'Overview':'Review versions'}</Button>
      </PageHeader>
      {view==='review'?<Review row={row} domain="carriers" base={assetUrl} owner={!!owner} userId={session?.id} changed={saved}
        draft={canWrite&&!row.archived_at?()=>setDrafting(row):undefined}/>:
        <section className="panel outbound-record-facts"><h2>{trunk?'Connection':'Identity'}</h2>
          <dl>{Object.entries({Code:row.code,Status:configuredStatus(row),...(trunk?{
            Address:hostname(row),Transport:profileValue(row,'transport'),Authentication:profileValue(row,'auth'),
            'Remote peer':profileValue(row,'peer'),'Tech prefix':profileValue(row,'tech_prefix'),Registration:'Unverified',
          }:
            {'Caller ID':row.profile?.fields.caller_id??'—',Registration:sipLabel(row),Presence:presenceLabel(row),'Local voicemail preference':row.profile?.fields.voicemail??'—'})})
            .map(([key,value])=><div key={key}><dt>{key}</dt><dd>{String(value)}</dd></div>)}</dl>
        </section>}
    </>:<>
      <PageHeader title={title} description={current.length ? `${activeCount} of ${current.length} ${noun}${current.length===1?'':'s'} ${trunk?'active in local configuration':'enabled'}.`:
        trunk?'Configure local trunk connections and routing.':'Manage extension identity, forwarding and voicemail.'}>
        <Button disabled={inventory.isFetching||profiles.isFetching} onClick={()=>void refresh()}>Refresh</Button>
        {trunk&&<Link className="btn btn-secondary" to={prefix+'/sip-profiles'}>SIP profile</Link>}
        {conferenceLink}
        {!trunk&&canWrite&&<Button onClick={()=>setImporting(true)}>Import</Button>}
        {!trunk&&<Button onClick={()=>downloadInventory('extensions.csv',[
          ['Code','Name','Status'],...entries.map(item=>[item.code,item.name,item.archived_at?'Archived':'Current']),
        ])}>Export</Button>}
        {canWrite&&<Button variant="primary" onClick={()=>edit('create')}>New {noun}</Button>}
      </PageHeader>
      <RegisterSummary metrics={[
        {label:trunk?'Trunks':'Extensions',value:current.length},
        {label:activeLabel,value:activeCount},
        {label:'Disabled',value:current.filter(entry=>configuredStatus(entry)==='Disabled').length},
        ...(!trunk?[{label:'Registered',value:'Unverified'}]:[]),
      ]}/>
      <DataTable title={title} className="outbound-table" rows={entries} rowId={row=>row.id} actionLabel={row=>row.name}
        register={{recordName:noun,selectRows:!trunk,emptyDescription:trunk?'Add a trunk to set up its connection and routing profile.':'Add one extension or import existing inventory from a CSV.',
          emptyAction:canWrite&&<Button variant="primary" onClick={()=>edit('create')}>Add the first {noun}</Button>}}
        columns={columns} pageSize={25} initialSort={{id:trunk?'name':'extension',direction:'asc'}}
        searchPlaceholder={trunk?'Search name, address or tech prefix':'Search extensions'}
        searchValue={row=>[row.name,row.code,hostname(row),row.profile?.fields.tech_prefix,row.profile?.fields.number,row.profile?.fields.caller_id].join(' ')}
        filter={{label:'Status',segmented:true,options:statuses.map(value=>({value,label:value})),match:(row,value)=>configuredStatus(row)===value}}
        empty={trunk?'No SIP trunks':'No extensions'}
        actions={row=><>
          <Button onClick={()=>open(row)}>Open</Button>
          {canWrite&&!row.archived_at&&<>
            <Button onClick={()=>edit('edit',row)}>Edit</Button>
            {trunk?<Button onClick={()=>edit('duplicate',row)}>Duplicate</Button>:
              row.profile&&<Button onClick={()=>void setEnabled(row)}>{configuredStatus(row)==='Enabled'?'Disable':'Enable'}</Button>}
            <Button variant="danger" onClick={()=>setArchive(row)}>{trunk?'Delete':'Archive'}</Button>
          </>}
          {canWrite&&trunk&&row.archived_at&&<Button variant="danger" onClick={()=>setArchive(row)}>Delete</Button>}
          {trunk&&<details className="row-more" onToggle={event=>{const d=event.currentTarget;const menu=d.querySelector<HTMLElement>('.row-more-menu');if(!d.open||!menu)return
              const box=d.getBoundingClientRect();menu.style.top=Math.min(box.bottom+4,window.innerHeight-menu.offsetHeight-8)+'px';menu.style.right=Math.max(8,window.innerWidth-box.right)+'px'}} onBlur={event=>{if(!event.currentTarget.contains(event.relatedTarget as Node|null))event.currentTarget.removeAttribute('open')}}>
            <summary className="btn btn-secondary" aria-label={'More actions for '+row.name}>More</summary>
            <div className="row-more-menu" role="menu" onClick={event=>event.currentTarget.parentElement?.removeAttribute('open')}>
              {row.profile&&!row.archived_at&&<button type="button" role="menuitem" onClick={()=>setRehearsal(row)}>Test call preview</button>}
              {canWrite&&!row.archived_at&&row.profile&&<button type="button" role="menuitem" onClick={()=>setLifecycle(row)}>Lifecycle</button>}
              <Link role="menuitem" to={prefix+'/carriers/settings?record='+row.id}>Carrier settings</Link>
              <Link role="menuitem" to={prefix+'/load-balancing'}>Load balancing</Link>
            </div>
          </details>}
        </>}/>
      {trunk&&<TrunkHealthPanel health={health}/>}
    </>}
    {archive&&<ActionForm title={trunk?'Delete '+archive.name+' permanently? This removes the trunk and its settings and cannot be undone.':'Archive '+archive.name+'?'} fields={[]} schema={z.object({})} submitLabel={trunk?'Delete permanently':'Archive'}
      onClose={()=>setArchive(null)} onSave={async()=>{
        try{await apiRequest(assetUrl+'/'+archive.id+(trunk?'/permanent':''),{method:'DELETE'})}
        catch(error){if(error instanceof ApiError&&error.fields.trunk)throw new ApiError(error.status,error.fields.trunk,error.requestId,error.fields);throw error}
        await saved(trunk?'SIP trunk deleted':'Inventory record archived')
      }}/>}
    {importing&&<ExtensionImport base={assetUrl} close={()=>setImporting(false)} saved={saved}/>}
    {rehearsal&&<TrunkRehearsal name={rehearsal.name} url={assetUrl+'/'+rehearsal.id+'/preview'} close={()=>setRehearsal(null)}/>}
    {lifecycle&&lifecycle.profile&&<ActionForm title={'Lifecycle · '+lifecycle.name}
      fields={[{name:'status',label:'Status',initial:String(lifecycle.profile.fields.status),options:[
        {value:'ready',label:'Active'},{value:'draining',label:'Draining'},{value:'offline',label:'Disabled'},
      ],help:'Draining and disabled trunks are skipped by routing preview.'}]}
      schema={z.object({status:z.enum(['ready','draining','offline'])})} submitLabel="Save status"
      onClose={()=>setLifecycle(null)} onSave={async ({ status })=>{
        const {asset_code,...fields}=lifecycle.profile!.fields
        await apiRequest(assetUrl+'/'+lifecycle.id,{method:'PATCH',body:JSON.stringify({
          expected_profile_version:lifecycle.profile!.version,profile:{...fields,status},
        })})
        await saved('Trunk lifecycle saved')
      }}/>}
    {drafting&&<RecordForm domain="carriers" assetKind={kind} operation={{kind:'draft',record:drafting}}
      base={assetUrl} close={()=>setDrafting(null)} changed={async text=>{await saved(text);setDrafting(null)}}/>}
  </section>
}

type ProfileField={key:string;label:string;type?:string;optional?:boolean;options?:string[];
  initial?:string;control?:string;min?:number;max?:number;format?:string;pattern?:string;help?:string}

function InventoryEditor({kind,entry,mode,assetUrl,suggestedNumber,close,saved}:{kind:Kind;entry?:Entry;mode:Mode;assetUrl:string;suggestedNumber?:string;close:()=>void;saved:(text:string)=>Promise<void>}){
  const {orgId,session}=useWorkspace()
  const trunk=kind==='carrier'
  const editing=mode==='edit'
  const definition=definitions[trunk?'sip-profiles':'extension-profiles']
  const profileFields:ProfileField[]=definition.fields.filter(field=>field.key!=='asset_code')
  const defaults:Record<string,string>=trunk?{
    status:'ready',driver:'PJSIP',peer:'Other SIP peer',port:'5060',transport:'UDP',auth:'IP allowlist',codec:'PCMU',
    dtmf:'RFC4733',media:'RTP',three_way:'disabled',group_id:'1',channel_limit:'1',
  }:{status:'Active',ring_seconds:'30',number:suggestedNumber??''}
  const memberUrl='/api/v1/organizations/'+orgId+'/memberships'
  const memberAccess=!!session?.permissions.includes('organizations.read')
  const members=useQuery({queryKey:['directory',memberUrl],enabled:!trunk&&memberAccess,
    queryFn:({signal})=>readDirectory<{id:number;name:string}>(memberUrl,signal)})
  const existing=entry?.profile?.fields??{}
  const options=[{value:'',label:'Unassigned'},...(members.data??[]).map(member=>({value:String(member.id),label:member.name}))]
  if (existing.assigned_user_id && !options.some(option=>option.value===String(existing.assigned_user_id))) {
    options.push({value:String(existing.assigned_user_id),label:'Saved member #'+existing.assigned_user_id})
  }
  const sections:Record<string,string[]>=trunk?Object.fromEntries(Object.entries(trunkPanels).map(([label,panels])=>[label,Object.values(panels).flat()])):
    Object.fromEntries(Object.entries(definition.sections).map(([label,keys])=>
    [label,(keys as string[]).filter(key=>key!=='asset_code')]))
  if(!trunk)sections['Advanced variables']!.push('code','provider_key')
  const fields:InputField[]=[
    {name:'name',label:'Name',initial:entry? (mode==='duplicate'?entry.name+' (copy)':entry.name).slice(0,100):undefined},
    ...profileFields.map((field):InputField=>{
      const kept=field.key==='assigned_user_id'&&mode==='duplicate'?undefined:existing[field.key]
      return {
        name:field.key,label:field.key==='rate_micros'?'Rate per minute':field.label,optional:field.key==='number'?false:field.optional,
        render:field.key==='routing_conditions'?control=><TrunkConditions {...control} hideLegend/>
          :field.key==='sip_headers'?control=><SipHeaderRows {...control}/>:undefined,
        switch:field.control==='switch',readOnly:field.key==='assigned_user_id'&&!memberAccess,
        options:field.key==='assigned_user_id'?options:trunk&&field.key==='status'?
          [{value:'ready',label:'Active'},{value:'draining',label:'Draining'},{value:'offline',label:'Disabled'}]:
          trunk&&field.key==='three_way'?[{value:'disabled',label:'Disabled'},{value:'enabled',label:'Enabled'}]:
          field.options&&field.optional?[{value:'',label:'Unspecified'},...field.options]:field.options,
        type:field.type==='integer'?'number':field.type==='multiline'?'multiline':'text',help:field.help,
        initial:field.key==='routing_conditions'?JSON.stringify(kept??[]):
          field.key==='rate_micros'?String(Number(kept??0)/1_000_000):
          kept===undefined?defaults[field.key]??field.initial:String(kept),
      }
    }),
    {name:'code',label:'Code',optional:true,initial:editing?entry?.code:undefined,readOnly:editing,
      help:editing?'Inventory identifier':'Leave blank to generate a local inventory code.'},
    {name:'provider_key',label:'Synthetic provider key (optional)',optional:true,initial:editing?entry?.provider_key??undefined:undefined,
      help:'A local observation reference, such as lab-trunk.'},
  ]
  const rules:Record<string,z.ZodType>={}
  for(const field of profileFields){
    let rule:z.ZodType
    if(field.type==='list'){
      rule=z.string().min(1)
    } else if(field.key==='rate_micros'){
      rule=z.string().trim().regex(/^\d+(?:\.\d{1,6})?$/,'Enter a rate with up to six decimal places.')
        .refine(value=>Number(value)<=1000,'Enter a rate of 1000 or less.')
    } else if(field.type==='integer'){
      rule=z.string().trim().min(1).transform(Number).pipe(z.number().int().min(field.min!).max(field.max!))
    } else {
      let text=z.string().trim().min(1).max(field.max??160)
      if(field.pattern)text=text.regex(new RegExp(field.pattern),'Check '+field.label.toLowerCase()+'.')
      if(field.format==='email')text=text.email()
      rule=text
    }
    rules[field.key]=field.optional && field.key!=='number'?z.union([z.literal(''),rule]):rule
  }
  async function save(values:FormValues){
    const profile=Object.fromEntries(profileFields.flatMap<[string,string|number|TrunkCondition[]]>(field=>{
      const val=values[field.key]?.trim()
      if (!val) return []
      if (field.key==='routing_conditions') return [[field.key,normalizeTrunkConditions(val)]]
      return [[field.key,field.key==='rate_micros'?Math.round(Number(val)*1_000_000):field.type==='integer'?Number(val):val]]
    }))
    const name=values.name?.trim()
    const provider_key=values.provider_key?.trim()||null
    const code=values.code?.trim() || (trunk?'TRK-'+crypto.randomUUID().slice(0,12).toUpperCase():'EXT-'+values.number)
    try {
      await apiRequest(assetUrl+(editing?'/'+entry!.id:''),{method:editing?'PATCH':'POST',body:JSON.stringify(editing?
        {name,provider_key,profile,expected_profile_version:entry?.profile?.version??0}:{name,provider_key,profile,code,kind})})
    } catch(error){
      if(error instanceof ApiError){
        throw new ApiError(error.status,error.status===409?'The inventory or profile changed. Reopen the record or choose a different code.':error.message,
          error.requestId,Object.fromEntries(Object.entries(error.fields).map(([key,value])=>[key.replace(/^(profile|fields)\./,'').split('.')[0],value])))
      }
      throw error
    }
    await saved(trunk?'SIP trunk saved':'Extension saved')
  }
  return <ActionForm title={(editing?'Edit ':mode==='duplicate'?'Duplicate ':'New ')+(trunk?'SIP trunk':'extension')}
    description={trunk?'Set the carrier connection and its routing preferences.':'Set the internal number and its calling and forwarding preferences.'}
    editor grouped={!trunk} sections={sections} panelGroups={trunk?trunkPanels:undefined} fields={fields} submitLabel={editing?'Save changes':trunk?'Create trunk':'Create extension'}
    schema={z.object({...rules,name:z.string().trim().min(1).max(100),
      code:z.string().trim().regex(/^(?:[A-Z0-9][A-Z0-9_-]{0,47})?$/),
      provider_key:z.string().trim().max(64).regex(/^(?:[a-z0-9]+(?:-[a-z0-9]+)*)?$/)})} onSave={save} onClose={close}/>
}
