import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import source from '../../../backend/resources/openapi/modules/resource-settings.json'
import { Button, Field, Modal, PageHeader, Tabs, ErrorState, Skeleton } from '../ui'
import { apiRequest, ApiError } from '../workspace-api'
import { useWorkspace } from '../workspace-context'
import { readDirectory } from './organizations/directory'
import { PreferencePreview } from './PreferencePreview'
import { NumberHeaderMappings, NumberRouteFields, NumberScreeningRules, NumberVoiceFields, useNumberTargets } from './inbound/NumberSettingsFields'
import type { NumberHeader, NumberRouteKind, NumberRule, Preferences } from './preference-preview'
import './campaigns/campaigns.css'
import './new-list.css'

type Kind = 'list' | 'queue' | 'did'
type Value = Preferences[string]
type Settings = Preferences
type Property = {title:string;type:string;'x-section':string;'x-reference'?:string;enum?:string[];minimum?:number;maximum?:number;maxLength?:number;pattern?:string;format?:string}
type Stored = {version:number;settings:Settings}
type Props = {kind:Kind; id?:number; duplicateId?:number; name?:string; code?:string; writable:boolean; close:()=>void; saved:(created?:{id:number;name:string;fields:string[]})=>Promise<void>}
const spec = source.components.schemas
const schemas = {list:spec.LeadListPreferences,queue:spec.QueuePreferences,did:spec.NumberPreferences}
const names = {list:'list',queue:'queue',did:'number'}
const directories:Record<string,[string,string]> = {agents:['agents','agents.read'],queues:['inbound/destinations','inbound.read'],vendors:['configuration/lead-vendors','leads.read'],campaigns:['campaigns','campaigns.read']}
type Item = {id:number;name:string;kind?:string;status?:string;archived_at?:string|null}

function ReferenceField({property,value,change,disabled}:{property:Property;value?:Value;change:(v?:Value)=>void;disabled:boolean}) {
  const {orgId,session}=useWorkspace()
  const ref=property['x-reference']!
  const [path,permission]=directories[ref]!
  const allowed=!!session?.permissions.includes(permission)
  const url='/api/v1/organizations/'+orgId+'/'+path
  const items=useQuery({queryKey:['preference-directory',url],enabled:allowed,queryFn:({signal})=>readDirectory<Item>(url,signal)})
  const options=(items.data??[]).filter(i=>!i.archived_at && (ref!=='queues'||(i.kind==='queue'&&i.status==='approved')))
  const selected=Array.isArray(value)?value.filter((item):item is number=>typeof item==='number'):typeof value==='number'?[value]:[]
  for(const id of selected) if(!options.some(i=>i.id===id))options.push({id,name:'Saved assignment #'+id})
  const multiple=property.type==='array'
  return <div><Field label={property.title}><select multiple={multiple} size={multiple?4:undefined}
    disabled={disabled||!allowed||items.isPending||items.isError} value={multiple?selected.map(String):String(value??'')}
    onChange={e=>change(multiple?Array.from(e.target.selectedOptions,o=>Number(o.value)):e.target.value?Number(e.target.value):undefined)}>
    {!multiple&&<option value="">Unassigned</option>}{options.map(i=><option key={i.id} value={i.id}>{i.name}</option>)}
  </select></Field>{items.isError&&<ErrorState message="Could not load available assignments." retry={()=>void items.refetch()}/>}
  {allowed&&items.isSuccess&&!options.length&&<small>No eligible records available.</small>}</div>
}

/** One "Label: value" line, as on VICIdial's screens. */
function Row({label,children}:{label:string;children:React.ReactNode}) {
  return <div className="vd-row"><span className="vd-label">{label}:</span><span className="vd-value">{children}</span></div>
}

/** The campaign of a new list: one whole campaign or group, or none (VICIdial's Campaign drop-down). */
function CampaignSelect({value,change,disabled}:{value?:Value;change:(v?:number)=>void;disabled:boolean}) {
  const {orgId,session}=useWorkspace()
  const allowed=!!session?.permissions.includes('campaigns.read')
  const url='/api/v1/organizations/'+orgId+'/campaigns'
  const items=useQuery({queryKey:['preference-directory',url],enabled:allowed,queryFn:({signal})=>readDirectory<Item>(url,signal)})
  const options=(items.data??[]).filter(i=>!i.archived_at)
  return <select aria-label="Campaign" disabled={disabled||!allowed||items.isPending||items.isError} value={typeof value==='number'?String(value):''}
    onChange={e=>change(e.target.value?Number(e.target.value):undefined)}>
    <option value=""></option>{options.map(i=><option key={i.id} value={i.id}>{i.name}</option>)}
  </select>
}

export function ResourceSettingsEditor(props:Props) {
  const {orgId}=useWorkspace()
  const base='/api/v1/organizations/'+orgId+'/'+(props.kind==='list'?'lead-lists':'inbound/destinations')
  const sourceId=props.id??props.duplicateId
  const url=base+'/'+sourceId+'/settings'
  const current=useQuery({queryKey:['resource-preferences',url],enabled:!!sourceId,staleTime:0,refetchOnWindowFocus:false,
    queryFn:({signal})=>apiRequest<Stored>(url,{signal}).then(r=>r.data)})
  if(sourceId && (current.isPending||current.isError)) return <Modal title="Resource settings" onClose={props.close}>
    {current.isError?<ErrorState message={current.error.message} retry={()=>void current.refetch()}/>:<Skeleton/>}</Modal>
  return <SettingsForm {...props} key={url} base={base} initial={sourceId?current.data:undefined} />
}

function SettingsForm({kind,id,duplicateId,name,code:storedCode,writable,close,saved,base,initial}:Props & {base:string; initial?:Stored}) {
  const cache=useQueryClient()
  const properties:Record<string,Property>=schemas[kind].properties
  const first=kind==='did'?'Routing':'Overview'
  const [tab,setTab]=useState(first)
  const [recordName,setName]=useState(name??'')
  const [code,setCode]=useState(storedCode??'')
  // A new list shows the next free List ID; the member may type another one instead.
  const [typedListId,setNewListId]=useState<string|null>(null)
  const nextListId=useQuery({queryKey:['next-list-id',base],enabled:kind==='list'&&!id&&writable,staleTime:0,
    queryFn:({signal})=>apiRequest<{list_id:number}>(base+'/next-id',{signal}).then(response=>response.data.list_id)})
  const newListId=typedListId??(nextListId.data?String(nextListId.data):'')
  const [number,setNumber]=useState(storedCode?.match(/^did_([1-9][0-9]{6,14})$/)?.[1]??'')
  const [custom,setCustom]=useState('')
  const [prefs,setPrefs]=useState<Settings>(()=>kind==='did'?{
    ...initial?.settings,
    ...(duplicateId?{description:(String(initial?.settings.description??name??'Number')+' (copy)').slice(0,300)}
      : !initial?.settings.description&&name?{description:name}:{}),
  }:initial?.settings??(kind==='list'?{active:false,dial_order:0}:{}))
  const targets=useNumberTargets(kind==='did')
  const [routeKind,setRouteKind]=useState<NumberRouteKind|''>(()=>
    (initial?.settings.route_type as NumberRouteKind|undefined)??(initial?.settings.queue_id?'queue':''))
  const routeId=prefs.route_id??prefs.queue_id
  const targetLabel=routeKind&&routeKind!=='webhook'?targets.data?.[routeKind].find(target=>target.id===routeId)?.name:undefined
  const [ownWindow,setOwnWindow]=useState(!!(initial?.settings.opens || initial?.settings.closes))
  const [version]=useState(initial?.version??0)
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  const [dirty,setDirty]=useState(false)
  const finish=()=>{if(!busy&&(!dirty||window.confirm('Discard unsaved changes?')))close()}
  useEffect(()=>{
    const handleEscape=(event:KeyboardEvent)=>{
      if(event.key==='Escape'&&!busy&&(!dirty||window.confirm('Discard unsaved changes?')))close()
    }
    window.addEventListener('keydown',handleEscape)
    return ()=>window.removeEventListener('keydown',handleEscape)
  },[busy,dirty,close])
  const sections=[...new Set(Object.values(properties).map(s=>s['x-section']))]
  function change(k:string,v?:Value) {setDirty(true);setPrefs(old=>{const next={...old};if(v===undefined)delete next[k];else next[k]=v;return next})}
  function changeRoute(nextKind:NumberRouteKind|'',target?:number){
    setDirty(true)
    setRouteKind(nextKind)
    setPrefs(({queue_id,route_id,route_type,voice_url,voice_method,voice_fallback_url,voice_secret,voice_secret_set,voice_timeout_ms,...other})=>
      nextKind==='webhook'?{...other,route_type:'webhook',voice_method:'POST',voice_timeout_ms:8000,
        ...(voice_url?{voice_url}:{}),...(voice_fallback_url?{voice_fallback_url}:{}),...(voice_secret?{voice_secret}:{}),...(voice_secret_set?{voice_secret_set}:{})}
      :nextKind&&target?{...other,route_type:nextKind,route_id:target}:other)
  }
  async function submit(e:React.FormEvent) {
    e.preventDefault(); if(busy||!writable)return
    setError('')
    const digits=number.replace(/[ ().-]/g,'').replace(/^\+/,'')
    const queueCode=recordName.trim().toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^[-\d]+|-+$/g,'').slice(0,48)
    const newCode=kind==='did'&&number?'did_'+digits:code||(kind==='queue'?queueCode:'')
    const trimmedName=kind==='did'?String(prefs.description??name??('+'+digits)).trim().slice(0,100):recordName.trim()
    if(kind==='did'&&(!id||number!==(storedCode?.match(/^did_([1-9][0-9]{6,14})$/)?.[1]??''))&&!/^[1-9][0-9]{6,14}$/.test(digits)) {
      setTab(first);setError('Enter a valid number with 7 to 15 digits.');return
    }
    if(kind==='did'&&routeKind==='webhook'&&!String(prefs.voice_url??'').trim()) {
      setTab(first);setError('Enter the voice URL for the programmable voice route.');return
    }
    if(kind==='did'&&routeKind&&routeKind!=='webhook'&&!routeId) {
      setTab(first);setError('Choose a destination for the selected route type.');return
    }
    if(!trimmedName || (!id && kind!=='list' && !/^[a-z][a-z0-9_-]{0,47}$/.test(newCode))) {
      setTab(first);setError('Enter a name and a valid inventory code if needed.');return
    }
    setBusy(true)
    try {
      if(kind==='list'&&ownWindow&&(!prefs.opens||!prefs.closes||!prefs.timezone)) {
        setTab('Calling window');setError('Choose a time zone, start time and end time.');return
      }
      // An untouched suggestion is left to the server, which gives the next free ID even if another list took this one meanwhile.
      const wantedId=typedListId===null?'':newListId.trim()
      if(kind==='list'&&!id&&wantedId&&(!/^\d+$/.test(wantedId)||Number(wantedId)<1001)){
        setTab(first);setError('A List ID is a whole number from 1001 up. Leave it empty to get the next free one.');return
      }
      const renumbered=!!id&&kind==='did'&&/^[1-9][0-9]{6,14}$/.test(digits)&&newCode!==storedCode
      // A name that is only the old number follows the number to its new value; a typed description stays as it is.
      const oldDigits=storedCode?.match(/^did_([1-9][0-9]{6,14})$/)?.[1]??''
      const followsNumber=renumbered&&/^\+?[0-9 ()-]+$/.test(trimmedName)&&trimmedName.replace(/\D/g,'')===oldDigits
      const shownName=followsNumber?'+'+digits:trimmedName
      const body=id?{expected_version:version,settings:followsNumber&&prefs.description!==undefined?{...prefs,description:shownName}:prefs,name:shownName,...(renumbered?{code:newCode}:{})}:kind==='list'
        ?{...(wantedId?{list_id:Number(wantedId)}:{}),name:trimmedName,fields:custom.split(',').map(s=>s.trim()).filter(Boolean),settings:prefs}
        :{name:trimmedName,code:newCode,kind,settings:prefs}
      if(id){
        const url=base+'/'+id+'/settings'
        const response=await apiRequest<Stored>(url,{method:'PUT',body:JSON.stringify(body)})
        cache.setQueryData(['resource-preferences',url],response.data)
        await saved()
      }else if(kind==='list'){
        const response=await apiRequest<{id:number;name:string;fields:string[]}>(base,{method:'POST',body:JSON.stringify(body)})
        await saved(response.data)
      }else{
        await apiRequest(base,{method:'POST',body:JSON.stringify(body)})
        await saved()
      }
    } catch(e) {
      if(e instanceof ApiError){
        const [key,msg]=Object.entries(e.fields)[0]??[]
        if(key)setTab(properties[key.replace(/^settings\./,'').split('.')[0]??'']?.['x-section']??first)
        setError(e.status===409?'Another editor saved a change. Reopen settings to load the current revision.':msg??e.message)
      }else setError(e instanceof Error?e.message:'Could not save settings.')
    } finally {setBusy(false)}
  }
  function renderField([k,p]: [string,Property]) {
          const v=prefs[k]
          if(kind==='list'&&['timezone','opens','closes'].includes(k)&&!ownWindow)return null
          if(kind==='list'&&k==='active')return <Field label="Status" key={k}><select aria-label="Status" value={v===false?'disabled':'enabled'} onChange={e=>change(k,e.target.value==='enabled')}>
            <option value="enabled">Enabled</option><option value="disabled">Disabled</option></select></Field>
          if(kind==='list'&&k==='description')return <Field label={p.title} key={k}><textarea rows={3} maxLength={p.maxLength} value={String(v??'')} onChange={e=>change(k,e.target.value||undefined)}/></Field>
          if(p['x-reference'])return <ReferenceField key={k} property={p} value={v} change={next=>change(k,next)} disabled={!writable||busy}/>
          if(p.type==='boolean')return <label key={k} className="editor-switch">{p.title}<input type="checkbox" role="switch" checked={v===true} onChange={e=>change(k,e.target.checked)}/></label>
          return <Field key={k} label={p.title}>{p.enum?<select value={String(v??'')} onChange={e=>change(k,e.target.value||undefined)}>
            <option value="">Unspecified</option>{p.enum.map(o=><option key={o}>{o}</option>)}</select>:
            <input type={p.type==='integer'?'number':p.format==='date'?'date':k==='opens'||k==='closes'?'time':'text'} value={String(v??'')}
              min={p.minimum} max={p.maximum} maxLength={p.maxLength} placeholder={k==='timezone'?'Asia/Karachi':undefined}
              onChange={e=>change(k,e.target.value===''?undefined:p.type==='integer'?Number(e.target.value):e.target.value)}/>}</Field>
  }
  const numberOwned=['active','route_type','route_id','queue_id','screening_rules','capture_headers','replace_captured_values',
    'voice_url','voice_method','voice_fallback_url','voice_secret','voice_secret_set','voice_timeout_ms']
  const currentFields=Object.entries(properties).filter(([key,property])=>
    property['x-section']===tab&&(kind!=='did'||!numberOwned.includes(key)))
  const listIdInput=kind==='list'&&!id?<Field label="List ID"><input inputMode="numeric" placeholder="Next free number" maxLength={10} value={newListId} onChange={event=>setNewListId(event.target.value)}/></Field>:null
  const nameInput=<Field label={kind==='list'?'List name':'Name'}><input required maxLength={100} value={recordName} onChange={event=>setName(event.target.value)}/></Field>
  const ownWindowInput=<Field label="Calling window"><select aria-label="Calling window" value={ownWindow?'own':'campaign'} onChange={event=>{
    const own=event.target.value==='own'
    setOwnWindow(own)
    if(!own){change('opens');change('closes')}
  }}><option value="campaign">Use the campaign’s window</option><option value="own">This list has its own window</option></select></Field>
  const fields=<>
    <Tabs label="Settings sections" tabs={sections.map(id=>({id,label:id}))} value={tab} onChange={setTab}/>
    {kind==='list' ? (tab==='Overview' ? <div className="list-detail-panels">
      <fieldset disabled={busy||!writable} onChange={()=>setDirty(true)} className="panel list-detail-panel list-editor-section">
        <h2>Identity</h2>{listIdInput}{nameInput}
        {currentFields.filter(([key])=>['description','active'].includes(key)).map(renderField)}
        {!id&&<Field label="Custom field names"><input placeholder="region, language" value={custom} onChange={event=>setCustom(event.target.value)}/></Field>}
      </fieldset>
      <fieldset disabled={busy||!writable} className="panel list-detail-panel list-editor-section">
        <h2>Dialling</h2>{currentFields.filter(([key])=>!['description','active'].includes(key)).map(renderField)}
      </fieldset>
    </div> : <fieldset disabled={busy||!writable} onChange={()=>setDirty(true)} className="panel list-detail-panel list-editor-section">
      <h2>{tab}</h2>
      {tab==='Calling window'&&ownWindowInput}
      {currentFields.map(renderField)}
      {tab==='Calling window'&&ownWindow&&<PreferencePreview kind={kind} settings={prefs}/>}
    </fieldset>) : <>
      <div className={'outbound-editor-groups'+(kind==='did'?' number-settings-groups':'')}>
        {tab===first&&<section className="panel outbound-editor-group"><h2>{kind==='did'?'Number details':'Identity'}</h2>
          <fieldset className="editor-fields" onChange={()=>setDirty(true)} disabled={busy||!writable}>
            {kind==='did'&&<Field label="Number"><input inputMode="tel" placeholder="+12025550100" value={number}
              onChange={event=>setNumber(event.target.value)}/></Field>}
            {kind!=='did'&&nameInput}
            {currentFields.filter(([key])=>key==='description').map(renderField)}
            {kind==='did'&&<Field label="Status"><select aria-label="Status" value={prefs.active===false?'inactive':'active'}
              onChange={event=>change('active',event.target.value==='active')}>
              <option value="active">Active</option><option value="inactive">Inactive</option>
            </select></Field>}
            {kind==='queue'&&!id&&<Field label="Inventory code"><input maxLength={48} value={code} onChange={event=>setCode(event.target.value)}/></Field>}
          </fieldset>
        </section>}
        <section className="panel outbound-editor-group"><h2>{tab===first?(kind==='did'?'Where calls go':'How calls are handed out'):tab}</h2>
          <fieldset className="editor-fields" onChange={()=>setDirty(true)} disabled={busy||!writable}>
            {kind==='did'&&tab==='Routing'&&<NumberRouteFields kind={routeKind} id={typeof routeId==='number'?routeId:undefined}
              targets={targets} change={changeRoute}/>}
            {kind==='did'&&tab==='Screening'&&<NumberScreeningRules rules={prefs.screening_rules as NumberRule[]??[]}
              onChange={rules=>change('screening_rules',rules)}/>}
            {currentFields.filter(([key])=>tab!==first||key!=='description').map(renderField)}
            {kind==='did'&&tab==='Recording & capture'&&<>
              <NumberHeaderMappings rows={prefs.capture_headers as NumberHeader[]??[]}
                onChange={rows=>change('capture_headers',rows)}/>
              <label className="editor-switch">Header values replace what the lead already has
                <input type="checkbox" role="switch" checked={prefs.replace_captured_values!==false}
                  onChange={event=>change('replace_captured_values',event.target.checked)}/></label>
            </>}
          </fieldset>
        </section>
      </div>
      {kind==='did'&&tab==='Routing'&&routeKind==='webhook'&&<section className="panel outbound-editor-group"><h2>Programmable voice</h2>
        <fieldset className="editor-fields" onChange={()=>setDirty(true)} disabled={busy||!writable}>
          <NumberVoiceFields values={prefs} change={(key,value)=>change(key,value)}/>
        </fieldset></section>}
      <aside className="panel p-3"><PreferencePreview kind={kind} settings={prefs} destinationLabel={targetLabel}
        destinationUnavailable={!!routeId&&targets.isSuccess&&!targetLabel}/></aside>
    </>}
    {error&&<ErrorState message={error}/>}
  </>
  const actions=<><Button disabled={busy} onClick={finish}>{writable?'Cancel':'Close'}</Button>
    {writable&&<Button type="submit" variant="primary" disabled={busy}>{busy?'Saving…':kind==='list'?(id?'Save changes':'Create list'):
      kind==='did'?(id?'Save changes':'Add number'):'Save'}</Button>}</>
  // A new list, as VICIdial's Add A New List: List ID, List Name, List Description, Campaign and Active only. Its other settings
  // (calling window, where it came from...) are on the list's own settings once it exists.
  if(kind==='list'&&!id)return <section role="region" aria-label="Record editor" className="list-workspace">
    <form onSubmit={submit} noValidate className="nl-form">
      <PageHeader title="Add a new list" />
      <fieldset className="vc-card" disabled={busy||!writable} onChange={()=>setDirty(true)}>
        <div className="vd-list">
          <Row label="List ID"><input aria-label="List ID" inputMode="numeric" maxLength={10} placeholder="Next free number" value={newListId}
            onChange={event=>setNewListId(event.target.value.replace(/\D/g,''))}/><small className="nl-hint">(digits only)</small></Row>
          <Row label="List Name"><input aria-label="List Name" required maxLength={100} value={recordName} onChange={event=>setName(event.target.value)}/></Row>
          <Row label="List Description"><input aria-label="List Description" maxLength={properties.description?.maxLength} value={String(prefs.description??'')}
            onChange={event=>change('description',event.target.value||undefined)}/></Row>
          <Row label="Campaign"><CampaignSelect value={prefs.campaign_id} change={next=>change('campaign_id',next)} disabled={busy||!writable}/></Row>
          <Row label="Active"><select aria-label="Active" className="nl-yn" value={prefs.active===true?'Y':'N'} onChange={event=>change('active',event.target.value==='Y')}>
            <option value="Y">Y</option><option value="N">N</option></select></Row>
        </div>
        {error&&<p className="vc-error nl-error" role="alert">{error}</p>}
        <div className="nl-actions">{actions}</div>
      </fieldset>
    </form>
  </section>
  if(kind==='list')return <section role="region" aria-label="Record editor" className="list-workspace">
    <form onSubmit={submit} noValidate className="grid gap-4">
      <PageHeader title={id?name??'List settings':'New lead list'} description={tab==='Overview'?'List identity and dialling settings':tab}>{actions}</PageHeader>
      {fields}
    </form>
  </section>
  return <section role="region" aria-label="Record editor" className="outbound-editor">
    <form onSubmit={submit} noValidate className="grid gap-4">
      <PageHeader title={id?(name??names[kind])+' settings':duplicateId?'Duplicate number':'New '+names[kind]}
        description={kind==='did'?'Configure a local number, screening and its routing destination.':'Set the queue identity, staffing and wait behavior.'}>{actions}</PageHeader>
      {fields}
    </form>
  </section>
}
