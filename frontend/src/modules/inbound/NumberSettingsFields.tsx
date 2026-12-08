import { useQuery } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { Button, ErrorState, Field } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { numberFilterLabels, numberRouteLabels, type NumberHeader, type NumberRouteKind, type NumberRule } from '../preference-preview'

type Target = {id:number; name:string; number?:string}
export type NumberTargets=Record<Exclude<NumberRouteKind,'webhook'>,Target[]>

export function useNumberTargets(enabled=true){
  const {orgId,session}=useWorkspace()
  return useQuery({
    queryKey:['inbound',orgId,'number-targets'],
    enabled:enabled&&!!orgId&&!!session?.permissions.includes('inbound.read'),
    queryFn:({signal})=>apiRequest<NumberTargets>('/api/v1/organizations/'+orgId+'/inbound/number-routing-options',{signal}).then(result=>result.data),
  })
}

export function NumberRouteFields({kind,id,change,targets}:{
  kind:NumberRouteKind|'';id?:number;change:(kind:NumberRouteKind|'',id?:number)=>void;targets:ReturnType<typeof useNumberTargets>
}){
  const listed=kind&&kind!=='webhook'
  const options=listed?targets.data?.[kind]??[]:[]
  const missing=id!==undefined&&!options.some(item=>item.id===id)
  const label=kind==='queue'?'Destination queue':kind?numberRouteLabels[kind]:''
  return <>
    <Field label="Route to"><select aria-label="Route to" value={kind} onChange={event=>change(event.target.value as NumberRouteKind|'')}>
      <option value="">Unassigned</option>
      {Object.entries(numberRouteLabels).map(([value,label])=><option key={value} value={value}>{label}</option>)}
    </select></Field>
    {listed&&<Field label={label}>
      <select aria-label={label} value={id??''} disabled={targets.isPending||targets.isError}
        onChange={event=>change(kind,event.target.value?Number(event.target.value):undefined)}>
        <option value="">{targets.isPending?'Loading destinations…':'Choose a destination'}</option>
        {options.map(item=><option value={item.id} key={item.id}>{item.name}</option>)}
        {missing&&<option value={id}>Unavailable destination #{id}</option>}
      </select>
    </Field>}
    {listed&&targets.isSuccess&&!options.length&&<p className="text-muted">There are no eligible destinations of this type.</p>}
    {listed&&targets.isError&&<ErrorState message="Could not load route targets." retry={()=>void targets.refetch()}/>}
  </>
}

export function NumberScreeningRules({rules,onChange}:{rules:NumberRule[];onChange:(rules:NumberRule[])=>void}){
  function move(index:number,to:number){
    const next=[...rules]
    next.splice(to,0,...next.splice(index,1))
    onChange(next)
  }
  return <div className="editor-wide grid gap-2">
    <p className="text-muted">The first matching enabled rule decides after the blacklist and anonymous caller checks.</p>
    {rules.map((rule,index)=>{
      const change=(patch:Partial<NumberRule>)=>onChange(rules.map((row,n)=>n===index?{...row,...patch}:row))
      return <div className="settings-hours-rule" key={index}>
        <div className="settings-preview-tools">
          <Field label={'Filter '+(index+1)}><select aria-label={'Filter '+(index+1)} value={rule.field} onChange={event=>change({
            field:event.target.value as NumberRule['field'],value:undefined,
          })}>{Object.entries(numberFilterLabels).map(([key,label])=><option value={key} key={key}>{label}</option>)}</select></Field>
          <Field label={'Decision '+(index+1)}><select aria-label={'Decision '+(index+1)} value={rule.decision}
            onChange={event=>change({decision:event.target.value as NumberRule['decision']})}>
            <option>Block</option><option>Allow</option>
          </select></Field>
          {['area-code','state','caller-prefix'].includes(rule.field)&&<Field label={'Value '+(index+1)}>
            <input maxLength={120} placeholder={rule.field==='area-code'?'202, 212':rule.field==='state'?'CA, TX':'+1202'}
              value={rule.value??''} onChange={event=>change({value:event.target.value||undefined})}/>
          </Field>}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <label className="settings-checkbox"><input type="checkbox" role="switch" checked={rule.enabled}
            onChange={event=>change({enabled:event.target.checked})}/> Rule {index+1} enabled</label>
          <Button aria-label={'Move filter '+(index+1)+' up'} disabled={index===0} onClick={()=>move(index,index-1)}><ArrowUp size={14}/></Button>
          <Button aria-label={'Move filter '+(index+1)+' down'} disabled={index===rules.length-1} onClick={()=>move(index,index+1)}><ArrowDown size={14}/></Button>
          <Button aria-label={'Remove filter '+(index+1)} onClick={()=>onChange(rules.filter((_,n)=>n!==index))}><Trash2 size={14}/></Button>
        </div>
      </div>
    })}
    <div><Button disabled={rules.length>=16} onClick={()=>onChange([...rules,{field:'dnc',decision:'Block',enabled:true}])}>
      <Plus size={14}/> Add a filter
    </Button></div>
  </div>
}

const leadFields={first_name:'First name',last_name:'Last name',company:'Company',city:'City',state:'State',postal_code:'Postal code'}

export function NumberHeaderMappings({rows,onChange}:{rows:NumberHeader[];onChange:(rows:NumberHeader[])=>void}){
  return <div className="editor-wide grid gap-2">
    <h3 className="font-semibold">SIP headers to the lead</h3>
    <p className="text-muted">Map custom X- headers to fields for the local capture preview.</p>
    {rows.map((row,index)=>{
      const change=(patch:Partial<NumberHeader>)=>onChange(rows.map((item,n)=>n===index?{...item,...patch}:item))
      return <div className="settings-rule" key={index}>
        <Field label={'Header '+(index+1)}><input value={row.header} maxLength={64} placeholder="X-Source"
          onChange={event=>change({header:event.target.value})}/></Field>
        <Field label={'Field type '+(index+1)}><select aria-label={'Field type '+(index+1)} value={row.kind}
          onChange={event=>change({kind:event.target.value as NumberHeader['kind'],field:''})}>
          <option value="custom">Custom field</option><option value="lead">Lead field</option></select></Field>
        <Field label={'Target field '+(index+1)}>{row.kind==='lead'?
          <select aria-label={'Target field '+(index+1)} value={row.field} onChange={event=>change({field:event.target.value})}>
            <option value="">Choose a lead field</option>{Object.entries(leadFields).map(([key,label])=>
              <option key={key} value={key}>{label}</option>)}</select>:
          <input value={row.field} maxLength={64} placeholder="source_code" onChange={event=>change({field:event.target.value})}/>}</Field>
        <Button aria-label={'Remove mapping '+(index+1)} onClick={()=>onChange(rows.filter((_,n)=>n!==index))}><Trash2 size={14}/></Button>
      </div>
    })}
    <div><Button disabled={rows.length>=12} onClick={()=>onChange([...rows,{header:'',kind:'custom',field:''}])}>
      <Plus size={14}/> Add a mapping
    </Button></div>
  </div>
}

type Voice={values:Record<string,unknown>;change:(key:string,value?:string|number|boolean)=>void}

/** Programmable voice: the address your own endpoint answers on for every call that reaches this number. */
export function NumberVoiceFields({values,change}:Voice){
  const secretSaved=values.voice_secret_set===true&&!values.voice_secret
  // The demo lives on this site, and a voice address must be public https, so it is offered on a secure origin only.
  const demo=typeof window!=='undefined'&&window.location.protocol==='https:'?window.location.origin+'/api/v1/voice/demo':''
  return <div className="editor-wide grid gap-2">
    <p className="text-muted">On every call we fetch call instructions from your endpoint. Only public https addresses are accepted.</p>
    <Field label="Voice URL"><input type="url" required maxLength={500} placeholder="https://example.com/webhooks/voice"
      value={String(values.voice_url??'')} onChange={event=>change('voice_url',event.target.value||undefined)}/>
      {demo&&<div><Button onClick={()=>{change('voice_url',demo);change('voice_method','GET')}}>Use the built-in demo endpoint</Button>
        <small className="text-muted"> A ready-made menu: 1 goes to your queue, 2 reads the caller's number back. Address: {demo}</small></div>}</Field>
    <Field label="Method"><select aria-label="Method" value={String(values.voice_method??'POST')} onChange={event=>change('voice_method',event.target.value)}>
      <option value="POST">POST — the call context as a form body</option><option value="GET">GET — the call context in the query string</option>
    </select></Field>
    <Field label="Fallback URL"><input type="url" maxLength={500} placeholder="https://example.com/webhooks/voice-backup"
      value={String(values.voice_fallback_url??'')} onChange={event=>change('voice_fallback_url',event.target.value||undefined)}/>
      <small className="text-muted">Fetched when the primary URL errors or times out. Leave empty and a failure simply ends the call.</small></Field>
    <Field label="Signing secret"><input type="password" autoComplete="new-password" maxLength={128}
      placeholder={secretSaved?'Saved — leave blank to keep it':'Optional'} value={String(values.voice_secret??'')}
      onChange={event=>change('voice_secret',event.target.value||undefined)}/>
      <small className="text-muted">When set, each request is signed with HMAC-SHA256 so your endpoint can prove the call came from here. It is stored encrypted and never shown again.</small>
      {secretSaved&&<div><Button onClick={()=>change('voice_secret_set')}>Remove the saved secret</Button></div>}</Field>
    <Field label="Fetch timeout (ms)"><input type="number" min={1000} max={30000} value={String(values.voice_timeout_ms??8000)}
      onChange={event=>change('voice_timeout_ms',event.target.value===''?undefined:Number(event.target.value))}/>
      <small className="text-muted">Milliseconds to wait for your document, from 1000 to 30000.</small></Field>
  </div>
}
