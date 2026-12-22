import { useEffect, useId, useState } from 'react'
import { ResourceSettingsEditor } from '../ResourceSettingsEditor'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { GitBranch } from 'lucide-react'
import { useSearchParams } from 'react-router-dom'
import type { WorkspacePage } from '../../workspace-types'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { Button, ErrorState, Field, Modal, PageHeader, RegisterSummary, Skeleton, Status, Tabs } from '../../ui'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { menuGraph, readMenu, type MenuDigits } from './menu-digits'
import { NumberImport } from './NumberImport'
import { useNumberTargets } from './NumberSettingsFields'
import { AssignNumber } from './AssignNumber'
import { numberRouteLabels, type NumberRouteKind, type Preferences } from '../preference-preview'
import '../management/outbound.css'

interface Destination {
  id: number
  code: string
  name: string
  kind: 'did' | 'queue'
  status: string
  settings?: {active?:boolean;description?:string;queue_id?:number;route_type?:NumberRouteKind;route_id?:number;voice_url?:string;max_wait_seconds?:number;wrap_up_seconds?:number;strategy?:string;agent_ids?:number[]}
}
interface Flow {
  id: number
  name: string
  did_id: number
  version: number
  graph: unknown
}
interface Observation {
  call_id: number
  correlation_id: string
  queue_code: string | null
  state: string
  observed_at: string
  stale: boolean
}
type Tab = 'destinations' | 'flows' | 'history'
type Editor = { kind: 'destination' | 'approve' | 'flow' | 'duplicate' | 'assign' | 'remove'; row?: Destination; flow?: Flow }
function InboundPage({ view }: { view?: 'Numbers' | 'IVR' | 'Queues' }) {
  const { orgId, organizations, session, notify } = useWorkspace()
  const [params] = useSearchParams()
  const [tab, setTab] = useState<Tab>(view === 'IVR' ? 'flows' : !view&&params.get('tab')==='history'?'history':'destinations')
  const fixedKind = view === 'Numbers' ? 'did' : view === 'Queues' ? 'queue' : undefined
  const [editor, setEditor] = useState<Editor | null>(null)
  const [importing,setImporting] = useState<'paste'|'file'|null>(null)
  const targets = useNumberTargets(view==='Numbers')
  const client = useQueryClient(),
    base = '/api/v1/organizations/' + orgId + '/inbound'
  const role = organizations.find((o) => o.id === orgId)?.role
  const writable =
    session?.permissions.includes('inbound.manage') && ['owner', 'manager'].includes(role ?? '')
  const dest = useQuery({
    queryKey: ['inbound', orgId, 'destinations'],
    queryFn: ({ signal }) => readDirectory<Destination>(base + '/destinations?with_settings=1', signal),
  })
  const flows = useQuery({
    queryKey: ['inbound', orgId, 'flows'],
    enabled: tab === 'flows',
    queryFn: ({ signal }) => readDirectory<Flow>(base + '/flows', signal),
  })
  const history = useQuery({
    queryKey: ['inbound', orgId, 'history'],
    enabled: tab === 'history',
    queryFn: ({ signal }) => readDirectory<Observation>(base + '/history', signal),
  })
  const current = tab === 'destinations' ? dest : tab === 'flows' ? flows : history
  const items = (dest.data??[]).filter(row=>!fixedKind||row.kind===fixedKind)
  const approved = items.filter(row=>row.status==='approved').length
  const active = (row:Destination) => row.status!=='approved'?'Draft':view!=='Numbers'?'Approved':row.settings?.active===false?'Inactive':'Active'
  const number = (row:Destination) => /^did_[1-9][0-9]{6,14}$/.test(row.code)?'+'+row.code.slice(4):row.code
  const route = (row:Destination) => {
    const kind=row.settings?.route_type??(row.settings?.queue_id?'queue':undefined)
    const id=row.settings?.route_id??row.settings?.queue_id
    if (kind==='webhook')return numberRouteLabels.webhook+(row.settings?.voice_url?' · '+row.settings.voice_url.replace(/^https:\/\//,'').split('/')[0]:'')
    if (!kind||!id)return 'Unassigned'
    const label=kind==='queue'?dest.data?.find(target=>target.kind==='queue'&&target.id===id)?.name:
      targets.data?.[kind].find(target=>target.id===id)?.name
    return label?numberRouteLabels[kind]+' · '+label:numberRouteLabels[kind]+' · Unavailable'
  }
  const newLabel = view === 'IVR' ? 'New menu' : view === 'Numbers' ? 'New number' : view === 'Queues' ? 'New queue' : tab === 'flows' ? 'Create flow draft' : 'Add destination'
  const openNew = () => setEditor({kind:tab==='flows'?'flow':'destination'})
  const saved = async (message:string) => {
    setEditor(null);setImporting(null)
    await Promise.all([client.invalidateQueries({queryKey:['inbound',orgId]}),client.invalidateQueries({queryKey:['preference-directory',base+'/destinations']})])
    notify(message)
  }
  const removeNumber=useMutation({mutationFn:({id,release}:{id:number;release?:boolean})=>apiRequest(base+'/destinations/'+id,{method:'DELETE',...(release?{body:JSON.stringify({release:true})}:{})}),
    onSuccess:()=>saved('Number removed')})
  const lifecycle=useMutation({mutationFn:async({id,enabled}:{id:number;enabled:boolean})=>{
    const url=base+'/destinations/'+id+'/settings'
    const {data}=await apiRequest<{version:number;settings:Preferences}>(url)
    return apiRequest(url,{method:'PUT',body:JSON.stringify({
      expected_version:data.version,settings:{...data.settings,active:enabled},
    })})
  },onSuccess:()=>saved('Number status saved')})
  // The Status dropdown of a number: Active and Inactive switch an approved number; Draft takes it back to a draft; a draft is approved to become Active.
  const setStatus=useMutation({mutationFn:async({row,to}:{row:Destination;to:'Active'|'Inactive'|'Draft'})=>{
    const approval=base+'/destinations/'+row.id+'/approval'
    if(to==='Draft'){if(row.status==='approved')await apiRequest(approval,{method:'DELETE'});return}
    if(row.status!=='approved')await apiRequest(approval,{method:'POST',body:'{}'})
    const url=base+'/destinations/'+row.id+'/settings'
    const {data}=await apiRequest<{version:number;settings:Preferences}>(url)
    const enabled=to==='Active'
    if((data.settings.active!==false)!==enabled)await apiRequest(url,{method:'PUT',body:JSON.stringify({expected_version:data.version,settings:{...data.settings,active:enabled}})})
  },onSuccess:()=>saved('Number status saved'),onError:error=>notify(error instanceof Error?error.message:'The status could not be changed.')})
  if(editor?.kind==='duplicate'&&editor.row)return <ResourceSettingsEditor kind="did"
    duplicateId={editor.row.id} name={editor.row.name} writable={!!writable}
    close={()=>setEditor(null)} saved={()=>saved('Duplicate saved as a draft')}/>
  if(editor?.kind==='destination'&&(editor.row||fixedKind))return <ResourceSettingsEditor
    kind={editor.row?.kind??fixedKind!} id={editor.row?.id} name={editor.row?.name} code={editor.row?.code}
    writable={!!writable} close={()=>setEditor(null)} saved={()=>saved('Inbound settings saved')}/>
  if(editor?.kind==='flow')return <InboundEditor base={base} editor={editor} destinations={dest.data??[]}
    close={()=>setEditor(null)} saved={()=>saved('IVR menu saved')}/>
  return (
    <section className={view?'outbound-register':undefined}>
      {editor?.kind==='remove'&&editor.row&&<Modal title={'Remove '+number(editor.row)} onClose={()=>{if(!removeNumber.isPending)setEditor(null)}}>
        <div className="grid gap-3">
          <p>This takes the number out of the number inventory with its routing settings. Calls to it will no longer be routed. A number that is still added to a campaign, is an extension's outbound number or is used in a call flow cannot be removed until it is released there.</p>
          {removeNumber.isError&&<ErrorState message={removeNumber.error instanceof ApiError?(Object.values(removeNumber.error.fields)[0]??removeNumber.error.message):removeNumber.error instanceof Error?removeNumber.error.message:'The number could not be removed.'}/>}
          {removeNumber.error instanceof ApiError&&/outbound number of extension/.test(String(Object.values(removeNumber.error.fields)[0]??''))&&<p>If that extension no longer needs this number, you can clear it from the extension and remove the number in one step. The extension stays; it just has no outbound number until you give it another.</p>}
          <div className="flex gap-2">
            <Button variant="danger" disabled={removeNumber.isPending} onClick={()=>removeNumber.mutate({id:editor.row!.id})}>{removeNumber.isPending?'Removing…':'Remove number'}</Button>
            {removeNumber.error instanceof ApiError&&/outbound number of extension/.test(String(Object.values(removeNumber.error.fields)[0]??''))&&<Button variant="danger" disabled={removeNumber.isPending} onClick={()=>removeNumber.mutate({id:editor.row!.id,release:true})}>Clear from extension and remove</Button>}
            <Button disabled={removeNumber.isPending} onClick={()=>setEditor(null)}>Cancel</Button>
          </div>
        </div>
      </Modal>}
      {editor?.kind==='assign'&&editor.row&&<AssignNumber base={base} id={editor.row.id} label={number(editor.row)} approved={editor.row.status==='approved'}
        targets={targets} close={()=>setEditor(null)} saved={saved}/>}
      <PageHeader
        title={view ?? 'Inbound and IVR'}
        description={view==='Numbers'?'Manage inbound numbers and their local routing settings.':view==='Queues'?'Configure queue staffing and what callers experience while waiting.':
          view==='IVR'?'Build and rehearse digit menus for approved numbers.':'Approved destinations, flow drafts and observed queue history'}
      >
        <Button onClick={() => {void current.refetch();if(view==='Numbers')void targets.refetch()}}
          disabled={current.isFetching||targets.isFetching}>{current.isFetching||targets.isFetching ? 'Refreshing…' : 'Refresh'}</Button>
        {view==='Numbers'&&writable&&<><Button onClick={()=>setImporting('file')}>Import numbers</Button>
          <Button onClick={()=>setImporting('paste')}>Paste numbers</Button></>}
        {writable && tab !== 'history' && (
          <Button
            variant="primary"
            onClick={openNew}
          >
            {newLabel}
          </Button>
        )}
      </PageHeader>
      {view==='IVR'&&flows.data&&<RegisterSummary metrics={[{label:'Menus',value:flows.data.length},
        {label:'Entry numbers',value:new Set(flows.data.map(row=>row.did_id)).size}]}/>}
      {fixedKind&&dest.data&&<RegisterSummary metrics={view==='Numbers'?[
        {label:'Numbers',value:items.length},{label:'Active',value:items.filter(row=>active(row)==='Active').length},
        {label:'Inactive',value:items.filter(row=>active(row)==='Inactive').length},{label:'Draft',value:items.length-approved},
      ]:[{label:view!,value:items.length},{label:'Approved',value:approved},{label:'Draft',value:items.length-approved}]}/>}
      {view==='Numbers'&&lifecycle.isError&&<ErrorState message={lifecycle.error.message}/>}
      {!view&&dest.data && <RegisterSummary metrics={[
        {label:'Entry DIDs',value:dest.data.filter(row=>row.kind==='did').length},
        {label:'Queues',value:dest.data.filter(row=>row.kind==='queue').length},
        {label:'Awaiting approval',value:dest.data.filter(row=>row.status==='draft').length},
      ]}/>}
      {!view && <Tabs
        label="Inbound records"
        tabs={[
          { id: 'destinations', label: 'Destinations' },
          { id: 'flows', label: 'Flow drafts' },
          { id: 'history', label: 'Queue history' },
        ]}
        value={tab}
        onChange={setTab}
      />}
      {current.isLoading ? (
        <Skeleton />
      ) : current.isError ? (
        <ErrorState
          message={current.error?.message ?? 'Unable to load the selected records'}
          retry={() => void current.refetch()}
        />
      ) : tab === 'destinations' ? (
        <DataTable
          title={view??'Service destinations'} className={view==='Numbers'?'outbound-table inbound-numbers-table':view?'outbound-table':undefined}
          register={view?{recordName:view==='Numbers'?'number':'queue',emptyDescription:'Add an entry to configure and approve it for rehearsal.',
            emptyAction:writable&&<Button onClick={openNew}>Add the first {view==='Numbers'?'number':'queue'}</Button>}:undefined}
          empty={view==='Numbers'?'No inbound numbers':view==='Queues'?'No queues':undefined}
          searchPlaceholder={view==='Numbers'?'Search inbound numbers':view==='Queues'?'Search queues by name or purpose':undefined}
          searchValue={view?(row)=>[row.name,row.code,number(row),row.settings?.description,route(row)].join(' '):undefined}
          filter={view?{label:'Status',segmented:true,options:(view==='Numbers'?['Active','Inactive','Draft']:['Approved','Draft'])
            .map(label=>({value:label,label})),match:(row,value)=>active(row)===value}:undefined}
          rows={items}
          rowId={(r) => r.id}
          actionLabel={view?row=>row.name:undefined}
          columns={[
            { id: 'name', label: view==='Numbers'?'Number':view==='Queues'?'Queue':'Name', value: (r) => view==='Numbers'?number(r):r.name,
              render:view==='Numbers'?(r:Destination)=><button type="button" className="text-link"
                onClick={()=>setEditor({kind:'destination',row:r})}>{number(r)}</button>:undefined },
            ...(view==='Numbers'?[{id:'description',label:'Description',value:(r:Destination)=>r.settings?.description??r.name},
              {id:'route',label:'Destination',value:route}]:view==='Queues'?[{id:'description',label:'What it is for',value:(r:Destination)=>r.settings?.description??'—'},
              {id:'strategy',label:'Distribution',value:(r:Destination)=>r.settings?.strategy??'—'},
              {id:'agents',label:'Staff',value:(r:Destination)=>r.settings?.agent_ids?.length??0},
              {id:'wait',label:'Max wait',value:(r:Destination)=>r.settings?.max_wait_seconds??'—'},
              {id:'wrap',label:'Wrap-up',value:(r:Destination)=>r.settings?.wrap_up_seconds??'—'}]:[
              {id:'code',label:'Fixture code',value:(r:Destination)=>r.code},{id:'kind',label:'Kind',value:(r:Destination)=>r.kind}]),
            {
              id: 'status',
              label: 'Status',
              value: active,
              render: (r) => view==='Numbers'&&writable
                ? <select className={'status-select '+(active(r)==='Active'?'is-active':active(r)==='Inactive'?'is-inactive':'is-draft')} aria-label={'Status of '+number(r)} value={active(r)}
                    disabled={setStatus.isPending||(r.status!=='approved'&&role!=='owner')}
                    onChange={e=>setStatus.mutate({row:r,to:e.target.value as 'Active'|'Inactive'|'Draft'})}>
                    <option value="Active" disabled={r.status!=='approved'&&role!=='owner'}>Active</option>
                    <option value="Inactive" disabled={r.status!=='approved'}>Inactive</option>
                    <option value="Draft" disabled={role!=='owner'}>Draft</option>
                  </select>
                : <Status tone={r.status === 'approved'&&r.settings?.active!==false ? 'good' : 'neutral'}>{active(r)}</Status>,
            },
          ]}
          actions={
            (r) => <><Button onClick={()=>setEditor({kind:'destination',row:r})}>{view==='Numbers'&&writable?'Edit':'Settings'}</Button>
              {view==='Numbers'&&writable&&<Button onClick={()=>setEditor({kind:'assign',row:r})}>Assign</Button>}
              {view==='Numbers'&&writable&&<Button onClick={()=>setEditor({kind:'duplicate',row:r})}>Duplicate</Button>}
              {view==='Numbers'&&writable&&<Button variant="danger" onClick={()=>{removeNumber.reset();setEditor({kind:'remove',row:r})}}>Remove</Button>}
              {view==='Numbers'&&writable&&r.status==='approved'&&<Button disabled={lifecycle.isPending} onClick={()=>
                lifecycle.mutate({id:r.id,enabled:r.settings?.active===false})}>{r.settings?.active===false?'Activate':'Deactivate'}</Button>}
              {writable && role==='owner' && r.status==='draft' && <Button onClick={()=>setEditor({kind:'approve',row:r})}>Approve</Button>}</>
          }
        />
      ) : tab === 'flows' ? (
        <DataTable
          title={view?'IVR menus':'Flow drafts'} className={view?'outbound-table':undefined}
          searchPlaceholder={view?'Search menus by name or entry number':undefined}
          register={view?{recordName:'menu',emptyDescription:'Add an IVR menu to route keypad input to approved queues.',
            emptyAction:writable&&<Button onClick={openNew}>Add the first menu</Button>}:undefined}
          empty={view?'No IVR menus':undefined}
          rows={flows.data ?? []}
          rowId={(r) => r.id}
          actionLabel={view?row=>row.name:undefined}
          columns={[
            { id: 'name', label: 'Name', value: (r) => r.name },
            {
              id: 'did',
              label: 'Entry DID',
              value: (r) => dest.data?.find((d) => d.id === r.did_id)?.name ?? r.did_id,
            },
            { id: 'version', label: 'Version', value: (r) => r.version },
          ]}
          actions={
            writable
              ? (r) => <Button onClick={() => setEditor({ kind: 'flow', flow: r })}>Edit draft</Button>
              : undefined
          }
        />
      ) : (
        <DataTable
          title="Observed inbound calls" date={(r) => r.observed_at}
          rows={history.data ?? []}
          rowId={(r) => r.call_id}
          columns={[
            { id: 'call', label: 'Correlation', value: (r) => r.correlation_id },
            { id: 'queue', label: 'Queue', value: (r) => r.queue_code ?? 'Unknown' },
            { id: 'state', label: 'State', value: (r) => r.state },
            { id: 'time', label: 'Observed at', value: (r) => r.observed_at },
            {
              id: 'stale',
              label: 'Freshness',
              value: (r) => (r.stale ? 'Stale' : 'Current'),
              render: (r) => (
                <Status tone={r.stale ? 'warn' : 'good'}>{r.stale ? 'Stale' : 'Current'}</Status>
              ),
            },
          ]}
        />
      )}
      {importing&&<NumberImport base={base} mode={importing} close={()=>setImporting(null)} saved={count=>saved(`${count} number ${count===1?'draft':'drafts'} imported`)}/>}
      {editor && editor.kind !== 'assign' && editor.kind !== 'remove' && (
        <InboundEditor
          fixedKind={fixedKind}
          base={base}
          editor={editor}
          destinations={dest.data ?? []}
          close={() => setEditor(null)}
          saved={()=>saved('Inbound record saved')}
        />
      )}
    </section>
  )
}
function InboundEditor({
  fixedKind,
  base,
  editor,
  destinations,
  close,
  saved,
}: {
  fixedKind?: Destination['kind']
  base: string
  editor: Editor
  destinations: Destination[]
  close: () => void
  saved: () => Promise<void>
}) {
  const queues = destinations.filter((r) => r.kind === 'queue' && r.status === 'approved'),
    dids = destinations.filter((r) => r.kind === 'did' && r.status === 'approved')
  const { register, handleSubmit, setValue, getValues } = useForm({
    defaultValues: {
      name: editor.flow?.name ?? '',
      code: '',
      kind: fixedKind ?? 'queue',
      did: String(editor.flow?.did_id ?? ''),
      queue: '',
      graph: editor.flow ? JSON.stringify(editor.flow.graph, null, 2) : '',
    },
  })
  const [digits,setDigits] = useState<MenuDigits>(() => readMenu(editor.flow?.graph) ?? {routes:{},fallback:''})
  const [advanced, setAdvanced] = useState(!!editor.flow && !readMenu(editor.flow.graph))
  const [part,setPart] = useState('Overview')
  const [graphError,setGraphError] = useState('')
  const formId = useId()
  const mutation = useMutation({
    mutationFn: async (v: {
      name: string
      code: string
      kind: string
      did: string
      queue: string
      graph: string
    }) => {
      if (editor.kind === 'approve')
        return apiRequest(base + '/destinations/' + editor.row?.id + '/approval', { method: 'POST' })
      if (editor.kind === 'destination')
        return apiRequest(base + '/destinations', {
          method: 'POST',
          body: JSON.stringify({ name: v.name.trim(), code: v.code, kind: fixedKind ?? v.kind }),
        })
      let graph: unknown
      if (advanced) {
        try {
          graph = JSON.parse(v.graph)
        } catch {
          throw new Error('Enter a valid JSON graph.')
        }
      } else {
        const original = readMenu(editor.flow?.graph)
        graph = original && JSON.stringify(original) === JSON.stringify(digits) ? editor.flow?.graph : menuGraph(digits)
      }
      return apiRequest(base + '/flows' + (editor.flow ? '/' + editor.flow.id : ''), {
        method: editor.flow ? 'PATCH' : 'POST',
        body: JSON.stringify({
          name: v.name.trim(),
          did_id: Number(v.did),
          graph,
          ...(editor.flow ? { expected_version: editor.flow.version } : {}),
        }),
      })
    },
    onSuccess: saved,
  })
  const title =
    editor.kind === 'approve'
      ? 'Approve destination'
      : editor.kind === 'flow'
        ? editor.flow ? 'Edit IVR menu' : 'New IVR menu'
        : 'Add destination'
  useEffect(()=>{
    if(editor.kind!=='flow')return
    const dismiss=(event:KeyboardEvent)=>{if(event.key==='Escape'&&!mutation.isPending)close()}
    window.addEventListener('keydown',dismiss)
    return ()=>window.removeEventListener('keydown',dismiss)
  },[editor.kind,mutation.isPending,close])
  const form = (
      <form id={formId} className="space-y-4" onSubmit={handleSubmit((v) => mutation.mutate(v))}>
        {editor.kind === 'flow' && <Tabs label="IVR menu sections" value={part} onChange={setPart}
          tabs={['Overview','Digits','When nothing works','Caller’s view'].map(id=>({id,label:id}))} />}
        {editor.kind === 'approve' ? (
          <p>Approve {editor.row?.name} for local simulation?</p>
        ) : (
          <div hidden={editor.kind === 'flow' && part !== 'Overview'}><Field label="Name">
            <input {...register('name')} maxLength={100} required onInvalid={()=>setPart('Overview')} />
          </Field></div>
        )}
        {editor.kind === 'destination' && (
          <>
            <Field label="Fixture code">
              <input {...register('code')} required pattern={'[a-z][a-z0-9_\\-]*'} maxLength={48} />
            </Field>
            <Field label="Kind">
              <select {...register('kind')} disabled={Boolean(fixedKind)}>
                <option value="queue">Queue</option>
                <option value="did">DID reference</option>
              </select>
            </Field>
          </>
        )}
        {editor.kind === 'flow' && (
          <>
            <div hidden={part !== 'Overview'}><Field label="Approved entry DID">
              <select required {...register('did')} onInvalid={()=>setPart('Overview')}>
                <option value="">Select DID</option>
                {dids.map((d) => (
                  <option value={d.id} key={d.id}>
                    {d.name}
                  </option>
                ))}
              </select>
            </Field></div>
            <div hidden={part !== 'Digits'}><label>
              <input type="checkbox" checked={advanced} onChange={(e) => {
                setGraphError('')
                if (e.target.checked) setValue('graph', JSON.stringify(menuGraph(digits),null,2))
                else {
                  let parsed
                  try { parsed=readMenu(JSON.parse(getValues('graph'))) } catch { parsed=null }
                  if(!parsed){setGraphError('This graph requires the complete graph editor.');return}
                  setDigits(parsed)
                }
                setAdvanced(e.target.checked)
              }} />{' '}
              Edit complete graph
            </label>
            {advanced ? (
              <Field label="Menu graph JSON">
                <textarea rows={8} required {...register('graph')} />
              </Field>
            ) : (
              <>
                <div className="editor-fields panel p-3">{'1234567890'.split('').map(digit => <Field key={digit} label={'Digit ' + digit}>
                  <select aria-label={'Digit '+digit} value={digits.routes[digit] ?? ''} onChange={e => setDigits({...digits,routes:{...digits.routes,[digit]:e.target.value}})}>
                    <option value="">Use fallback</option>{queues.map(q=><option value={q.id} key={q.id}>{q.name}</option>)}
                  </select></Field>)}</div>
              </>
            )}{graphError && <ErrorState message={graphError}/>}</div>
            {part === 'When nothing works' && (advanced ? <p>The complete graph defines the fallback for each menu.</p> :
              <Field label="Unrecognized digit or no input"><select value={digits.fallback} onChange={e=>setDigits({...digits,fallback:e.target.value})}>
                <option value="">End the menu</option>{queues.map(q=><option value={q.id} key={q.id}>{q.name}</option>)}</select></Field>)}
            {part === 'Caller’s view' && (advanced ? <p>Use the complete graph to inspect this menu's paths.</p> :
              <section className="panel p-4 space-y-3"><h2>Caller’s path</h2>
                <ul className="grid gap-2">{Object.entries(digits.routes).filter(([,v])=>v).map(([k,v])=><li key={k}>Press {k} — {queues.find(q=>String(q.id)===v)?.name}</li>)}
                <li>Otherwise — {queues.find(q=>String(q.id)===digits.fallback)?.name ?? 'End the menu'}</li></ul></section>)}
          </>
        )}
        {mutation.isError && <ErrorState message={mutation.error.message} />}
        {editor.kind!=='flow'&&<Button type="submit" disabled={mutation.isPending} variant="primary">
          {editor.kind === 'approve' ? 'Approve' : 'Save draft'}
        </Button>}
      </form>
  )
  if(editor.kind==='flow')return <section role="region" aria-label="Record editor" className="outbound-editor grid gap-3">
    <PageHeader title={title} description="Link an approved entry number, set digit destinations and check the fallback.">
      <Button disabled={mutation.isPending} onClick={close}>Cancel</Button>
      <Button type="submit" form={formId} disabled={mutation.isPending} variant="primary">{editor.flow?'Save changes':'Create menu'}</Button>
    </PageHeader>
    {form}
  </section>
  return <Modal title={title} onClose={()=>{if(!mutation.isPending)close()}}>{form}</Modal>
}
export default [
  ...(['Numbers','IVR','Queues'] as const).map(view => ({
    path:'/'+view.toLowerCase(),title:view,group:'Inbound',icon:GitBranch,permission:'inbound.read',
    authenticated:true,requiresOrg:true,Component:()=> <InboundPage view={view}/>,
  })),
  {
    path: '/inbound',
    title: 'Inbound and IVR',
    group: 'Operations',
    icon: GitBranch,
    permission: 'inbound.read',
    authenticated: true,
    requiresOrg: true,
    Component: InboundPage,
  },
] satisfies WorkspacePage[]
