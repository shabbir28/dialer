import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { ActionForm, opt, type InputField } from './forms'

type Rate={id:number;carrier_id:number;currency:string;micros_per_minute:number;effective_at:string}
type Entry={created_at:string;id:number;reference:string;currency:string;reported_seconds:number;reported_minor:number;expected_minor:number|null;difference_minor:number|null;status:string}
interface Group {currency:string;status:string;records:number;reported_minor:number;expected_minor:number|null}
const money=(amount:number|null,currency:string)=>amount===null?'—':new Intl.NumberFormat(undefined,{style:'currency',currency}).format(amount/(currency==='JPY'?1:100))
export function Billing(){const {orgId}=useWorkspace();return orgId?<Finance key={orgId} org={orgId}/>:<EmptyState title="Select an organization"/>}
function Finance({org}:{org:number}) {
  const {session,organizations,notify}=useWorkspace()
  const canWrite=!!session?.permissions.includes('billing.manage') && ['owner','manager'].includes(organizations.find(o=>o.id===org)?.role??'')
  const base='/api/v1/organizations/'+org
  const cache=useQueryClient()
  const [tab,setTab]=useState<'rates'|'entries'>('rates')
  const [form,setForm]=useState<'rate'|'reconcile'|null>(null)
  const rates=useQuery({queryKey:['billing',org,'rates'],queryFn:({signal})=>readDirectory<Rate>(base+'/billing/rates',signal)})
  const entries=useQuery({queryKey:['billing',org,'entries'],queryFn:({signal})=>readDirectory<Entry>(base+'/billing/reconciliations',signal)})
  const summary=useQuery({queryKey:['billing',org,'summary'],queryFn:({signal})=>apiRequest<{currencies:Group[]}>(base+'/billing/summary',{signal})})
  const carriers=useQuery({queryKey:['billing',org,'carriers'],enabled:canWrite,queryFn:({signal})=>readDirectory<{id:number;name:string;kind:string}>(base+'/carrier-assets',signal)})
  const calls=useQuery({queryKey:['billing',org,'calls'],enabled:canWrite,queryFn:({signal})=>readDirectory<{id:number;correlation_id:string}>(base+'/calls',signal)})
  let fields:InputField[]=[{name:'carrier_id',label:'Carrier',type:'select',options:(carriers.data??[]).filter(c=>c.kind==='carrier').map(c=>opt(c.id,c.name))},
    {name:'currency',label:'Currency',type:'select',options:['USD','EUR','GBP','JPY'].map(c=>opt(c))}]
  fields=fields.concat(form==='rate'?[
    {name:'effective_at',label:'Effective from (local time)',type:'datetime-local'},
    {name:'micros_per_minute',label:'Rate in millionths of a currency unit per minute',type:'number',min:0,max:100000000},
  ]:[
    {name:'call_id',label:'Synthetic call',type:'select',options:(calls.data??[]).map(c=>opt(c.id,c.correlation_id))},
    {name:'reference',label:'Carrier usage reference',maxLength:64},{name:'reported_seconds',label:'Reported seconds',type:'number',min:0,max:604800},
    {name:'reported_minor',label:'Reported charge in minor units',type:'number',min:0,max:999999999999},
  ])
  const selected=tab==='rates'?rates:entries
  return <><PageHeader title="Billing and rates" description="Versioned carrier rates and synthetic usage reconciliation">{canWrite && <Button variant="primary" onClick={()=>setForm(tab==='rates'?'rate':'reconcile')}>{tab==='rates'?'Add rate version':'Reconcile usage'}</Button>}</PageHeader>
    {summary.isError?<ErrorState message={summary.error.message} retry={()=>void summary.refetch()}/>: summary.data?.data.currencies.length ?
      <DataTable title="Reconciled charges by currency" rows={summary.data.data.currencies} rowId={r=>r.currency+r.status} columns={[
        {id:'currency',label:'Currency',value:r=>r.currency},{id:'status',label:'Result',value:r=>r.status},{id:'records',label:'Records',value:r=>r.records},
        {id:'reported',label:'Reported',value:r=>money(r.reported_minor,r.currency)},{id:'expected',label:'Calculated',value:r=>money(r.expected_minor,r.currency)}]}/> : null}
    <Tabs label="Billing view" tabs={[{id:'rates',label:'Rate history'},{id:'entries',label:'Reconciliations'}]} value={tab} onChange={setTab}/>
    {selected.isLoading?<Skeleton label="Loading finance records"/>:selected.isError?<ErrorState message={selected.error.message} retry={()=>void selected.refetch()}/>:tab==='rates'?
      <DataTable title="Rate history" rows={rates.data??[]} rowId={r=>r.id} columns={[
        {id:'id',label:'Version ID',value:r=>r.id},{id:'carrier',label:'Carrier ID',value:r=>r.carrier_id},{id:'currency',label:'Currency',value:r=>r.currency},
        {id:'rate',label:'Rate per minute',value:r=>(r.micros_per_minute/1000000).toFixed(6)},{id:'start',label:'Effective from',value:r=>new Date(r.effective_at).toLocaleString()}]}/>:
      <DataTable title="Usage reconciliation" date={r=>r.created_at} rows={entries.data??[]} rowId={r=>r.id} columns={[
        {id:'ref',label:'Carrier reference',value:r=>r.reference},{id:'currency',label:'Currency',value:r=>r.currency},{id:'seconds',label:'Seconds',value:r=>r.reported_seconds},
        {id:'reported',label:'Reported',value:r=>money(r.reported_minor,r.currency)},{id:'difference',label:'Difference',value:r=>money(r.difference_minor,r.currency)},
        {id:'status',label:'Result',value:r=>r.status,render:r=><Status tone={r.status==='matched'?'good':'warn'}>{r.status.replaceAll('_',' ')}</Status>}]}/>}
    {form && <ActionForm title={form==='rate'?'Add rate version':'Reconcile synthetic usage'} fields={fields} close={()=>setForm(null)} submit={v=>{
      const value=form==='rate'?{carrier_id:Number(v.carrier_id),currency:v.currency,micros_per_minute:Number(v.micros_per_minute),effective_at:new Date(v.effective_at!).toISOString().replace(/\.\d{3}Z$/,'Z')}:
        {carrier_id:Number(v.carrier_id),currency:v.currency,reference:v.reference,call_id:Number(v.call_id),reported_minor:Number(v.reported_minor),reported_seconds:Number(v.reported_seconds)}
      return apiRequest(base+'/billing/'+(form==='rate'?'rates':'reconciliations'),{method:'POST',body:JSON.stringify(value)})
    }} complete={async()=>{await cache.invalidateQueries({queryKey:['billing',org]});setForm(null);notify('Finance record saved')}}/>}
  </>
}
