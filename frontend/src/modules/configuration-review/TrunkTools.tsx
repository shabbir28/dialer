import { useMutation } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { Button, ErrorState, Field, Modal } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'

const factLabels = { state: 'Phone state', area_code: 'Area code (NPA)', line_type: 'Phone line type' }
const operators = ['is any of', 'is none of', 'equals', 'does not equal', 'contains', 'does not contain'] as const
export type TrunkCondition = {
  field: keyof typeof factLabels
  operator: typeof operators[number]
  values: string[]
}
type Control = { id: string; value: string; setValue: (value:string)=>void }

export function trunkConditions(value: string): TrunkCondition[] {
  return value ? JSON.parse(value) : []
}

export function normalizeTrunkConditions(value: string) {
  return trunkConditions(value).map(rule=>({
    ...rule, values:rule.values.map(item=>item.trim().toUpperCase()).filter(Boolean),
  }))
}

export function TrunkConditions({ id, value, setValue, hideLegend = false }: Control & { hideLegend?:boolean }) {
  const conditions = trunkConditions(value)
  const change = (next: TrunkCondition[]) => setValue(JSON.stringify(next))
  return <fieldset id={id} tabIndex={-1} className="trunk-routing-filters grid gap-2">
    <legend className={hideLegend?'sr-only':undefined}>Routing filters</legend>
    <p className="text-muted">Failover skips this trunk unless the lead matches every condition.</p>
    {conditions.map((condition,index)=>{
      const patch = (changes: Partial<TrunkCondition>) => change(conditions.map((item,n)=>n===index?{...item,...changes}:item))
      return <div className="settings-rule" key={index}>
        <Field label={'Field '+(index+1)}><select value={condition.field} onChange={event=>{
          patch({field:event.target.value as TrunkCondition['field'],values:[]})
        }}>
          {Object.entries(factLabels).map(([key,label])=><option key={key} value={key}>{label}</option>)}
        </select></Field>
        <Field label={'Comparison '+(index+1)}><select value={condition.operator}
          onChange={event=>patch({operator:event.target.value as TrunkCondition['operator']})}>
          {operators.map(operator=><option key={operator}>{operator}</option>)}
        </select></Field>
        <Field label={'Values '+(index+1)}><input value={condition.values.join(',')} maxLength={120}
          placeholder={condition.field==='state'?'CA,TX':condition.field==='area_code'?'202,212':'W,L,V'}
          onChange={event=>patch({values:event.target.value.split(',')})}/></Field>
        <Button aria-label={'Remove condition '+(index+1)} onClick={()=>change(conditions.filter((_,n)=>n!==index))}>
          <Trash2 size={14}/>
        </Button>
      </div>
    })}
    <div><Button disabled={conditions.length>=12}
      onClick={()=>change([...conditions,{field:'state',operator:'is any of',values:[]}])}>
      <Plus size={14}/> Add a condition
    </Button></div>
  </fieldset>
}

export function SipHeaderRows({ id, value, setValue }: Control) {
  const rows = value ? value.split('\n').map(line=>{
    const separator=line.indexOf(': ')
    return separator===-1 ? {name:line,value:''} : {name:line.slice(0,separator),value:line.slice(separator+2)}
  }) : []
  const change=(next:typeof rows)=>setValue(next.map(row=>row.name+': '+row.value).join('\n'))
  return <fieldset id={id} tabIndex={-1} className="grid gap-2">
    <legend>Outbound SIP headers</legend>
    <p className="text-muted">Use custom X- headers with plain text values.</p>
    {rows.map((row,index)=>{
      const patch=(updated:typeof row)=>change(rows.map((item,n)=>n===index?updated:item))
      return <div key={index} className="settings-preview-tools">
        <Field label={'Header name '+(index+1)}><input value={row.name} maxLength={42}
          onChange={event=>patch({...row,name:event.target.value})} placeholder="X-Route"/></Field>
        <Field label={'Header value '+(index+1)}><input value={row.value} maxLength={80}
          onChange={event=>patch({...row,value:event.target.value})} placeholder="Support"/></Field>
        <Button aria-label={'Remove header '+(index+1)} onClick={()=>change(rows.filter((_,n)=>n!==index))}>
          <Trash2 size={14}/>
        </Button>
      </div>
    })}
    <div><Button disabled={rows.length>=8} onClick={()=>change([...rows,{name:'',value:''}])}>
      <Plus size={14}/> Add a header
    </Button></div>
  </fieldset>
}

export function TrunkLeadFields() {
  return <div className="grid gap-2 sm:grid-cols-3">
    <Field label={factLabels.state}><input name="lead_state" placeholder="CA" maxLength={2} pattern="[a-zA-Z]{2}"/></Field>
    <Field label={factLabels.area_code}><input name="lead_area_code" placeholder="202" maxLength={3} inputMode="numeric" pattern="[0-9]{3}"/></Field>
    <Field label={factLabels.line_type}><select name="lead_line_type">
      <option value="">Unknown</option><option value="W">Wireless</option><option value="L">Landline</option><option value="V">VoIP</option>
    </select></Field>
  </div>
}

export function syntheticLead(form: FormData) {
  return Object.fromEntries(Object.keys(factLabels).flatMap(key=>{
    const value=String(form.get('lead_'+key)??'').trim().toUpperCase()
    return value?[[key,value]]:[]
  }))
}

const reasons = {
  eligible:'Eligible for this simulated call.',
  unconfigured:'This trunk needs a saved profile.',
  archived:'This trunk is archived.',
  draining:'This trunk is draining and skipped for new calls.',
  disabled:'This trunk is disabled.',
  routing_filter:'The dialed digits or lead facts did not meet the routing filters.',
  capacity_unknown:'Set occupied channels in the profile to model available capacity.',
  no_free_channels:'This scenario has no available trunk channels.',
}
type Result = {reason:keyof typeof reasons; version:number|null; free_channels:number|null; planned_digits:string|null}

export function TrunkRehearsal({ name, url, close }: { name:string; url:string; close:()=>void }) {
  const preview = useMutation({
    mutationFn: async (payload:object)=>(await apiRequest<Result>(url,{method:'POST',body:JSON.stringify(payload)})).data,
  })
  const result=preview.data
  return <Modal title={'Test call preview · '+name} onClose={close}>
    <form className="grid gap-3" onChange={()=>{if (!preview.isPending) preview.reset()}} onSubmit={event=>{
      event.preventDefault()
      const data = new FormData(event.currentTarget)
      const lead = syntheticLead(data)
      preview.mutate({digits:data.get('digits'),...(Object.keys(lead).length?{lead}:{})})
    }}>
      <p>Check the saved trunk with synthetic digits and lead details. No SIP traffic is sent.</p>
      <fieldset className="grid gap-3" disabled={preview.isPending}>
        <Field label="Test digits"><input name="digits" required pattern="[0-9*#]{1,32}" maxLength={32} inputMode="tel" placeholder="820"/></Field>
        <TrunkLeadFields/>
      </fieldset>
      <div><Button type="submit" variant="primary" disabled={preview.isPending}>{preview.isPending?'Checking trunk…':'Run preview'}</Button></div>
    </form>
    {preview.isError&&<ErrorState message={(preview.error instanceof ApiError ? Object.values(preview.error.fields)[0]:undefined)??preview.error.message}/>}
    {result&&<div role="status" className="settings-output">
      <strong>{reasons[result.reason]}</strong>
      {result.planned_digits!==null&&<p>Digits after tech prefix · {result.planned_digits}</p>}
      {result.free_channels!==null&&<p>Free trunk channels in this scenario · {result.free_channels}</p>}
      {result.version!==null&&<p>Saved profile revision · {result.version}</p>}
    </div>}
  </Modal>
}
