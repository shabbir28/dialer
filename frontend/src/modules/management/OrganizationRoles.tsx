import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { useWorkspace } from '../../workspace-context'
import { apiRequest, ApiError } from '../../workspace-api'
import { DataTable } from '../../DataTable'
import { Button, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Tabs } from '../../ui'
import { readDirectory, type DirectoryRow } from '../organizations/directory'

type Role = {id:number;version:number;name:string;grants:string[];members:number[];groups:number[]}
const sections:Record<string,string[]>={'Overview':[], 'Pages & menu':['agents','calls','inbound','carriers','routing','dialing','monitoring','provider'],
  'Data':['leads','compliance','callbacks','recordings'],'Reports':['reports'],'Campaigns':['campaigns']}
const blank:Omit<Role,'id'|'version'>={name:'',grants:[],members:[],groups:[]}

export function OrganizationRoles(){
  const {orgId,organizations,session,notify}=useWorkspace()
  const [params]=useSearchParams()
  const group=Number(params.get('group'))||null
  const member=Number(params.get('member'))||null
  const owner=organizations.find(o=>o.id===orgId)?.role==='owner'
  const canEdit=owner&&!!session?.permissions.includes('identity.users.manage')
  const base='/api/v1/organizations/'+orgId
  const url=base+'/access-roles'
  const cache=useQueryClient()
  const roles=useQuery({queryKey:['org-roles',url],enabled:owner,queryFn:({signal})=>readDirectory<Role>(url,signal)})
  const [editing,setEditing]=useState<Role|'new'|null>(null)
  const [archiving,setArchiving]=useState<Role|null>(null)
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  async function changed(){await cache.invalidateQueries({queryKey:['org-roles',url]});setEditing(null);setArchiving(null);notify('Organization roles updated')}
  if(!owner)return null
  const records=(roles.data??[]).filter(r=>(!group||r.groups.includes(group))&&(!member||r.members.includes(member)))
  return <section className="outbound-register"><PageHeader title="Roles" description="Configure organization permissions and assign them to members or groups.">
    <Button onClick={()=>void roles.refetch()} disabled={roles.isFetching}>Refresh</Button>
    <Link className="btn btn-secondary" to="/admin/roles">Platform roles</Link>
    <Link className="btn btn-secondary" to="/admin/identity/users">Users</Link>
    {canEdit&&<Button variant="primary" onClick={()=>setEditing('new')}>New role</Button>}</PageHeader>
    {(group||member)&&<p>Showing roles assigned to the selected {group?'user group':'member'}.</p>}
    {roles.isError?<ErrorState message={roles.error.message} retry={()=>void roles.refetch()}/>:roles.isPending?<Skeleton/>:
    <><RegisterSummary metrics={[{label:'Roles',value:records.length},{label:'With members',value:records.filter(r=>r.members.length>0).length},
      {label:'With groups',value:records.filter(r=>r.groups.length>0).length}]}/>
    <DataTable title="Custom roles" empty="No custom roles" rows={records} className="outbound-table" actionLabel={row=>row.name}
      searchPlaceholder="Search role name" register={{recordName:'role',emptyDescription:'Create a role to set module access for members and user groups.'}}
      rowId={r=>r.id} columns={[{id:'name',label:'Role',value:r=>r.name},{id:'grants',label:'Permissions',value:r=>r.grants.length},
        {id:'members',label:'Direct members',value:r=>r.members.length},{id:'groups',label:'User groups',value:r=>r.groups.length}]}
      actions={canEdit?r=><><Button onClick={()=>setEditing(r)}>Edit</Button><Button onClick={()=>{setError('');setArchiving(r)}}>Archive</Button></>:undefined}/></>}
    {editing&&<RoleForm key={editing==='new'?'new':editing.id} base={base} role={editing==='new'?undefined:editing}
      group={group} member={member} close={()=>setEditing(null)} saved={changed}/>}
    {archiving&&<Modal title={'Archive '+archiving.name+'?'} onClose={()=>{if(!busy)setArchiving(null)}}>
      <p>Members will use their remaining role restrictions and platform permissions.</p>
      {error&&<ErrorState message={error}/>}<Button disabled={busy} onClick={async()=>{
        setBusy(true);try{await apiRequest(url+'/'+archiving.id,{method:'DELETE',body:JSON.stringify({expected_version:archiving.version})});await changed()}
        catch(e){setError(e instanceof Error?e.message:'Could not archive role')}finally{setBusy(false)}
      }}>Archive role</Button></Modal>}
  </section>
}

function RoleForm({base,role,group,member,close,saved}:{base:string;role?:Role;group:number|null;member:number|null;close:()=>void;saved:()=>Promise<void>}){
  const initial=role??{...blank,groups:group?[group]:[],members:member?[member]:[]}
  const [values,setValues]=useState(initial)
  const [tab,setTab]=useState('Overview')
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  const [dirty,setDirty]=useState(false)
  const members=useQuery({queryKey:['directory',base+'/memberships'],queryFn:({signal})=>readDirectory<DirectoryRow>(base+'/memberships',signal)})
  const groups=useQuery({queryKey:['directory',base+'/teams'],queryFn:({signal})=>readDirectory<DirectoryRow>(base+'/teams',signal)})
  const exit=()=>{if(!busy&&(!dirty||window.confirm('Discard unsaved changes?')))close()}
  function toggle(domain:string,mode:string,on:boolean){
    const grants=new Set(values.grants)
    if(on){grants.add(domain+'.read');grants.add(domain+'.'+mode)}
    else{grants.delete(domain+'.'+mode);if(mode==='read')grants.delete(domain+'.manage')}
    setValues({...values,grants:[...grants]})
  }
  return <Modal editor title={role?'Edit role':'New role'} onClose={exit}><form className="grid gap-4" onChange={()=>setDirty(true)} onSubmit={async e=>{
    e.preventDefault();if(busy)return
    if(!values.name.trim()){setTab('Overview');setError('Enter a role name.');return}
    setBusy(true);setError('')
    try{await apiRequest(base+'/access-roles'+(role?'/'+role.id:''),{method:role?'PUT':'POST',body:JSON.stringify({
      name:values.name.trim(),grants:values.grants,members:values.members,groups:values.groups,...role?{expected_version:role.version}:{}
    })});await saved()}catch(e){setError(e instanceof ApiError?Object.values(e.fields)[0]??e.message:'Could not save role.')}finally{setBusy(false)}
  }}>
    <Tabs label="Role sections" tabs={Object.keys(sections).map(id=>({id,label:id}))} value={tab} onChange={setTab}/>
    {tab==='Overview'?<><Field label="Role name"><input maxLength={100} value={values.name} onChange={e=>setValues({...values,name:e.target.value})}/></Field>
      <p>Selected members and groups can use only the checked module permissions within their existing access. Multiple roles use their shared permissions.</p>
      <div className="editor-fields">{(['members','groups'] as const).map(key=>{
        const q=key==='members'?members:groups, options=(q.data??[]).filter(o=>key!=='members'||o.role!=='owner')
        return <div key={key}><Field label={key==='members'?'Direct members':'User groups'}><select multiple size={4} disabled={!q.isSuccess}
          value={values[key].map(String)} onChange={e=>setValues({...values,[key]:Array.from(e.target.selectedOptions,o=>Number(o.value))})}>
          {options.map(o=><option value={o.id} key={o.id}>{o.name}</option>)}</select></Field>
          {q.isError&&<ErrorState message={q.error.message} retry={()=>void q.refetch()}/>}</div>
      })}</div></>:<table className="w-full"><thead><tr><th scope="col">Module</th><th scope="col">Read</th><th scope="col">Manage</th></tr></thead>
      <tbody>{sections[tab]!.map(d=><tr key={d}><th scope="row" className="text-left capitalize">{d}</th>{['read','manage'].map(a=><td className="text-center" key={a}><input type="checkbox"
        aria-label={d+' '+a} checked={values.grants.includes(d+'.'+a)} onChange={e=>toggle(d,a,e.target.checked)}/></td>)}</tr>)}</tbody></table>}
    {error&&<ErrorState message={error}/>}<div className="flex justify-end gap-2"><Button disabled={busy} onClick={exit}>Cancel</Button>
      <Button type="submit" variant="primary" disabled={busy}>{busy?'Saving…':'Save role'}</Button></div>
  </form></Modal>
}
