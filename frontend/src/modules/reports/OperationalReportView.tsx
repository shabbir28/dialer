import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { DataTable } from '../../DataTable'
import { Button, ErrorState, RegisterSummary, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { downloadInventory } from '../inventory-csv'
import { ReportHeader, ReportRangeControl, type ReportHeading, type ReportPeriod } from './ReportLayout'

type RowValue = string | number | null
type Option = {value:string|number;label:string}
type ReportData = {
  columns:string[];rows:RowValue[][];metrics:{label:string;value:RowValue}[];
  options:Option[];page:number;per_page:number;total:number
}
type FieldKey = 'search'|'category'|'queue'|'direction'|'state'|'target'|'group'|'currency'
type Field = {key:FieldKey;label:string;options?:Option[];defaultValue?:string|number;required?:boolean}
type ReportDefinition = {fields:Field[];note?:string;library?:string;timeline?:boolean}
const options=(choices:string[]):Option[]=>choices.map(label=>({label,value:label.toLowerCase()}))
const category:Field={key:'category',label:'Disposition category'}
const direction:Field={key:'direction',label:'Direction',options:options(['Inbound','Outbound','Unknown'])}
const state:Field={key:'state',label:'Call state',options:options(['Active','Completed','Incomplete'])}
const queue:Field={key:'queue',label:'Queue'}
const search:Field={key:'search',label:'Search call ID, reference or queue'}
const timestampColumn=/(?: at$|time$|until$|^When$|^Last observation$)/i
const slaColumnLabels: Record<string, string> = { 'Ended without answer': 'Ended unanswered', 'Observed SLA %': 'SLA %' }

export const operationalReports={
  'disposition-summary':{fields:[category],note:'Share uses the disposition records in the selected date range and category filter.'},
  'disposition-report':{fields:[category,{key:'search',label:'Search call ID or disposition'}],
    note:'Agent attribution is unavailable.'},
  callbacks:{fields:[{key:'state',label:'Status',options:options(['Pending','Cancelled'])},{key:'search',label:'Search callback ID'}],
    note:'The date range uses scheduled time. Completed callbacks require an observed outcome.'},
  'inbound-sla':{fields:[queue,{key:'target',label:'SLA target',options:[10,20,30,60].map(value=>({value,label:value+' seconds'})),defaultValue:20,required:true}],
    note:'Observed SLA is answered within the target from first observed call start, divided by offered calls with a queue.'},
  'inbound-calls':{fields:[queue,state,search],timeline:true},
  'call-history':{fields:[direction,state,search],timeline:true},
  recordings:{fields:[direction,{key:'search',label:'Search label or call ID'}],library:'/recordings',
    note:'The date range uses observed call time. Playback is available in the recording library according to retention and consent.'},
  'admin-activity':{fields:[{key:'search',label:'Search action or actor ID'}]},
  'agent-calls':{fields:[direction,{key:'search',label:'Search agent name'}],
    note:'Softphone calls per agent. A call is connected when its recorded outcome is completed; contact % is connected divided by all calls.'},
  'calls-by-day':{fields:[direction],note:'Softphone calls per calendar day in the selected time zone.'},
  'calls-by-hour':{fields:[direction],note:'Softphone calls per hour of day (0-23) in the selected time zone, summed over the date range.'},
  'agent-dispositions':{fields:[{key:'search',label:'Search disposition'}],note:'Dispositions saved by agents on softphone calls.'},
  timeclock:{fields:[{key:'search',label:'Search agent name'}],note:'Clocked time per agent per day in the selected time zone. A clock-in with no clock-out counts up to now.'},
  'timeclock-detail':{fields:[{key:'search',label:'Search agent name'}],note:'Every clock-in and clock-out in the date range.'},
  'timeclock-status':{fields:[{key:'search',label:'Search agent or user group'}],note:'Who is clocked in right now. The date range does not apply.'},
  'group-hourly':{fields:[direction],note:'Softphone calls per user group and hour of day (0-23) in the selected time zone. Agents with no group are listed as (no group).'},
  transfers:{fields:[direction,{key:'search',label:'Search agent name'}],note:'Softphone calls that were transferred, per agent. Connected means the call outcome was completed.'},
  'call-control-audit':{fields:[{key:'search',label:'Search operation, call ID or client'}],note:'Every call-control request in the date range and the client that made it. Request details are not shown.'},
  'schedule-adherence':{fields:[{key:'search',label:'Search agent or shift'}],note:'Scheduled shift minutes against clocked minutes per agent and day, for days that have already started. Adherence is clocked time up to the scheduled time, divided by scheduled time.'},
  'system-summary':{fields:[],note:'Counts read from this workspace now. Agent states are the last observation per agent.'},
  'server-health':{fields:[],note:'Only what this application can measure. Host CPU, memory, disk, Redis and channel counts are not collected.'},
  'billing-usage':{fields:[{key:'group',label:'Group by',options:options(['Day','Carrier','Direction']),defaultValue:'day',required:true},
    {key:'currency',label:'Currency'}],note:'The date range uses reconciliation time. Costs are reported in each currency’s minor units.'},
} as const satisfies Record<string,ReportDefinition>
export type OperationalReportId=keyof typeof operationalReports

export function isOperationalReport(value:string|undefined):value is OperationalReportId{
  return !!value&&Object.hasOwn(operationalReports,value)
}

export function OperationalReportView({id,orgId,range,editRange,initial,...heading}:{
  id:OperationalReportId;orgId:number;range:ReportPeriod;editRange:()=>void;initial?:Partial<Record<FieldKey,string|number>>
} & ReportHeading){
  const {session}=useWorkspace()
  const prefix=session?.permissions.includes('identity.users.read')?'/admin':'/tools'
  const view:ReportDefinition=operationalReports[id]
  const [filter,setFilter]=useState<Partial<Record<FieldKey,string|number>>>(initial??{})
  const [searchTerm,setSearchTerm]=useState('')
  const [page,setPage]=useState(1)
  const [size,setSize]=useState(25)
  const result=useQuery({
    queryKey:['operational-report',session?.id,orgId,id,range,filter,page,size],
    queryFn:({signal})=>apiRequest<ReportData>('/api/v1/organizations/'+orgId+'/reports/operations',{
      method:'POST',signal,body:JSON.stringify({report:id,...range,filter,page,per_page:size}),
    }).then(response=>response.data),
  })
  const data=result.data
  const setValue=(key:FieldKey,value:string|number)=>{
    setFilter(previous=>{
      const next={...previous}
      if(value==='')delete next[key]
      else next[key]=value
      return next
    })
    setPage(1)
  }
  const dateFormat=new Intl.DateTimeFormat(undefined,{timeZone:range.timezone,dateStyle:'medium'})
  const timeFormat=new Intl.DateTimeFormat(undefined,{timeZone:range.timezone,timeStyle:'medium'})
  const displayValue=(value:RowValue,label:string)=>{
    if(value===null)return '—'
    if(typeof value!=='string')return value
    if(label==='State'||label==='Direction')return <span className="whitespace-nowrap">{value}</span>
    if(!timestampColumn.test(label))return value
    const iso=value.replace(' ','T').replace(/([+-]\d{2})$/,'$1:00')
    const observed=new Date(iso)
    return Number.isNaN(observed.getTime())?value:<time dateTime={observed.toISOString()} className="whitespace-nowrap">
      {dateFormat.format(observed)}<span className="block text-muted">{timeFormat.format(observed)}</span>
    </time>
  }

  return <section className="report-detail" aria-label={heading.name+' workspace'}>
    <ReportHeader {...heading}>
        <Status>Workspace</Status>
        <Button onClick={()=>void result.refetch()} disabled={result.isFetching}>Refresh</Button>
        <Button variant="primary" disabled={!data?.rows.length||result.isFetching} onClick={()=>{
          if(data)downloadInventory(id+'-page-'+page+'.csv',[data.columns,...data.rows])
        }}>Export page CSV</Button>
        {view.library&&<Link className="btn btn-secondary" to={prefix+view.library}>Open recording library</Link>}
    </ReportHeader>
    {data && <RegisterSummary metrics={data.metrics.map(metric=>({...metric,value:metric.value??'—'}))}/>}
    <form className="report-toolbar" onSubmit={event=>{event.preventDefault();setValue('search',searchTerm.trim())}}>
      <ReportRangeControl range={range} onEdit={editRange} />
      {view.fields.map(field=>field.key==='search'?
        <div key={field.key} className="report-search-field">
          <label className="field"><span>Search</span><input aria-label={field.label} placeholder={field.label.replace(/^Search /,'')}
            value={searchTerm} maxLength={80}
            onChange={event=>setSearchTerm(event.target.value)}/></label>
          <Button type="submit">Search</Button>
        </div>:
        <label key={field.key} className="field"><span>{field.label}</span>
          <select aria-label={field.label} value={filter[field.key]??field.defaultValue??''} onChange={event=>{
            const value=event.target.value
            setValue(field.key,value&&['target','category'].includes(field.key)?Number(value):value)
          }}>
            {!field.required&&<option value="">All</option>}
            {(field.options??data?.options??[]).map(item=><option key={item.value} value={item.value}>{item.label}</option>)}
          </select>
        </label>)}
      {Object.keys(filter).length>0&&<Button onClick={()=>{setFilter({});setSearchTerm('');setPage(1)}}>Clear filters</Button>}
    </form>
    {view.note&&<p className="report-note">{view.note}</p>}
    {result.isPending?<Skeleton label="Loading report"/>:result.isError?
      <ErrorState message={result.error.message} retry={()=>void result.refetch()}/>:data&&
        <DataTable<{values:RowValue[];index:number}> title={heading.name+' results'} rows={data.rows.map((values,index)=>({values,index}))} rowId={row=>row.index}
          className="operational-report-table report-result-table"
          searchable={false} serverPage={{page,size,total:data.total,change:setPage,resize:next=>{setSize(next);setPage(1)}}} empty="No workspace records in this date range"
          register={{recordName:'record',emptyDescription:'Widen the date range or clear a filter.'}}
          columns={data.columns.map((label,index)=>({id:String(index),label:id==='inbound-sla'?(slaColumnLabels[label]??label):label,
            value:row=>row.values[index]??'',
            render:row=>displayValue(row.values[index]??null,label)}))}
          actions={view.timeline&&session?.permissions.includes('calls.read')?row=>
            <Link className="btn btn-secondary whitespace-nowrap" to={prefix+'/call-history?call='+row.values[0]}>View timeline</Link>:undefined}/>
    }
  </section>
}
