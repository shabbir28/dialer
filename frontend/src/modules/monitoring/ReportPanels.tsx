import { useState } from 'react'
import { DataTable } from '../../DataTable'
import { Button, RegisterSummary, Status } from '../../ui'
import { downloadInventory } from '../inventory-csv'
import type { Snapshot } from './Monitor'
import './realtime.css'

type HangupParty = 'agent'|'customer'|'system'
type Call = {id:string; direction:string; state:'Connected'|'Waiting'|'Dialing'; queue:string|null; agent:string|null;
  campaign:string|null; trunk:string|null; customer_number:string|null; hung_up_by:HangupParty|null; seconds:number; observed_at:string}
type RecentCall = {id:string; direction:string; queue:string|null; agent:string|null; campaign:string|null;
  customer_number:string|null; hung_up_by:HangupParty|null; seconds:number; ended_at:string}
type Agent = {id:string; name:string; state:string; campaign:string|null; observed_at:string|null}
type Campaign = {name:string; attempts:number; answered:number|null; waiting:number; connected:number; dialing:number;
  drop_percent:number|null; online:number}
type Carrier = {name:string; attempts:number; answered:number; pdd_ms:number}
type Sample = {at:string; channels:number; agents:number|null; attempts:number; answered:number; drop_percent:number|null}
type Observation = Omit<Snapshot['events'][number],'resource_id'> & {resource_id:string|number}
export type LiveReport = {source:'workspace'|'service-desk'|'after-hours';as_of:string;limited:boolean;
  attempts:number;answered:number;abandoned:number|null;calls:Call[];recent_calls:RecentCall[];agents:Agent[];campaigns:Campaign[];
  carriers:Carrier[];samples:Sample[]}

export type ReportView = 'overview'|'activity'|'concurrency'|'calls'|'system'

const activeAgent = (agent:Agent) => ['Ready','On call','Paused','Wrap-up'].includes(agent.state)
const time = (value:string|null) => value ? new Date(value).toLocaleString() : '—'
const percent = (value:number|null) => value === null ? '—' : value.toFixed(1)+'%'

function MetricBar({label,value,max}:{label:string;value:number;max:number}){
  return <span className="realtime-meter" role="meter" aria-label={label} aria-valuemin={0}
    aria-valuemax={max} aria-valuenow={value}><span style={{width:(value/max*100)+'%'}}/></span>
}

function Calls({rows, waiting=false}:{rows:Call[];waiting?:boolean}){
  return <DataTable title={waiting?'Calls waiting':'Live calls'} rows={rows} rowId={row=>row.id} pageSize={10}
    register={{recordName:'call',emptyDescription:'Try another campaign or data source.'}}
    initialSort={{id:'seconds',direction:'desc'}}
    empty={waiting?'No observed callers waiting':'No active calls in this view'}
    searchPlaceholder="Search call, queue or agent"
    filter={waiting?undefined:{label:'Direction',segmented:true,options:['Inbound','Outbound'].map(label=>({label,value:label.toLowerCase()})),
      match:(row,value)=>row.direction===value}}
    columns={[
      {id:'id',label:'Call',value:row=>row.id},
      {id:'direction',label:'Direction',value:row=>row.direction},
      {id:'state',label:'State',value:row=>row.state,render:row=><Status tone={row.state==='Connected'?'good':row.state==='Waiting'?'warn':'neutral'}>{row.state}</Status>},
      {id:'queue',label:'Queue',value:row=>row.queue??'—'},
      {id:'agent',label:'Agent',value:row=>row.agent??'—'},
      {id:'seconds',label:waiting?'Wait (s)':'Age (s)',value:row=>row.seconds},
    ]}/>
}

function Agents({rows}:{rows:Agent[]}){
  const filters=['Ready','On call','Paused','Wrap-up','Offline','Stale']
  return <DataTable title="Agent activity" rows={rows} rowId={row=>row.id} pageSize={10}
    register={{recordName:'agent',emptyDescription:'Try another campaign or data source.'}}
    searchPlaceholder="Search agent or campaign" empty="No observed agents in this view"
    filter={{label:'Agent state',segmented:true,options:filters.map(label=>({label,value:label})),match:(row,value)=>row.state===value}}
    columns={[
      {id:'name',label:'Agent',value:row=>row.name},
      {id:'state',label:'State',value:row=>row.state,render:row=><Status tone={row.state==='Ready'||row.state==='On call'?'good':row.state==='Stale'?'warn':'neutral'}>{row.state}</Status>},
      {id:'campaign',label:'Campaign',value:row=>row.campaign??'—'},
      {id:'observed',label:'Last observed',value:row=>row.observed_at??'',render:row=>time(row.observed_at)},
    ]}/>
}

function Campaigns({rows, select}:{rows:Campaign[];select:(campaign:string)=>void}){
  return <DataTable title="Campaigns" rows={rows} rowId={row=>row.name} pageSize={10}
    register={{recordName:'campaign',emptyDescription:'This view needs campaign observations or sample data.'}}
    empty="No mapped campaign observations" searchPlaceholder="Search campaigns"
    columns={[
      {id:'name',label:'Campaign',value:row=>row.name,render:row=><button className="text-link" type="button" onClick={()=>select(row.name)}>{row.name}</button>},
      {id:'attempts',label:'Attempts',value:row=>row.attempts},
      {id:'connected',label:'Connected',value:row=>row.connected},
      {id:'waiting',label:'Waiting',value:row=>row.waiting},
      {id:'online',label:'Agents online',value:row=>row.online},
      {id:'drop',label:'Drop rate',value:row=>row.drop_percent??'',render:row=>percent(row.drop_percent)},
    ]}/>
}

export function Activity({rows}:{rows:Observation[]}){
  const [limit,setLimit]=useState(50)
  return <div className="grid gap-3">
    <label className="field w-fit"><span>Event count</span><select aria-label="Event count" value={limit} onChange={event=>setLimit(Number(event.target.value))}>
      <option value={25}>25 events</option><option value={50}>50 events</option>
    </select></label>
    <DataTable title="Recent observations" date={row=>row.observed_at} rows={rows.slice(0,limit)} rowId={row=>row.event_id} pageSize={10}
      register={{recordName:'event',emptyDescription:'Choose a sample to inspect the event feed.'}}
      empty="No events recorded in this workspace" searchPlaceholder="Search event state or record"
      filter={{label:'Event type',segmented:true,options:[{label:'Calls',value:'call'},{label:'Agents',value:'agent'}],match:(row,value)=>row.source===value}}
      columns={[
        {id:'observed',label:'Observed at',value:row=>row.observed_at,render:row=>time(row.observed_at)},
        {id:'source',label:'Event type',value:row=>row.source},
        {id:'resource',label:'Record',value:row=>row.resource_id},
        {id:'state',label:'Event',value:row=>row.state},
      ]}/>
  </div>
}

function Trends({samples}:{samples:Sample[]}){
  const traces=[
    {title:'Call volume',current:'attempts',secondary:'answered',secondaryLabel:'answered'},
    {title:'Drop rate',current:'drop_percent',suffix:'%'},
    {title:'Agent supply',current:'agents'},
  ] as const
  return <section className="panel p-3">
    <h2 className="mb-2 font-semibold">Trends</h2>
    <div className="grid gap-3 md:grid-cols-3">
      {traces.map(trace=>{
        const points=samples.slice(-4).filter(row=>row[trace.current]!==null)
        const max=trace.current==='drop_percent'?100:Math.max(1,...points.map(row=>row[trace.current]??0))
        return <div key={trace.title} className="grid content-start gap-1">
          <h3 className="text-sm font-medium">{trace.title}</h3>
          {!points.length&&<p className="text-xs text-muted">No observations</p>}
          {points.map(row=><div key={row.at} className="grid grid-cols-[3.5rem_minmax(0,1fr)_auto] items-center gap-2 text-xs">
            <time dateTime={row.at}>{row.at.slice(11,16)}Z</time>
            <MetricBar label={trace.title} max={max} value={row[trace.current]??0}/>
            <span className="tabular-nums">{row[trace.current]}{'suffix' in trace?trace.suffix:''}
              {'secondary' in trace?' · '+row[trace.secondary]+' '+trace.secondaryLabel:''}</span>
          </div>)}
        </div>
      })}
    </div>
  </section>
}

function Concurrency({rows,history=false,asOf}:{rows:Sample[];history?:boolean;asOf:string}){
  const [minutes,setMinutes]=useState(120)
  const end=Date.parse(asOf)
  const visible=rows.filter(row=>Date.parse(row.at)>=end-minutes*60000)
  const max=Math.max(1,...visible.map(row=>row.channels))
  return <section className="grid min-w-0 gap-3">
    <div className="panel p-3">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <h2 className="font-semibold">{history?'Peak observed concurrency':'Channel activity'}</h2>
        {history&&<div className="flex flex-wrap items-end gap-2">
          <label className="field"><span>Time range</span><select aria-label="Time range" value={minutes} onChange={event=>setMinutes(Number(event.target.value))}>
            <option value={15}>Last 15 minutes</option><option value={30}>Last 30 minutes</option>
            <option value={60}>Last hour</option><option value={120}>Last 2 hours</option>
          </select></label>
          <Button disabled={!visible.length} onClick={()=>downloadInventory('concurrency-history.csv',[
            ['Observed at UTC','Active channels','Agents online'],
            ...visible.map(row=>[row.at,String(row.channels),row.agents===null?'':String(row.agents)]),
          ])}>Export CSV</Button>
        </div>}
      </div>
      {!visible.length?<p className="py-3 text-muted">No samples in this interval.</p>:
        <div className="grid gap-2 py-3" role="list" aria-label="Channel observations">
          {visible.slice(-8).map(row=><div key={row.at} role="listitem"
            className="grid grid-cols-[4rem_minmax(0,1fr)_3ch] items-center gap-2 text-xs">
            <time dateTime={row.at}>{row.at.slice(11,16)}Z</time>
            <MetricBar label="Active channels" max={max} value={row.channels}/>
            <span className="tabular-nums">{row.channels}</span>
          </div>)}
        </div>}
    </div>
    {history&&<DataTable title="Concurrency samples" rows={visible} rowId={row=>row.at} pageSize={12} empty="No concurrency samples"
      register={{recordName:'sample',emptyDescription:'Choose a time range with observations.'}}
      columns={[
        {id:'at',label:'Observed at',value:row=>row.at,render:row=>time(row.at)},
        {id:'channels',label:'Channels',value:row=>row.channels},
        {id:'agents',label:'Agents online',value:row=>row.agents??'—'},
      ]}/>}
  </section>
}

export function ReportPanels({report, snapshot, view, campaign, selectCampaign, sampleActivity}:{
  report:LiveReport;snapshot:Snapshot;view:ReportView;campaign:string;selectCampaign:(campaign:string)=>void;sampleActivity:boolean
}){
  const matching=<T extends {campaign:string|null}>(rows:T[])=>campaign?rows.filter(row=>row.campaign===campaign):rows
  const calls=matching(report.calls), agents=matching(report.agents)
  const selected=report.campaigns.find(row=>row.name===campaign)
  const count=(state:Call['state'])=>calls.filter(row=>row.state===state).length
  const waiting=calls.filter(row=>row.state==='Waiting')
  if(view==='activity'){
    const sampleEvents:Observation[]=report.source==='workspace'?[]:[
      ...report.calls.map((row):Observation=>({version:1,event_id:'call:'+row.id,source:'call',resource_id:row.id,state:row.state,observed_at:row.observed_at})),
      ...report.agents.flatMap((row):Observation[]=>row.observed_at?[{version:1,event_id:'agent:'+row.id,source:'agent',
        resource_id:row.name,state:row.state,observed_at:row.observed_at}]:[]),
    ].sort((a,b)=>b.observed_at.localeCompare(a.observed_at))
    return <Activity rows={sampleActivity?sampleEvents:snapshot.events}/>
  }
  if(view==='concurrency')return <Concurrency rows={report.samples} asOf={report.as_of} history/>
  if(view==='calls')return <Calls rows={calls}/>
  if(view==='system')return <DataTable title="Infrastructure observations" rows={snapshot.provider.infrastructure}
    rowId={row=>row.name} empty="No infrastructure observations"
    columns={[
      {id:'name',label:'Resource',value:row=>row.name},
      {id:'state',label:'Observed state',value:row=>row.state},
      {id:'freshness',label:'Freshness',value:row=>row.freshness,render:row=><Status tone={row.freshness==='fresh'?'good':'warn'}>{row.freshness}</Status>},
      {id:'time',label:'Observed at',value:row=>row.observed_at,render:row=>time(row.observed_at)},
    ]}/>
  return <div className="realtime-overview grid min-w-0 gap-3">
    <RegisterSummary metrics={[
      {label:'Calls dialing',value:selected?.dialing??count('Dialing')},
      {label:'Active calls',value:selected?selected.dialing+selected.connected+selected.waiting:calls.length},
      {label:'Calls waiting',value:selected?.waiting??waiting.length},
      {label:'Agents online',value:selected?.online??agents.filter(activeAgent).length},
      {label:'Agents ready',value:campaign&&report.source==='workspace'?'—':agents.filter(agent=>agent.state==='Ready').length},
      {label:'Agents on a call',value:campaign&&report.source==='workspace'?'—':agents.filter(agent=>agent.state==='On call').length},
      {label:'Attempts',value:selected?.attempts??report.attempts},
      {label:'Answered',value:selected?(selected.answered??'—'):report.answered},
      {label:'Drop rate',value:percent(selected?selected.drop_percent:
        report.abandoned===null||!report.attempts?null:100*report.abandoned/report.attempts)},
    ]}/>
    {!campaign&&<Trends samples={report.samples}/>}
    <div className="grid min-w-0 gap-3 xl:grid-cols-2">
      {!campaign&&<Concurrency rows={report.samples} asOf={report.as_of}/>}
      {!campaign&&<DataTable title="Carrier stats" rows={report.carriers} rowId={row=>row.name} pageSize={5}
        register={{recordName:'carrier',emptyDescription:'Carrier performance needs call attribution.'}}
        empty="No call outcomes attributed to a carrier"
        columns={[
          {id:'name',label:'Carrier',value:row=>row.name},
          {id:'attempts',label:'Attempts',value:row=>row.attempts},
          {id:'answered',label:'Answered',value:row=>row.answered},
          {id:'asr',label:'Answer rate',value:row=>row.answered/row.attempts,render:row=>percent(100*row.answered/row.attempts)},
          {id:'pdd',label:'Setup delay (ms)',value:row=>row.pdd_ms},
        ]}/>}
    </div>
    <Campaigns rows={report.campaigns} select={selectCampaign}/>
    <Calls rows={waiting} waiting/>
    <Agents rows={agents}/>
    <Activity rows={snapshot.events}/>
  </div>
}
