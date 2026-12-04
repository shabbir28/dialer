import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { DataTable } from '../../DataTable'
import { Button, EmptyState, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'

type HopperData = {
  observed_at: string | null
  campaigns: { id: number; name: string; mapped: boolean }[]
  entries: { campaign_id: number; subject: string; status: string }[]
}

export function LeadHopper({organization,allowed,back}:{organization:string;allowed:boolean;back:()=>void}) {
  const [campaign,setCampaign]=useState('')
  const hopper=useQuery({queryKey:['lead-hopper',organization],enabled:allowed,
    queryFn:({signal})=>apiRequest<HopperData>(organization+'/lead-search/hopper',{signal}).then(response=>response.data)})
  const data=hopper.data
  const active=data?.campaigns.find(item=>String(item.id)===campaign)
  const rows=data?.entries.filter(row=>!campaign || String(row.campaign_id)===campaign) ?? []
  const names=new Map(data?.campaigns.map(item=>[item.id,item.name]))
  return <section className="lead-search-workspace">
    <PageHeader title="Hopper" description={data?.observed_at?
      'Synthetic campaign snapshot · '+new Date(data.observed_at).toLocaleString():'Review queued lead references across campaigns.'}>
      {allowed&&<Button disabled={hopper.isFetching} onClick={()=>void hopper.refetch()}>Refresh</Button>}
      <Button onClick={back}>Search leads</Button>
    </PageHeader>
    {!allowed?<EmptyState title="Campaign and monitoring access required"/>:hopper.isPending?<Skeleton label="Loading the hopper"/>:hopper.isError?
      <ErrorState message={hopper.error.message} retry={()=>void hopper.refetch()}/>:<>
        <div className="lead-hopper-filter"><Field label="Campaign"><select aria-label="Campaign" value={campaign} onChange={e=>setCampaign(e.target.value)}>
          <option value="">All campaigns</option>{data?.campaigns.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}
        </select></Field></div>
        {active?.mapped===false||(!active&&!data?.campaigns.some(item=>item.mapped))?
          <EmptyState title="Hopper data unavailable">This view requires a mapped campaign with a synthetic observation.</EmptyState>:
          <DataTable title="Hopper entries" rows={rows} rowId={row=>row.campaign_id+':'+row.subject} pageSize={25}
            searchPlaceholder="Search lead reference" searchValue={row=>row.subject} empty="No leads in the hopper"
            columns={[
              {id:'subject',label:'Lead reference',value:row=>row.subject},
              {id:'campaign',label:'Campaign',value:row=>names.get(row.campaign_id)??'—'},
              {id:'status',label:'Status',value:row=>row.status,render:row=><Status tone={row.status==='Ready'?'good':'neutral'}>{row.status}</Status>},
            ]}/>}
      </>}
  </section>
}
