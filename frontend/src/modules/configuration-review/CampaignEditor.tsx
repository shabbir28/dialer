import { useEffect, useState } from 'react'
import { useMutation, useQueries } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Button, DirtyFormGuard, ErrorState, Field, PageHeader } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { CampaignOptions, type OptionValues } from './CampaignOptions'
import type { CampaignRow } from './CampaignWorkspace'

const assignmentSources = [
  {kind:'lead-filters', label:'Lead filters', permission:'leads.read'},
  {kind:'soundboards', label:'Soundboards', permission:'agents.read'},
]

function CampaignAssignments({ campaign }: {campaign:number}) {
  const {orgId,session} = useWorkspace()
  const allowed = assignmentSources.filter(source=>session?.permissions.includes(source.permission))
  const queries = useQueries({queries:allowed.map(source=>{
    const path='/api/v1/organizations/'+orgId+'/configuration/'+source.kind
    return {
      queryKey:['register',path,'all'],
      enabled:!!orgId,
      queryFn:({signal}:{signal:AbortSignal})=>readDirectory<{
        name:string; fields:{campaign_ids?:number[];campaign_id?:number;active?:string}
      }>(path,signal),
    }
  })})
  if(!allowed.length)return null
  return <section className="campaign-card mt-3">
    <header><h2>Assigned from Settings</h2></header>
    <dl className="campaign-inputs">
      {allowed.map((source,index)=>{
        const query=queries[index]!
        const rows=query.data?.filter(row=>row.fields.active!=='No' &&
          (row.fields.campaign_ids?.includes(campaign) ?? row.fields.campaign_id===campaign))
        return <div key={source.kind}><dt>{source.label}</dt><dd>
          {query.isPending?'Loading…':query.isError?<ErrorState message={query.error.message} retry={()=>void query.refetch()}/>:
            rows?.length?rows.map(row=>row.name).join(', '):'None assigned'}
        </dd><Link className="text-link" to={'/admin/'+source.kind}>Open {source.label.toLowerCase()}</Link></div>
      })}
    </dl>
  </section>
}

const defaults: OptionValues = {
  dial_mode:'Manual', requested_status:'Draft', require_disposition:true, hide_system_dispositions:true,
  history_time:true, history_number:true, history_name:true, history_campaign:true, history_direction:true,
  history_length:true, history_disposition:true, show_customer_name:true, show_customer_number:true,
  cross_node:true, manual_ring:30, transfer_ring:30, dial_level:1.5, hopper_target:50,
  lead_order:'Priority, then oldest',classify_answer:false,preview_idle:'Wait',preview_seconds:0,press_digits:'1',press_wait:10,
  blended_priority:'Whichever has waited longest',hopper_refill:30,hopper_warn:0,dial_multiplier:1,
  pace_against:'Agents signed in',dial_spacing:25,pacing:'Fixed',abandon_wait:5,abandon_ceiling:3,settle_ms:2000,
}
const hints: Record<string,string> = {
  Manual:'Agents dial each lead themselves.', Preview:'Agents review each lead before dialing.',
  Ratio:'Outbound dialing uses a configured dial level.', Blended:'Combines inbound queues and outbound dialing.',
  Inbound:'Queue calls only. No outbound dialing.', 'Press-1':'Callers confirm with a keypad selection.',
}
export function CampaignEditor({base,source,restored,duplicate,subOf,close,saved}:{base:string;source?:CampaignRow;restored?:OptionValues;duplicate:boolean;
  /** When set, the new campaign is created as a group of this campaign, starting from its settings. */
  subOf?:CampaignRow;
  close:()=>void;saved:(id:number)=>Promise<void>}) {
  const editing=!!source && !duplicate
  const [revision]=useState(source?.configuration.revision ?? 0)
  const [name,setName]=useState(subOf ? subOf.name+' – group' : duplicate ? (source?.name ?? '')+' (copy)' : source?.name ?? '')
  const [code,setCode]=useState(editing ? source.code : '')
  const [provider,setProvider]=useState(editing ? source.provider_key ?? '' : '')
  const [kind,setKind]=useState(source?.kind ?? 'outreach')
  const [dirty,setDirty]=useState(!!restored)
  const [options,setOptions]=useState<OptionValues>(()=>source ? {
    dial_mode:'Manual',requested_status:source.configuration.published_state==='active'?'Active':source.current_version?'Paused':'Draft',
    ...(restored??source.configuration.options),...(duplicate ? {requested_status:'Draft'} : {}),
  } : {...defaults})
  const save=useMutation({
    mutationFn:async()=>{
      const payload=editing ? {name:name.trim(),provider_key:provider.trim()||null,expected_revision:revision,options} :
        {name:name.trim(),code:code.trim()||('C-'+crypto.randomUUID().slice(0,12).toUpperCase()),kind,provider_key:provider.trim()||null,options,
          ...(subOf?{parent_id:subOf.id}:{})}
      return apiRequest<{id:number}>(base+(editing?'/'+source.id:''),{method:editing?'PATCH':'POST',body:JSON.stringify(payload)})
    },
  })
  // Navigate after the successful render has released the unsaved-change guard.
  useEffect(()=>{if(save.isSuccess)void saved(save.data.data.id)},[save.isSuccess,save.data]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(()=>{
    function escape(event:KeyboardEvent){if(event.key==='Escape'&&!dirty&&!save.isPending)close()}
    window.addEventListener('keydown',escape)
    return ()=>window.removeEventListener('keydown',escape)
  },[dirty,close,save.isPending])
  return <section className="campaign-editor" role="region" aria-label="Record editor">
    <DirtyFormGuard dirty={dirty && !save.isSuccess}/>
    <form onSubmit={e=>{e.preventDefault();if(name.trim()&&!save.isPending)save.mutate()}} onChange={()=>setDirty(true)}>
      <PageHeader title={editing?source.name:subOf?'New group':duplicate?'Duplicate campaign':'New campaign'}
        description={!name.trim()?'A campaign needs a name.':subOf?'Group of '+subOf.name+'. It starts with the campaign\'s settings; change anything before saving.':hints[String(options.dial_mode)]}>
        <Button disabled={save.isPending} onClick={close}>Cancel</Button>
        <Button type="submit" variant="primary" disabled={!name.trim()||save.isPending||save.isSuccess}>{save.isPending?'Saving…':editing?'Save changes':subOf?'Create group':'Create campaign'}</Button>
      </PageHeader>
      {save.isError && <p role="alert" className="notice">{save.error instanceof ApiError && save.error.status===409 ?
        'Campaign changed or code is already in use. Reopen the campaign or choose another code.' :
        save.error instanceof ApiError && Object.keys(save.error.fields).length ? Object.values(save.error.fields).join(' ') : save.error.message}</p>}
      <CampaignOptions value={options} onChange={v=>{setDirty(true);setOptions(v)}}
        identity={<Field label={subOf?'Group name':'Campaign name'}><input required maxLength={100} autoFocus value={name} onChange={e=>setName(e.target.value)}/></Field>}
        advanced={<section className="campaign-card"><header><h2>Local registry</h2></header><div className="campaign-inputs">
          <Field label="Code"><input value={code} placeholder="Generated on creation" disabled={editing} maxLength={48} pattern="[A-Z0-9][A-Z0-9_\-]{0,47}" onChange={e=>setCode(e.target.value.toUpperCase())}/></Field>
          <Field label="Type"><select aria-label="Type" value={kind} disabled={editing} onChange={e=>setKind(e.target.value)}><option value="service">Service</option><option value="outreach">Outreach</option></select></Field>
          <Field label="Synthetic provider key (optional)"><input maxLength={64} value={provider} onChange={e=>setProvider(e.target.value)}/></Field>
        </div></section>}/>
      <p className="campaign-note">Settings are saved for independent review before local publication.</p>
      {editing && <CampaignAssignments campaign={source.id}/>}
    </form>
  </section>
}
