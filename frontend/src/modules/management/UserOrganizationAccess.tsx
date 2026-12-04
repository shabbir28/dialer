import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, Field, Skeleton } from '../../ui'
import { readDirectory, type DirectoryRow, type Role } from '../organizations/directory'

export function UserOrganizationAccess({userId}:{userId:number}) {
  const {orgId,organizations,session,notify}=useWorkspace()
  const org=organizations.find(item=>item.id===orgId)
  const base='/api/v1/organizations/'+orgId
  const canRead=!!org&&!!session?.permissions.includes('organizations.read')
  const canWrite=org?.role==='owner'&&!!session?.permissions.includes('organizations.manage')
  const cache=useQueryClient()
  const members=useQuery({queryKey:['directory',base+'/memberships'],enabled:canRead,queryFn:({signal})=>readDirectory<DirectoryRow>(base+'/memberships',signal)})
  const teams=useQuery({queryKey:['directory',base+'/teams'],enabled:canRead,queryFn:({signal})=>readDirectory<DirectoryRow>(base+'/teams',signal)})
  const member=members.data?.find(row=>row.id===userId)
  const save=useMutation({
    mutationFn:(values:{role:Role;team_id:number|null})=>apiRequest(base+'/memberships'+(member?'/'+member.id:''),{
      method:member?'PATCH':'POST',body:JSON.stringify(member?values:{user_id:userId,...values}),
    }),
    onSuccess:async()=>{await cache.invalidateQueries({queryKey:['directory',base+'/memberships']});notify('Organization access saved')},
    onError:()=>void cache.invalidateQueries({queryKey:['directory',base+'/memberships']}),
  })
  if(!canRead)return <p>Select an organization you can view to manage workspace access.</p>
  if(members.isPending||teams.isPending)return <Skeleton label="Loading organization access"/>
  if(members.isError||teams.isError)return <ErrorState message="Could not load organization access." retry={()=>{void members.refetch();void teams.refetch()}}/>
  return <section className="grid gap-3">
    <h3>Access to {org.name}</h3>
    <Assignment key={`${orgId}:${member?.role}:${member?.team_id}`} member={member} teams={teams.data} disabled={!canWrite||save.isPending}
      save={values=>save.mutate(values)}/>
    {canWrite&&member&&member.role!=='owner'&&session?.permissions.includes('identity.users.manage')&&
      <Link className="text-link" to={'/admin/roles?member='+member.id}>Configure assigned roles</Link>}
    {save.isError&&<ErrorState message={save.error.message}/>}
  </section>
}

function Assignment({member,teams,disabled,save}:{member?:DirectoryRow;teams:DirectoryRow[];disabled:boolean;save:(values:{role:Role;team_id:number|null})=>void}) {
  const [role,setRole]=useState<Role>(member?.role??'viewer')
  const [team,setTeam]=useState(String(member?.team_id??''))
  return <>
    {!member&&<p>This user has no membership in the selected organization.</p>}
    <div className="editor-fields">
      <Field label="Organization role"><select disabled={disabled} value={role} onChange={event=>setRole(event.target.value as Role)}>
        <option value="viewer">Viewer</option><option value="manager">Manager</option><option value="owner">Owner</option>
      </select></Field>
      <Field label="User group"><select disabled={disabled} value={team} onChange={event=>setTeam(event.target.value)}>
        <option value="">No group</option>{teams.map(option=><option key={option.id} value={option.id}>{option.name}</option>)}
      </select></Field>
    </div>
    <div><Button disabled={disabled||!!member&&(role===member.role&&team===String(member.team_id??''))}
      onClick={()=>save({role,team_id:team?Number(team):null})}>{member?'Save workspace access':'Add to organization'}</Button></div>
  </>
}
