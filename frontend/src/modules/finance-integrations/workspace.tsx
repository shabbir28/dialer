import { Link } from 'react-router-dom'
import { ApiKeys } from './ApiKeys'
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Cable, CircleDollarSign } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, EmptyState, ErrorState, Field, Modal, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import type { WorkspacePage } from '../../workspace-types'
import { readDirectory } from '../organizations/directory'
import { Billing } from './billing'
import { ActionForm, opt, type InputField } from './forms'

type View = 'clients'|'subscriptions'|'deliveries'|'mappings'
type Action = {mode:'subscription'|'delivery'|'mapping'|'preview'; id?:number; fields?:Record<string,string>;direction?:string}
type Subscription = {id:number; name:string; created_at:string}
type Delivery = {created_at:string; id:number; call_id:number; subscription_id:number; state:string; attempts:number;event_id:string}
type Mapping = {created_at:string; id:number;name:string;direction:string;fields:Record<string,string>}
const tabs:{id:View;label:string}[]=[{id:'clients',label:'API clients'},{id:'subscriptions',label:'Subscriptions'},{id:'deliveries',label:'Deliveries'},{id:'mappings',label:'CRM mappings'}]
const localFields=['lead_status','list_code','campaign_code']
const externalFields=['status','list','campaign']
function Integrations(){const {orgId}=useWorkspace();return orgId?<IntegrationPanel key={orgId} org={orgId}/>:<EmptyState title="Select an organization"/>}
function IntegrationPanel({org}:{org:number}) {
  const {session,organizations,notify}=useWorkspace()
  const cache=useQueryClient()
  const base='/api/v1/organizations/'+org
  const url=base+'/integrations'
  const role=organizations.find(o=>o.id===org)?.role
  const write=!!session?.permissions.includes('integrations.manage') && (role==='manager'||role==='owner')
  const [tab,setTab]=useState<View>('clients')
  const [action,setAction]=useState<Action|null>(null)
  const [preview,setPreview]=useState<Record<string,string>|null>(null)
  const subs=useQuery({queryKey:['integrations',org,'subscriptions'],enabled:tab==='subscriptions',queryFn:({signal})=>readDirectory<Subscription>(url+'/subscriptions',signal)})
  const deliveries=useQuery({queryKey:['integrations',org,'deliveries'],enabled:tab==='deliveries',queryFn:({signal})=>readDirectory<Delivery>(url+'/deliveries',signal)})
  const maps=useQuery({queryKey:['integrations',org,'mappings'],enabled:tab==='mappings',queryFn:({signal})=>readDirectory<Mapping>(url+'/mappings',signal)})
  const calls=useQuery({queryKey:['integrations',org,'calls'],enabled:action?.mode==='delivery',queryFn:({signal})=>readDirectory<{id:number;correlation_id:string;ended_at:string|null;has_gaps:boolean}>(base+'/calls',signal)})
  const selected={subscriptions:subs,deliveries,mappings:maps}[tab === 'clients' ? 'subscriptions' : tab]
  let title='', fields:InputField[]=[]
  if(action){
    switch(action.mode){
      case 'subscription':title='Add local subscription';fields=[{name:'name',label:'Subscription name',maxLength:100}];break
      case 'delivery':title='Deliver signed synthetic event';fields=[{name:'call_id',label:'Completed synthetic call',type:'select',options:(calls.data??[]).filter(c=>!c.has_gaps&&c.ended_at).map(c=>opt(c.id,c.correlation_id))}];break
      case 'mapping':title='Create CRM field mapping';fields=[{name:'name',label:'Mapping name',maxLength:100},{name:'direction',label:'Direction',type:'select',options:['import','export'].map(x=>opt(x))},
        ...localFields.map((name):InputField=>({name,label:name.replaceAll('_',' '),type:'select',options:[opt('omit','Omit'),...externalFields.map(x=>opt(x))],initial:'omit'}))];break
      case 'preview':title='Preview approved record';fields=(action.direction==='import'?Object.values(action.fields??{}):Object.keys(action.fields??{})).map(name=>({name,label:name.replaceAll('_',' '),maxLength:40}));break
    }
  }
  async function save(v:Record<string,string>) {
    if(!action)return
    const post=(path:string,body:unknown)=>apiRequest(url+path,{method:'POST',body:JSON.stringify(body)})
    switch(action.mode){
      case 'subscription':await post('/subscriptions',{name:v.name});break
      case 'delivery':await post('/subscriptions/'+action.id+'/deliveries',{call_id:Number(v.call_id)});break
      case 'mapping': {const fieldMap=Object.fromEntries(localFields.filter(k=>v[k]&&v[k]!=='omit').map(k=>[k,v[k]]));if(!Object.keys(fieldMap).length)throw new Error('Select at least one CRM field.');if(new Set(Object.values(fieldMap)).size!==Object.keys(fieldMap).length)throw new Error('Each CRM field must map once.');await post('/mappings',{name:v.name,direction:v.direction,fields:fieldMap});break}
      case 'preview': {const response=await apiRequest<{record:Record<string,string>}>(url+'/mappings/'+action.id+'/preview',{method:'POST',body:JSON.stringify({record:v})});setPreview(response.data.record);break}
    }
  }
  return <><PageHeader title="Integrations" description="Application access, synthetic webhook deliveries and approved field mappings">
    {write&&(tab==='subscriptions'||tab==='mappings')&&<Button variant="primary" onClick={()=>setAction({mode:tab==='subscriptions'?'subscription':'mapping'})}>{tab==='subscriptions'?'Add subscription':'Create mapping'}</Button>}
    </PageHeader><Tabs label="Integration view" tabs={tabs} value={tab} onChange={setTab}/>
    {tab==='clients'? <section className="panel p-4"><h2>API keys</h2><p className="my-2 text-muted">Manage application keys and their allowed operations.</p>
      <Link className="btn btn-primary" to={session?.permissions.includes('identity.users.read')?'/admin/api-keys':'/tools/api-keys'}>Manage API keys</Link></section>
    :selected.isLoading?<Skeleton label="Loading integrations"/>:selected.isError?<ErrorState message={selected.error.message} retry={()=>void selected.refetch()}/>:<>
    {tab==='subscriptions'&&<DataTable title="Local synthetic subscriptions" date={r=>r.created_at} rows={subs.data??[]} rowId={r=>r.id} columns={[
      {id:'name',label:'Subscription',value:r=>r.name},{id:'created',label:'Created',value:r=>new Date(r.created_at).toLocaleString()},{id:'event',label:'Event',value:()=>'call.completed'}]}
      actions={write?r=><Button onClick={()=>setAction({mode:'delivery',id:r.id})}>Queue event</Button>:undefined}/>}
    {tab==='deliveries'&&<DataTable title="Delivery receipts" date={r=>r.created_at} rows={deliveries.data??[]} rowId={r=>r.id} columns={[
      {id:'event',label:'Event ID',value:r=>r.event_id},{id:'call',label:'Call ID',value:r=>r.call_id},{id:'attempts',label:'Attempts',value:r=>r.attempts},
      {id:'status',label:'Status',value:r=>r.state,render:r=><Status tone={r.state==='delivered'?'good':'warn'}>{r.state}</Status>}]}/>}
    {tab==='mappings'&&<DataTable title="Approved field mappings" date={r=>r.created_at} rows={maps.data??[]} rowId={r=>r.id} columns={[
      {id:'name',label:'Mapping',value:r=>r.name},{id:'dir',label:'Direction',value:r=>r.direction},{id:'fields',label:'Fields',value:r=>Object.entries(r.fields).map(([local,crm])=>r.direction==='export'?local+' → '+crm:crm+' → '+local).join(', ')}]}
      actions={r=><Button onClick={()=>setAction({mode:'preview',id:r.id,fields:r.fields,direction:r.direction})}>Preview</Button>}/>}</>}
    {action&&<ActionForm title={title} fields={fields} close={()=>setAction(null)} submit={save} primary={action.mode==='preview'?'Preview':'Save'}
      complete={async()=>{const mode=action.mode;setAction(null);await cache.invalidateQueries({queryKey:['integrations',org]});if(mode!=='preview')notify('Integration updated')}}/>}
    {preview&&!action&&<Modal title="Mapped record" onClose={()=>setPreview(null)}><pre>{JSON.stringify(preview,null,2)}</pre><Button onClick={()=>setPreview(null)}>Close</Button></Modal>}
  </>
}

export default [
  {path:'/api-keys',title:'API Keys',group:'Access',icon:Cable,authenticated:true,permission:'integrations.read',requiresOrg:true,Component:ApiKeys},
  {path:'/billing',title:'Billing and rates',group:'Administration',icon:CircleDollarSign,authenticated:true,permission:'billing.read',requiresOrg:true,Component:Billing},
  {path:'/integrations',title:'Integrations',group:'Administration',icon:Cable,authenticated:true,permission:'integrations.read',requiresOrg:true,Component:Integrations},
] satisfies WorkspacePage[]
