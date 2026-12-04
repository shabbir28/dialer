import type { Column } from '../../DataTable'
import { Status } from '../../ui'

export type OutboundRow = { id:number; name:string; version:number; fields:Record<string,string|number>; apiMapping?:boolean }
type RegisterConfig = {
  metrics(rows:OutboundRow[]): {label:string;value:string|number}[]
  columns: Column<OutboundRow>[]
  search(row:OutboundRow):string
  heading:string
  submit:string
  emptyDescription: string
  description(rows:OutboundRow[]):string
  editorDescription: string
  panelGroups?: Record<string,Record<string,string[]>>
}

const value=(row:OutboundRow,key:string,fallback:string|number='—')=>row.fields[key] ?? fallback
const count=(rows:OutboundRow[],match:(row:OutboundRow)=>boolean)=>rows.filter(match).length
const status=(id:string,label:string,run:(row:OutboundRow)=>string,good:string):Column<OutboundRow>=>({
  id,label,value:run,render:row=><Status tone={run(row)===good?'good':'neutral'}>{run(row)}</Status>,
})
const col=(id:string,label:string,fallback?:string|number):Column<OutboundRow>=>({id,label,value:row=>value(row,id,fallback)})
const name=(label='Name'):Column<OutboundRow>=>({id:'name',label,value:row=>row.name,render:row=><strong>{row.name}</strong>})
const active=(row:OutboundRow)=>String(value(row,'status','Active')).toLowerCase()==='active'
const live=(row:OutboundRow)=>value(row,'active','Yes')==='Yes'
const numbers=(row:OutboundRow)=>Math.max(0,String(row.fields.numbers_csv??'').trim().split('\n').length-1)
const usesCidApi=(row:OutboundRow)=>!!row.apiMapping||row.fields.strategy==='CID API'
const poolNumbers=(rows:OutboundRow[])=>rows.filter(row=>!usesCidApi(row)).reduce((sum,row)=>sum+numbers(row),0)
const includes=(row:OutboundRow,...fields:string[])=>[row.name,...fields.map(key=>row.fields[key])].filter(Boolean).join(' ')
const headers=(row:OutboundRow)=>String(row.fields.sip_headers??'').split('\n').filter(Boolean).length
export const vendorCost = (cents:number) => (cents / 100).toFixed(2)

export const outboundCatalog:Partial<Record<string,RegisterConfig>>={
  conferences:{
    heading:'conference room',submit:'Create room',editorDescription:'Set the extension, capacity and access for a local conference room.',
    description:()=> 'Manage conference rooms and their configured capacity.',
    emptyDescription:'Create a room to set its extension and seat limit.',
    panelGroups:{Room:{Identity:['name','extension','seats','open'],Access:['guest_pin','clear_guest_pin','host_pin','clear_host_pin']},
      'Who’s in it':{'Room preferences':['announce','record','alone_music']}},
    metrics:rows=>[{label:'Rooms',value:rows.length},{label:'Open',value:count(rows,row=>value(row,'open','Yes')==='Yes')},
      {label:'Configured seats',value:rows.reduce((sum,row)=>sum+Number(row.fields.seats??0),0)}],
    columns:[col('extension','Dial'),name('Room'),col('seats','Seats','No limit'),status('open','Status',row=>value(row,'open','Yes')==='Yes'?'Open':'Closed','Open')],
    search:row=>includes(row,'extension'),
  },
  'lead-vendors':{
    heading:'lead vendor',submit:'Create vendor',editorDescription:'Record the supplier and its usual lead cost.',
    description:rows=>rows.length?`${count(rows,active)} active out of ${rows.length} vendors.`:'Track where lead lists came from and the usual cost per lead.',
    emptyDescription:'Add a supplier to make it available when setting up lead lists.',
    metrics:rows=>[{label:'Vendors',value:rows.length},{label:'Active',value:count(rows,active)}],
    columns:[name('Vendor'),col('contact','Contact'),col('email','Email'),col('phone','Phone'),{...col('cost','Usual cost per lead'),
      render:row=>vendorCost(Number(row.fields.cost??0))},
      status('status','Status',row=>active(row)?'Active':'Inactive','Active')],
    search:row=>includes(row,'contact','email'),
  },
  'caller-id-sources':{
    heading:'caller ID source',submit:'Create source',editorDescription:'Configure how campaigns select a caller ID and maintain the number pool.',
    description:rows=>{
      const total=poolNumbers(rows)
      return rows.length?`${rows.length} ${rows.length===1?'source':'sources'} with ${total} ${total===1?'number':'numbers'}.`:'Manage caller ID number pools and API mappings.'
    },
    emptyDescription:'Add a number pool or a CID API mapping for campaigns to use.',
    panelGroups:{Settings:{General:['name','description','strategy'], 'Limits and caller ID':['prefix','daily_limit','status']},
      Numbers:{'Number pool':['pool','cid_api_id'],'Import numbers':['numbers_csv']}},
    metrics:rows=>[{label:'Number pools',value:count(rows,row=>!usesCidApi(row))},
      {label:'CID APIs',value:count(rows,usesCidApi)},{label:'Active',value:count(rows,active)},{label:'Numbers held',value:poolNumbers(rows)}],
    columns:[name(),{id:'strategy',label:'Type',value:row=>row.apiMapping?'CID API':value(row,'strategy','Random'),
      render:row=><Status>{row.apiMapping?'CID API':value(row,'strategy','Random')}</Status>},col('description','What it is for'),
      {id:'numbers',label:'Numbers',value:row=>usesCidApi(row)?'Per call':numbers(row)},
      status('status','Status',row=>active(row)?'Active':'Inactive','Active')],
    search:row=>includes(row,'description','pool'),
  },
  'cid-apis':{
    heading:'CID API',submit:'Create source',editorDescription:'Define the fields in the caller ID response.',
    description:()=> 'Map caller ID responses using synthetic test data.',emptyDescription:'Add an API mapping before testing a sample response.',
    metrics:rows=>[{label:'CID APIs',value:rows.length},{label:'Active',value:count(rows,active)}],
    columns:[name(),col('method','Method'),col('number_path','Number path'),col('timeout','Timeout (ms)'),status('status','Status',row=>active(row)?'Active':'Inactive','Active')],
    search:row=>includes(row,'description','number_path'),
  },
  'transfer-destinations':{
    heading:'transfer destination',submit:'Create destination',editorDescription:'Set the number, priority and SIP options for a local transfer rule.',
    description:rows=>rows.length?`${count(rows,live)} of ${rows.length} transfer ${rows.length===1?'rule':'rules'} enabled for rehearsal.`:'Set the number and routing preferences for transfer rehearsals.',
    emptyDescription:'Add a destination before configuring its trunk and SIP headers.',
    panelGroups:{Routing:{'The rule':['name','target','priority','active'],'Caller ID and codec':['caller_id','fixed_number','codec']},
      Trunk:{Connection:['trunk_code','trunk_host','trunk_port','transport'],Authentication:['trunk_auth','tech_prefix']},
      'SIP headers':{'Custom SIP headers':['sip_headers']}},
    metrics:rows=>[{label:'Destinations',value:rows.length},{label:'Live',value:count(rows,live)},{label:'Carry SIP headers',value:count(rows,row=>headers(row)>0)}],
    columns:[col('priority','Pri'),name(),col('target','Number dialed'),{id:'caller_id',label:'Caller ID',
      value:row=>row.fields.caller_id==='Fixed number'?row.fields.fixed_number??'Unset':'From the campaign'},
      {id:'sip_headers',label:'Headers',value:headers,render:row=>headers(row)?headers(row):'—'},
      {id:'groups',label:'User groups',value:()=>'Unavailable'},status('active','State',row=>live(row)?'Live':'Off','Live')],
    search:row=>includes(row,'target','trunk_host'),
  },
  'remote-agents':{
    heading:'remote agent',submit:'Create remote agent',editorDescription:'Choose where the agent answers and configure capacity and safety limits.',
    description:rows=>rows.length?`${count(rows,live)} of ${rows.length} remote ${rows.length===1?'agent':'agents'} configured to take calls.`:'Set where remote agents answer and how many lines they can take.',
    emptyDescription:'Add a remote agent to assign an answer destination and plan line capacity.',
    panelGroups:{Setup:{'Who it is':['name','answer_target','endpoint'],Capacity:['lines','campaign_id','active']},
      'Safety limits':{'Rejections and call length':['max_rejections','max_call_seconds']}},
    metrics:rows=>[{label:'Remote agents',value:rows.length},
      {label:'Open lines',value:rows.filter(live).reduce((sum,row)=>sum+Number(row.fields.lines??0),0)},
      {label:'Seats short',value:'Unverified'}],
    columns:[name(),col('endpoint','Answers at'),col('lines','Open lines'),col('campaign_id','Campaign'),
      status('active','Status',row=>live(row)?'Taking calls':'Off','Taking calls')],
    search:row=>row.name,
  },
}
