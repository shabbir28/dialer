import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { ChevronDown, ChevronRight, CornerDownRight, GitBranchPlus, Plus, RefreshCw } from 'lucide-react'
import { Button, EmptyState, ErrorState, Modal, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import { CampaignEditor } from './CampaignEditor'
import { Review, type RecordRow } from './workspace'
import type { OptionValues } from './CampaignOptions'
import './campaign.css'

export type CampaignRow = RecordRow & {parent_id?:number|null; configuration:{
  revision:number; options:OptionValues; published_options:OptionValues; published_state:'active'|'paused'|null; review_state?:'draft'|'approved'|'published'|null
}}
const statuses=['Active','Awaiting approval','Ready to publish','Paused','Draft','Completed']
function state(row:CampaignRow) {
  if(row.archived_at)return 'Archived'
  const {published_state,published_options}=row.configuration
  if(!published_state){
    // Choosing Active only requests it: a second person approves the saved version, then it is published.
    if(row.configuration.options.requested_status==='Active'){
      if(row.configuration.review_state==='draft')return 'Awaiting approval'
      if(row.configuration.review_state==='approved')return 'Ready to publish'
    }
    return 'Draft'
  }
  if(published_options.requested_status==='Completed'||published_options.requested_status==='Archived'||published_options.requested_status==='Draft')return published_options.requested_status
  return published_state==='active'?'Active':'Paused'
}
function displayOptions(row:CampaignRow){return row.current_version?row.configuration.published_options:row.configuration.options}
function text(v:OptionValues[string]|undefined){return v===undefined?'—':typeof v==='boolean'?(v?'On':'Off'):String(v)}
function badge(row:CampaignRow){const s=state(row);return <Status tone={s==='Active'?'good':s==='Paused'||s==='Awaiting approval'||s==='Ready to publish'?'warn':'neutral'}>{s}</Status>}
type Lookup={id:number;name:string;kind?:string;archived_at?:string|null}
function useLookup(base:string,path:string,allowed:boolean){
  return useQuery({queryKey:['campaign-reference',base+'/'+path],enabled:allowed,queryFn:({signal})=>readDirectory<Lookup>(base+'/'+path,signal)})
}
export function CampaignWorkspace({settings=false}:{settings?:boolean}){
  const {orgId}=useWorkspace()
  return orgId?<CampaignScreen key={orgId} orgId={orgId} settings={settings}/>:<EmptyState title="Select an organization"/>
}
function CampaignScreen({orgId,settings}:{orgId:number;settings:boolean}){
  const context=useWorkspace()
  const membership=context.organizations.find(o=>o.id===orgId)
  const perms=context.session?.permissions ?? []
  const canEdit=!!membership && ['manager','owner'].includes(membership.role) && perms.includes('campaigns.manage')
  const org='/api/v1/organizations/'+orgId
  const base=org+'/campaigns'
  const location=useLocation()
  const path=location.pathname.startsWith('/tools/')?'/tools/campaigns':'/admin/campaigns'
  const navigate=useNavigate()
  const [params]=useSearchParams()
  const record=params.get('record')
  const view=params.get('view') ?? (settings?'edit':'')
  const cache=useQueryClient()
  const registry=useQuery({queryKey:['registry',base],queryFn:({signal})=>readDirectory<CampaignRow>(base,signal)})
  const rows=registry.data ?? []
  const row=rows.find(r=>String(r.id)===record)
  const trunks=useLookup(org,'carrier-assets',perms.includes('carriers.read'))
  const teams=useLookup(org,'teams',perms.includes('organizations.read'))
  const reference=(v:OptionValues[string]|undefined,source:Lookup[]|undefined)=>v===undefined?'—':source?.find(item=>item.id===v)?.name ?? 'Unresolved'
  const trunk=(v:OptionValues[string]|undefined)=>reference(v,trunks.data)
  const team=(v:OptionValues[string]|undefined)=>Array.isArray(v)?v.map(id=>reference(id,teams.data)).join(', ')||'—':reference(v,teams.data)
  const [removing,setRemoving]=useState<CampaignRow|null>(null)
  const [open,setOpen]=useState<Set<number>>(()=>new Set())
  const toggle=(id:number)=>setOpen(prev=>prev.has(id)?new Set():new Set([id]))
  const url=(r:CampaignRow,action='open')=>path+(action==='edit'?'/settings':'')+'?record='+r.id+(action==='duplicate'?'&view=duplicate':action==='sub'?'&view=sub':'')
  const parentOf=(r:CampaignRow)=>r.parent_id?rows.find(p=>p.id===r.parent_id):undefined
  const childrenOf=(r:CampaignRow)=>rows.filter(c=>c.parent_id===r.id)
  // Groups can be added to live top-level campaigns only (one level deep).
  const canAddSub=(r:CampaignRow)=>canEdit&&!r.archived_at&&!r.parent_id
  async function changed(message:string){
    await cache.invalidateQueries({queryKey:['registry',base]})
    context.notify(message)
  }
  const archive=useMutation({mutationFn:(id:number)=>apiRequest(base+'/'+id,{method:'DELETE'}),onSuccess:async()=>{
    const group=!!removing?.parent_id;setRemoving(null);await changed(group?'Group deleted':'Campaign deleted');navigate(path)
  }})
  if(registry.isPending)return <Skeleton label="Loading campaigns"/>
  if(registry.isError)return <ErrorState message={registry.error.message} retry={()=>void registry.refetch()}/>
  if(record&&!row)return <EmptyState title="Campaign unavailable"><Link to={path}>Back to campaigns</Link></EmptyState>
  if(canEdit && (view==='new'||(row&&(view==='duplicate'||(view==='sub'&&canAddSub(row))||(view==='edit'&&!row.archived_at)))))return <CampaignEditor
    key={view+':'+record} base={base} source={row} restored={location.state?.campaignOptions} duplicate={view==='duplicate'||view==='sub'}
    subOf={view==='sub'?row:undefined} close={()=>navigate(row?url(row):path)}
    saved={async id=>{await changed(view==='edit'?'Campaign changes saved for review':view==='sub'?'Group created':'Campaign created');navigate(path+'?record='+id,{replace:true})}}/>
  const actions=(r:CampaignRow)=><>
    <Link className="btn btn-quiet" to={url(r)}>Open</Link>
    {canEdit && <>{!r.archived_at&&<Link className="btn btn-quiet" to={url(r,'edit')}>Edit settings</Link>}
      {canAddSub(r)&&<Link className="btn btn-quiet" to={url(r,'sub')}>Add group</Link>}
      <Link className="btn btn-quiet" to={url(r,'duplicate')}>Duplicate</Link>
      {!r.archived_at&&<Button variant="danger" onClick={()=>{archive.reset();setRemoving(r)}}>Delete…</Button>}</>}
  </>
  return <div className="campaign-workspace">
    {row?<><Link className="text-link" to={path}>‹ Campaigns</Link>
      <PageHeader title={row.name} description={String(displayOptions(row).description ?? row.code)}>
        {canAddSub(row)&&<Link className="btn btn-secondary" to={url(row,'sub')}><GitBranchPlus size={14}/>Add group</Link>}
        {canEdit&&!row.archived_at&&<Link className="btn btn-primary" to={url(row,'edit')}>Edit settings</Link>}
        {canEdit&&<Link className="btn btn-secondary" to={url(row,'duplicate')}>Duplicate</Link>}
        {canEdit&&!row.archived_at&&<Button onClick={()=>{archive.reset();setRemoving(row)}}>Delete</Button>}
      </PageHeader>
      {parentOf(row)&&<p className="campaign-lineage"><CornerDownRight size={14}/>Group of <Link to={url(parentOf(row)!)}>{parentOf(row)!.name}</Link></p>}
      {!row.parent_id&&childrenOf(row).length>0&&<p className="campaign-lineage">Groups: {childrenOf(row).map((c,i)=><span key={c.id}>{i>0&&', '}<Link to={url(c)}>{c.name}</Link></span>)}</p>}
      <CampaignDetails row={row} base={base} org={org} trunk={trunk} team={team} path={path} owner={canEdit&&membership?.role==='owner'} changed={changed}
        draft={canEdit&&!row.archived_at?(options)=>navigate(url(row,'edit'),{state:{campaignOptions:options}}):undefined}/>
    </>:<>
      <PageHeader title={settings?'Campaign Settings':'Campaigns'} description={rows.filter(r=>state(r)==='Active').length+' of '+rows.length+' campaigns active.'}>
        <Button disabled={registry.isFetching} onClick={()=>void registry.refetch()}><RefreshCw size={14}/>Refresh</Button>
        {canEdit&&<Button variant="primary" onClick={()=>navigate(path+'?view=new')}><Plus size={14}/>New campaign</Button>}
      </PageHeader>
      <RegisterSummary metrics={['Campaigns','Active','Pending','Paused','Draft'].map(label=>({label,value:label==='Campaigns'?rows.length:label==='Pending'?rows.filter(r=>['Awaiting approval','Ready to publish'].includes(state(r))).length:rows.filter(r=>state(r)===label).length}))}/>
      <DataTable title="Campaigns" className="campaign-register" selectRows={false} rows={rows.filter(r=>!r.parent_id||!parentOf(r)||open.has(r.parent_id))} rowId={r=>r.id}
        empty="No campaigns yet" emptyDescription="A campaign sets how one calling effort dials: the mode, trunks, recording and agent groups. Create one to start."
        emptyAction={canEdit?<Button variant="primary" onClick={()=>navigate(path+'?view=new')}><Plus size={14}/>New campaign</Button>:undefined} actionLabel={r=>r.name} actions={actions} searchPlaceholder="Search campaign name" searchValue={r=>r.name}
        initialSort={{id:'campaign',direction:'asc'}} filter={{label:'Status',segmented:true,options:statuses.map(value=>({value,label:value})),match:(r,s)=>state(r)===s}}
        columns={[
          // Sorting by parent name keeps each group directly under its campaign.
          {id:'campaign',label:'Campaign',value:r=>parentOf(r)?parentOf(r)!.name+'\u0000'+r.name:r.name,render:r=>parentOf(r)
            ?<div className="campaign-name is-sub"><CornerDownRight size={14} aria-hidden="true"/><div><Link to={url(r,settings && canEdit && !r.archived_at?'edit':'open')}>{r.name}</Link><small>Group of {parentOf(r)!.name}</small></div></div>
            :<div className="campaign-name has-toggle">
              {childrenOf(r).length>0
                ?<button type="button" className="campaign-toggle" aria-expanded={open.has(r.id)} aria-label={(open.has(r.id)?'Collapse':'Expand')+' groups of '+r.name} onClick={()=>toggle(r.id)}>
                  {open.has(r.id)?<ChevronDown size={15} aria-hidden="true"/>:<ChevronRight size={15} aria-hidden="true"/>}</button>
                :<span className="campaign-toggle is-empty" aria-hidden="true"/>}
              <div><Link to={url(r,settings && canEdit && !r.archived_at?'edit':'open')}>{r.name}</Link><small>{String(displayOptions(r).description??r.code)}{childrenOf(r).length>0?' · '+childrenOf(r).length+' group'+(childrenOf(r).length>1?'s':''):''}</small></div></div>},
          {id:'mode',label:'Dial mode',value:r=>String(displayOptions(r).dial_mode??'—')},
          {id:'status',label:'Status',value:state,render:badge},
          {id:'level',label:'Dial level',value:r=>displayOptions(r).dial_level as number ?? '—'},
          {id:'amd',label:'AMD',value:r=>text(displayOptions(r).classify_answer)},
          {id:'trunks',label:'Trunks',value:r=>['manual_trunk','auto_trunk','transfer_trunk'].map(k=>trunk(displayOptions(r)[k])).join(' '),
            render:r=><div className="campaign-trunks">{[['Manual','manual_trunk'],['Auto','auto_trunk'],['3-way','transfer_trunk']].map(([l,k])=><small key={k}>{l} · {trunk(displayOptions(r)[k!])}</small>)}</div>},
          {id:'record',label:'Recording',value:r=>text(displayOptions(r).record)},
          {id:'team',label:'Agent groups',value:r=>team(displayOptions(r).team_ids??displayOptions(r).team_id)},
        ]}/>
    </>}
    {removing&&<Modal title={removing.parent_id?'Delete group?':'Delete campaign?'} onClose={()=>{if(!archive.isPending)setRemoving(null)}}>
      <p>Delete {removing.name}{childrenOf(removing).length>0?' and its '+childrenOf(removing).length+' group'+(childrenOf(removing).length>1?'s':''):''}? It disappears from campaigns and user access.</p>
      {archive.isError&&<ErrorState message={archive.error.message}/>}
      <div className="actions"><Button disabled={archive.isPending} onClick={()=>setRemoving(null)}>Cancel</Button>
        <Button variant="danger" disabled={archive.isPending} onClick={()=>archive.mutate(removing.id)}>{removing.parent_id?'Delete group':'Delete campaign'}</Button></div>
    </Modal>}
  </div>
}
type LeadList={id:number;name:string;summary?:{campaign_id:number|null;leads:number;timezone:string|null;active:boolean|null}}
function CampaignDetails({row,base,org,path,owner,trunk,team,changed,draft}:{row:CampaignRow;base:string;org:string;path:string;owner:boolean;draft?:(options?:OptionValues)=>void;
  trunk:(v:OptionValues[string]|undefined)=>string;team:(v:OptionValues[string]|undefined)=>string;changed:(s:string)=>Promise<void>}){
  const {session}=useWorkspace()
  const [params,setParams]=useSearchParams()
  const tab=params.get('tab')??'Overview'
  const access=session?.permissions.includes('leads.read')
  const lists=useQuery({queryKey:['campaign-lists',org],enabled:tab==='Lead lists'&&!!access,queryFn:({signal})=>readDirectory<LeadList>(org+'/lead-lists',signal)})
  const monitoring=session?.permissions.includes('monitoring.read')
  const observation=useQuery({queryKey:['registry',base,row.id,'operations'],enabled:!!monitoring && (tab==='Overview'||tab==='Hopper'),
    queryFn:({signal})=>apiRequest<{observed_at:string|null;operations:{metrics:Record<string,number>;hopper:{subject:string;status:string}[]|null}|null}>(base+'/'+row.id+'/comparison',{signal}),
    refetchInterval:15000})
  const sample=observation.data?.data
  const o=displayOptions(row)
  const sections: [string,[string,string][]][]=[
    ['How it dials',[['Dial mode',text(o.dial_mode)],['Dial level',text(o.dial_level)],['Lead order',text(o.lead_order)],['Hopper target',text(o.hopper_target)],['Manual dial',text(o.allow_manual)],['Disposition required',text(o.require_disposition)]]],
    ['Trunks, recording and agents',[['Manual trunk',trunk(o.manual_trunk)],['Auto-dial trunk',trunk(o.auto_trunk)],['3-way / transfer trunk',trunk(o.transfer_trunk)],['Answering-machine detection',text(o.classify_answer)],['Recording',text(o.record)],['Agent groups',team(o.team_ids??o.team_id)]]],
  ]
  return <><div className="campaign-tags">{badge(row)}<span>{text(o.dial_mode)}</span></div>
    <Tabs label="Campaign details" value={tab} tabs={['Overview','Lead lists','Hopper','Version history'].map(label=>({id:label,label}))}
      onChange={t=>setParams({record:String(row.id),tab:t})}/>
    {tab==='Overview'&&<>
      <RegisterSummary metrics={Object.entries({dialing:'Dialing now',waiting:'Waiting for an agent',connected:'Connected',in_hopper:'In the hopper',
        dialable:'Dialable leads',online:'Agents online',abandon_rate:'Abandon rate',calls_today:'Calls today'}).map(([key,label])=>{
          const value=sample?.operations?.metrics[key]
          return {label,value:value===undefined?'—':key==='abandon_rate'?value+'%':value}
        })}/>
      {observation.isError?<ErrorState message={observation.error.message} retry={()=>void observation.refetch()}/>:<p className="campaign-note">{!monitoring?'Monitoring access required.':
        sample?.operations?'Synthetic campaign snapshot · '+sample.observed_at+' · checked every 15 seconds.':
        observation.isFetching?'Reading campaign observations…':'No campaign-level observation is available for this provider reference.'}</p>}
      <div className="campaign-panels">{sections.map(([title,items])=><section className="campaign-card" key={title}><header><h2>{title}</h2></header>
        <dl className="campaign-facts">{items.map(([l,v])=><div key={l}><dt>{l}</dt><dd>{v}</dd></div>)}</dl></section>)}</div>
    </>}
    {tab==='Lead lists'&&<>{access?<><Link className="btn btn-secondary" to={path.replace(/campaigns$/,'leads')}>Manage lists</Link>
      {lists.isPending?<Skeleton/>:lists.isError?<ErrorState message={lists.error.message} retry={()=>void lists.refetch()}/>:
      <DataTable title="Lead lists on this campaign" empty="No lists assigned" rows={lists.data.filter(l=>l.summary?.campaign_id===row.id||l.id===o.list_id)} rowId={l=>l.id}
        columns={[{id:'name',label:'List',value:l=>l.name},{id:'leads',label:'Leads',value:l=>l.summary?.leads??0},{id:'zone',label:'Time zone',value:l=>l.summary?.timezone??'—'}]}/>}</>:
      <EmptyState title="Lead list access required"/>}</>}
    {tab==='Hopper'&&(!access||!monitoring?<EmptyState title="Lead and monitoring access required"/>:observation.isPending?<Skeleton/>:
      observation.isError?<ErrorState message={observation.error.message} retry={()=>void observation.refetch()}/>:sample?.operations?.hopper?
      <><p className="campaign-note">Synthetic hopper snapshot · {sample.observed_at}</p>
        <DataTable title="Hopper" rows={sample.operations.hopper} rowId={entry=>entry.subject} pageSize={25}
          searchPlaceholder="Search lead reference" empty="No leads in the hopper" filter={{label:'Hopper status',segmented:true,
            options:['Ready','Queued','In call','Hold','Done','DNC'].map(value=>({value,label:value})),match:(entry,value)=>entry.status===value}}
          columns={[{id:'subject',label:'Lead reference',value:e=>e.subject},{id:'status',label:'Status',value:e=>e.status}]}/></>:
      <EmptyState title="Hopper feed unavailable">This campaign has no mapped queue observation.</EmptyState>)}
    {tab==='Version history'&&<Review row={row} domain="campaigns" base={base} userId={session?.id} owner={owner} changed={changed} draft={draft}/>}
  </>
}
