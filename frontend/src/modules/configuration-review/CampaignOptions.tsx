import { useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import sections from '../../../../backend/resources/campaign-options.json'
import { useWorkspace } from '../../workspace-context'
import { Field, Tabs } from '../../ui'
import { readDirectory } from '../organizations/directory'

export type OptionValues = Record<string, string | number | boolean | number[]>
type OptionField = {
  group?: string
  key: string
  label: string
  type: string
  max?: number
  pattern?: string
  source?: string
  options?: string[]
}
const groups: Record<string, OptionField[]> = sections
const sources: Record<string, [string, string]> = {
  team: ['teams', 'organizations.read'],
  'audio-library':['configuration-references/audio-library','recordings.read'],
  'custom-fields':['configuration-references/custom-fields','leads.read'],
  queue:['inbound/destinations','inbound.read'],
  ivr:['inbound/flows','inbound.read'],
  list: ['lead-lists', 'leads.read'],
  trunk: ['carrier-assets', 'carriers.read'],
  'agent-scripts': ['configuration-references/agent-scripts', 'campaigns.read'],
  'caller-id-sources': ['configuration/caller-id-sources', 'carriers.read'],
  'transfer-destinations': ['configuration/transfer-destinations', 'routing.read'],
  'time-conditions': ['configuration-references/time-conditions', 'routing.read'],
}

function ReferenceSelect({
  field,
  value,
  change,
}: {
  field: OptionField
  value?: OptionValues[string]
  change: (v?: number | number[]) => void
}) {
  const { orgId, session } = useWorkspace()
  const [selection,setSelection]=useState('')
  const [segment, permission] = sources[field.source!]!
  const allowed = !!session && (!permission || session.permissions.includes(permission))
  const url = '/api/v1/organizations/' + orgId + '/' + segment
  const query = useQuery({
    queryKey: ['campaign-reference', url],
    enabled: !!orgId && allowed,
    queryFn: ({ signal }) =>
      readDirectory<{ id: number; name: string; kind?: string; status?:string; code?:string; archived_at?: string | null; fields?: { offered?: string } }>(url, signal),
  })
  const rows = (query.data ?? []).filter(
    (r) => !r.archived_at && (field.source !== 'queue' || (r.kind==='queue' && r.status==='approved')) && (field.source !== 'trunk' || r.kind === 'carrier') && (field.source !== 'agent-scripts' || r.fields?.offered !== 'No'),
  )
  if(field.type==='references'){
    const ids=Array.isArray(value)?value:[]
    return <div className="campaign-assign">
      {ids.length===0?<p className="campaign-note">No {field.label.toLowerCase()} assigned.</p>:<ol>{ids.map((id,index)=>{
        const item=rows.find(r=>r.id===id)
        return <li key={id}><span>{item?.name??item?.code??'Saved reference #'+id}</span>
          <button type="button" className="text-link" disabled={!allowed||index===0} aria-label={'Move up '+id}
            onClick={()=>{const ordered=[...ids];ordered.splice(index-1,0,...ordered.splice(index,1));change(ordered)}}>Move up</button>
          <button type="button" className="text-link" disabled={!allowed} onClick={()=>change(ids.filter(i=>i!==id))}>Remove</button></li>
      })}</ol>}
      <Field label={field.label}><select aria-label={field.label} disabled={!allowed||!query.isSuccess} value={selection} onChange={e=>setSelection(e.target.value)}>
        <option value="">{!allowed?'Access required':query.isPending?'Loading…':'Choose an item'}</option>
        {rows.filter(r=>!ids.includes(r.id)).map(r=><option key={r.id} value={r.id}>{r.name??r.code}</option>)}
      </select></Field>
      <button className="btn btn-secondary" type="button" disabled={!allowed||!selection||ids.length>=24} onClick={()=>{change([...ids,Number(selection)]);setSelection('')}}>Add</button>
      {query.isError&&<button type="button" onClick={()=>void query.refetch()}>Retry loading choices</button>}
    </div>
  }
  return (
    <Field label={field.label}>
      <select
        value={String(value ?? '')}
        disabled={!allowed || query.isPending || query.isError}
        onChange={(e) => change(e.target.value ? Number(e.target.value) : undefined)}
      >
        <option value="">
          {!allowed
            ? 'Access required'
            : query.isError
              ? 'Could not load choices'
              : query.isPending
                ? 'Loading…'
                : 'Unassigned'}
        </option>
        {value && !rows.some((r) => r.id === value) && (
          <option value={String(value)}>Saved reference #{String(value)}</option>
        )}
        {rows.map((r) => (
          <option key={r.id} value={r.id}>
            {r.name}
          </option>
        ))}
      </select>
      {query.isError && (
        <button type="button" onClick={() => void query.refetch()}>
          Retry
        </button>
      )}
    </Field>
  )
}

export function CampaignOptions({
  value,
  onChange, identity, advanced,
}: {
  value: OptionValues
  identity?: ReactNode
  advanced?: ReactNode
  onChange?: (v: OptionValues) => void
}) {
  const [tab, setTab] = useState('General')
  function change(key: string, next?: OptionValues[string]) {
    const values = { ...value }
    if (next === undefined || next === '') delete values[key]
    else values[key] = next
    if (key === 'team_ids' && Array.isArray(next)) {
      if(next.length) values.team_id=next[0]!
      else delete values.team_id
    }
    onChange?.(values)
  }
  function renderField(f: OptionField) {
    const current = f.key==='team_ids' && value.team_ids===undefined && typeof value.team_id==='number'?[value.team_id]:value[f.key]
    if (!onChange)
      return (
        <div key={f.key}>
          <small>{f.label}</small>
          <strong>
            {current === undefined
              ? 'Inherit'
              : typeof current === 'boolean'
                ? current
                  ? 'On'
                  : 'Off'
                : String(current)}
          </strong>
        </div>
      )
    if (f.type === 'reference' || f.type === 'references')
      return <ReferenceSelect key={f.key} field={f} value={current} change={(v) => change(f.key, v)} />
    if (f.type === 'toggle') return <label className="campaign-switch" key={f.key}>
      <input type="checkbox" role="switch" checked={current === true} onChange={e=>change(f.key,e.target.checked)} />
      <span>{f.label}</span>
    </label>
    if (f.type === 'choice' && f.group && (f.options?.includes('Allow') || f.options?.includes('Show'))) {
      return <div className="campaign-choice" key={f.key}><span>{f.label}</span>
        <Tabs label={f.label} value={String(current ?? '')} onChange={v=>change(f.key,v)} tabs={['',...f.options].map(id=>({id,label:id || 'Inherit'}))}/></div>
    }
    const numeric = f.type === 'number' || f.type === 'decimal'
    return <Field key={f.key} label={f.label}>
      {f.type === 'choice' ? <select aria-label={f.label} value={String(current ?? '')} onChange={e=>change(f.key,e.target.value)}>
        <option value="">Use workspace default</option>
        {f.options?.map(o=><option key={o} value={o}>{o === 'Ratio' ? 'Ratio (predictive)' : o}</option>)}
      </select> : f.key === 'description' ? <textarea aria-label={f.label} rows={3} maxLength={f.max} value={String(current ?? '')}
        placeholder="What this campaign is for" onChange={e=>change(f.key,e.target.value)}/> :
        <input type={numeric?'number':'text'} min={numeric?0:undefined} max={numeric?f.max:undefined}
          step={f.type==='decimal'?'any':undefined} pattern={f.pattern} maxLength={numeric?undefined:f.max}
          value={String(current ?? '')} onChange={e=>change(f.key,e.target.value && numeric?Number(e.target.value):e.target.value)}/>}
    </Field>
  }
  const headings: Record<string,string> = {'Trunks & caller ID':'Trunks','Answering machines':'Answering machine detection','Recording & audio':'Call recording',Compliance:'Calling hours and consent',Transfers:'Transfer destinations',Assignments:'Agent groups and lead lists',Advanced:'Keypad and events'}
  function heading(f: OptionField) {
    if (tab==='General' && ['description','dial_mode','requested_status'].includes(f.key)) return 'Identity'
    if (f.group) return f.group
    if (tab==='General') return "On the agent’s screen"
    return headings[tab] ?? tab
  }
  const mode = value.dial_mode ?? 'Manual'
  const modeTabs = ['Preview','Blended','Press-1'].includes(String(mode)) ? [String(mode)] : []
  const tabs = ['General','Trunks & caller ID',...modeTabs,...(['Ratio','Blended','Press-1'].includes(String(mode))?['Pacing']:[]),
    ...(mode==='Inbound'?[]:['Answering machines']),'Recording & audio','Compliance','Transfers','Assignments','Advanced']
  const visible = groups[tab]!.filter(f=>f.key!=='team_id' && (f.key!=='auto_trunk'||['Ratio','Press-1','Blended'].includes(String(mode))||value.auto_trunk!==undefined))
  const panels = [...new Set(visible.map(heading))]
  return (
    <div className="campaign-options">
      <Tabs label="Campaign configuration sections" value={tab} onChange={setTab}
        tabs={tabs.map(label=>({id:label,label}))}/>
      <div className="campaign-panels">
        {panels.map(group=><section key={group} className="campaign-card">
          <header><h2>{group}</h2></header>
          <div className="campaign-inputs">
            {group==='Identity' && identity}
            {visible.filter(f=>heading(f)===group).sort((a,b)=>Number(b.key==='script_id')-Number(a.key==='script_id')).map(renderField)}
          </div>
        </section>)}
        {tab==='Advanced' && advanced}
      </div>
      {tab === 'Compliance' && (
        <small>Consent and suppression checks always apply to local eligibility.</small>
      )}
    </div>
  )
}
