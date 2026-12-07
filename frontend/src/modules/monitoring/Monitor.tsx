import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { RefreshCw } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import { ReportPanels, type LiveReport, type ReportView } from './ReportPanels'

interface EventItem {
  event_id: string
  version: 1
  source: 'agent' | 'call'
  resource_id: number
  state: string
  observed_at: string
}
export interface Snapshot {
  version: 1
  organization_id: number
  source: 'synthetic'
  as_of: string
  events: EventItem[]
  provider: {
    state: 'unknown' | 'fresh' | 'stale' | 'disconnected'
    observed_at: string | null
    infrastructure: { name: string; state: string; observed_at: string; freshness: string }[]
  }
  stream: { app_key: string; port: number; channel: string } | null
}
const views: {id:ReportView;label:string}[] = [
  {id:'overview',label:'Realtime Report'},{id:'activity',label:'Activity Feed'},
  {id:'concurrency',label:'Concurrency History'},{id:'calls',label:'Live Calls'},
  {id:'system',label:'System Status'},
]

export default function Monitor() {
  const [params,setParams]=useSearchParams()
  const view=views.find(item=>item.id===params.get('view'))??views[0]!
  const [refreshEvery,setRefreshEvery]=useState(5000)
  const [source,setSource]=useState('auto')
  const [campaign,setCampaign]=useState('')
  const { orgId, session } = useWorkspace()
  const cache = useQueryClient()
  const path = '/api/v1/organizations/' + orgId + '/monitoring'
  const key = ['monitoring', session?.id, orgId] as const
  const query = useQuery({
    queryKey: key,
    queryFn: ({ signal }) => apiRequest<Snapshot>(path + '/snapshot', { signal }),
    refetchInterval: refreshEvery||false,
  })
  const report=useQuery({
    queryKey:['monitoring-report',session?.id,orgId,source],
    queryFn:({signal})=>apiRequest<LiveReport>(path+'/report?source='+source,{signal}).then(result=>result.data),
    refetchInterval: source==='auto'||source==='workspace'?refreshEvery||false:false,
  })
  const data = query.data?.data
  const stream = data?.stream
  const [connection, setConnection] = useState('Disconnected')
  useEffect(() => {
    if (!stream || !orgId || !session) return
    let disposed = false
    const authRequests = new AbortController()
    const secure = location.protocol === 'https:'
    setConnection('Connecting')
    const client = new Pusher(stream.app_key, {
      cluster: 'local',
      wsHost: secure ? location.hostname : '127.0.0.1',
      wsPort: stream.port,
      wssPort: Number(location.port || '443'),
      forceTLS: secure,
      enabledTransports: ['ws'],
      disableStats: true,
      channelAuthorization: {
        customHandler: async (params, callback) => {
          try {
            const { data } = await apiRequest<{ auth: string }>(path + '/subscriptions', {
              method: 'POST',
              body: JSON.stringify({ socket_id: params.socketId, channel_name: params.channelName }),
              signal: authRequests.signal,
            })
            if (!disposed) callback(null, data)
          } catch {
            if (!disposed) callback(new Error('Subscription denied.'), null)
          }
        },
      },
    })
    const echo = new Echo({ broadcaster: 'reverb', key: stream.app_key, client, withoutInterceptors: true })
    const refresh = () => {
      if (disposed) return
      void cache.invalidateQueries({ queryKey: ['monitoring', session.id, orgId], exact: true })
      void cache.invalidateQueries({ queryKey: ['monitoring-report', session.id, orgId] })
    }
    client.connection.bind('state_change', ({ current }: { current: string }) => {
      if (!disposed && current !== 'connected')
        setConnection(current === 'connecting' ? 'Connecting' : 'Disconnected')
    })
    echo
      .private(stream.channel)
      .subscribed(() => {
        if (!disposed) {
          setConnection('Subscribed')
          refresh()
        }
      })
      .listen('.monitoring.changed', refresh)
      .error(() => {
        if (!disposed) setConnection('Subscription denied')
      })
    return () => {
      disposed = true
      authRequests.abort()
      // Closing this dedicated socket releases its private channel on Reverb.
      echo.disconnect()
    }
  }, [stream?.app_key, stream?.port, stream?.channel, orgId, session?.id, path, cache])
  const reportData=report.data
  const sampleActivity=!!reportData&&reportData.source!=='workspace'&&
    (source!=='auto'||!data?.events.length)
  const activeCampaign=reportData?.campaigns.some(row=>row.name===campaign)?campaign:''
  const refreshing=query.isFetching||report.isFetching
  const refresh=()=>{void query.refetch();void report.refetch()}
  return <div className="grid min-w-0 gap-3">
    <PageHeader title={view.label} description="Calls, agents and infrastructure observations for this workspace.">
      <Link className="btn btn-secondary" to={(session?.permissions.includes('identity.users.read')?'/admin':'/tools')+'/reports'}>All reports</Link>
      {view.id==='system'&&<Link className="btn btn-secondary" to={(session?.permissions.includes('identity.users.read')?'/admin':'/tools')+'/foundation'}>Application health</Link>}
      <Button onClick={refresh} disabled={refreshing}><RefreshCw size={14}/>Refresh snapshot</Button>
    </PageHeader>
    <Tabs label="Realtime reports" tabs={views} value={view.id} onChange={id=>{
      const next=new URLSearchParams(params)
      if(id==='overview')next.delete('view');else next.set('view',id)
      setParams(next)
      setCampaign('')
    }}/>
    <section className="panel flex flex-wrap items-end gap-x-4 gap-y-2 p-3" aria-label="Report controls">
      {(view.id==='overview'||view.id==='calls')&&<label className="field">
        <span>Campaign</span>
        <select aria-label="Campaign" value={activeCampaign} onChange={event=>setCampaign(event.target.value)}>
          <option value="">All campaigns</option>
          {Array.from(new Set(reportData?.campaigns.map(row=>row.name))).map(name=><option key={name}>{name}</option>)}
        </select>
      </label>}
      <label className="field"><span>Refresh every</span>
        <select aria-label="Refresh every" value={refreshEvery} onChange={event=>setRefreshEvery(Number(event.target.value))}>
          <option value={5000}>5 seconds</option><option value={15000}>15 seconds</option>
          <option value={30000}>30 seconds</option><option value={0}>Manual</option>
        </select>
      </label>
      {view.id!=='system'&&<label className="field"><span>Data source</span>
        <select aria-label="Data source" value={source} onChange={event=>{setSource(event.target.value);setCampaign('')}}>
          <option value="auto">Auto</option><option value="workspace">Workspace observations</option>
          <option value="service-desk">Sample · Service desk</option><option value="after-hours">Sample · After hours</option>
        </select>
      </label>}
      {data&&<dl className="flex flex-wrap items-center gap-4 pb-1 text-xs">
        <div><dt className="text-muted">Private stream</dt>
          <dd><Status tone={stream&&connection==='Subscribed'?'good':'warn'}>{stream?connection:'Polling'}</Status></dd></div>
        <div><dt className="text-muted">Provider sample</dt>
          <dd><Status tone={data.provider.state==='fresh'?'good':'warn'}>{data.provider.state}</Status></dd></div>
      </dl>}
    </section>
    {view.id==='activity'&&sampleActivity&&<p className="text-sm text-muted">Sample data{source==='auto'?' · No call or agent events have been recorded in this workspace.':''}</p>}
    {reportData&&view.id!=='activity'&&view.id!=='system'&&<div className="flex flex-wrap items-center gap-2 text-xs text-muted">
      <Status tone={reportData.source==='workspace'?'neutral':'warn'}>{reportData.source==='workspace'?'Workspace observations':'Sample data'}</Status>
      <span>As of {new Date(reportData.as_of).toLocaleString()}</span>
      {source==='auto'&&reportData.source!=='workspace'&&<span>Recent workspace observations are unavailable.</span>}
      {reportData.limited&&<span>Showing up to 500 recent calls and agents.</span>}
    </div>}
    {(query.isError||report.isError)&&<ErrorState message="The latest observations could not be loaded." retry={refresh}/>}
    {(query.isPending||report.isPending)?<Skeleton label="Loading realtime report"/>:
      data&&reportData&&<ReportPanels report={reportData} snapshot={data} view={view.id}
        campaign={activeCampaign} selectCampaign={setCampaign} sampleActivity={sampleActivity}/>}
  </div>
}
