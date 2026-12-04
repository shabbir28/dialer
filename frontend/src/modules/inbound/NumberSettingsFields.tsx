import { useQuery } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { Button, ErrorState, Field } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { numberFilterLabels, numberRouteLabels, type NumberHeader, type NumberRouteKind, type NumberRule } from '../preference-preview'

type Target = {id:number; name:string}
export type NumberTargets=Record<NumberRouteKind,Target[]>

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
  const options=kind?targets.data?.[kind]??[]:[]
  const missing=id!==undefined&&!options.some(item=>item.id===id)
  const label=kind==='queue'?'Destination queue':kind?numberRouteLabels[kind]:''
  return <>
    <Field label="Route to"><select aria-label="Route to" value={kind} onChange={event=>change(event.target.value as NumberRouteKind|'')}>
      <option value="">Unassigned</option>
      {Object.entries(numberRouteLabels).map(([value,label])=><option key={value} value={value}>{label}</option>)}
    </select></Field>
    {kind&&<Field label={label}>
      <select aria-label={label} value={id??''} disabled={targets.isPending||targets.isError}
        onChange={event=>change(kind,event.target.value?Number(event.target.value):undefined)}>
        <option value="">{targets.isPending?'Loading destinations…':'Choose a destination'}</option>
        {options.map(item=><option value={item.id} key={item.id}>{item.name}</option>)}
        {missing&&<option value={id}>Unavailable destination #{id}</option>}
      </select>
    </Field>}
    {kind&&targets.isSuccess&&!options.length&&<p className="text-muted">There are no eligible destinations of this type.</p>}
    {kind&&targets.isError&&<ErrorState message="Could not load route targets." retry={()=>void targets.refetch()}/>}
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
