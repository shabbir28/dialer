import {useState} from 'react'
import {useQuery,useMutation,useQueryClient} from '@tanstack/react-query'
import {Link} from 'react-router-dom'
import {useWorkspace} from '../../workspace-context'
import {apiRequest} from '../../workspace-api'
import {Button,Field,Skeleton,ErrorState} from '../../ui'
import {readDirectory} from '../organizations/directory'

type Profile={id:number;version:number;name:string;fields:Record<string,string|number>}
export function UserExtension({userId,expanded=false}:{userId:number;expanded?:boolean}){
  const {orgId,session,organizations,notify}=useWorkspace()
  const [open,setOpen]=useState(false)
  const [selected,select]=useState('')
  const cache=useQueryClient()
  const base='/api/v1/organizations/'+orgId
  const url=base+'/configuration/extension-profiles'
  const allowed=!!orgId && !!session?.permissions.includes('carriers.manage') && ['manager','owner'].includes(organizations.find(o=>o.id===orgId)?.role??'')
  const members=useQuery({queryKey:['directory',base+'/memberships'],enabled:allowed&&(expanded||open),queryFn:({signal})=>readDirectory<{id:number}>(base+'/memberships',signal)})
  const profiles=useQuery({queryKey:['register',url,'all'],enabled:allowed&&(expanded||open),queryFn:({signal})=>readDirectory<Profile>(url,signal)})
  const current=profiles.data?.find(p=>p.fields.assigned_user_id===userId)
  const available=profiles.data?.filter(p=>!p.fields.assigned_user_id&&p.fields.status==='Active')??[]
  const save=useMutation({mutationFn:async()=>{
    const target=current??available.find(p=>p.id===Number(selected))
    if(!target)throw new Error('Select an available extension.')
    const fields={...target.fields}
    if(current)delete fields.assigned_user_id
    else fields.assigned_user_id=userId
    await apiRequest(url+'/'+target.id,{method:'PATCH',body:JSON.stringify({name:target.name,fields,expected_version:target.version})})
  },onSuccess:async()=>{select('');await cache.invalidateQueries({queryKey:['register',url]});await cache.invalidateQueries({queryKey:['softphone',orgId]});notify('Extension assignment saved')},
    onError:()=>void cache.invalidateQueries({queryKey:['register',url]})})
  if(!allowed)return expanded?<p>Extension assignment requires carrier management access in the selected organization.</p>:null
  const content=<div className="grid gap-2 py-2">
    {members.isError||profiles.isError?<ErrorState message="Extension assignments could not be loaded." retry={()=>{void members.refetch();void profiles.refetch()}}/>:
    members.isPending||profiles.isPending?<Skeleton/>:!members.data.some(m=>m.id===userId)?<p>Add this user to the organization before assigning an extension.</p>:
    current?<><p>{current.name} · {current.fields.number}</p><Button disabled={save.isPending} onClick={()=>save.mutate()}>Unassign extension</Button></>:
    available.length?<><Field label="Available extension"><select value={selected} onChange={e=>select(e.target.value)}><option value="">Select extension</option>
      {available.map(p=><option key={p.id} value={p.id}>{p.name} · {p.fields.number}</option>)}</select></Field><Button disabled={!selected||save.isPending} onClick={()=>save.mutate()}>Assign extension</Button></>:
    <p>No unassigned extension is available. <Link className="text-link" to="/admin/phones">Open Extensions</Link></p>}
    {save.isError&&<ErrorState message={save.error.message}/>}</div>
  return expanded?content:<details onToggle={e=>setOpen(e.currentTarget.open)}><summary>Extension</summary>{open&&content}</details>
}
