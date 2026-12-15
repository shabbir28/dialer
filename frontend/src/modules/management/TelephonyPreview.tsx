import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import definitions from '../../../../backend/resources/configuration-catalog.json'
import { Button, Field } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { TrunkLeadFields, syntheticLead } from '../configuration-review/TrunkTools'
import { readDirectory } from '../organizations/directory'
import { useWorkspace } from '../../workspace-context'

interface Plan {
  decision: 'planned' | 'unavailable'
  reason: keyof typeof reasons
  entry: string | null
  destination: string | null
  group_id: number | null
  node: string | null
  driver: string | null
  trunk: string | null
  peer: string | null
  node_channels: number
  trunk_channels: number
  free_after: number | null
  proxy_dialogs_free: number | null
  trunk_free_after: number | null
  campaign_revision: number | null
  preferred_trunk: string | null
  selection: 'rotation' | 'preferred' | 'fallback' | null
  trace: {stage: keyof typeof stages; outcome: 'passed' | 'blocked'; reason: string}[]
}
const reasons = {
  no_matching_entry: 'No enabled entry matches this context and extension.',
  no_eligible_node: 'No ready node in this group has sufficient known channel and dialog capacity.',
  no_compatible_trunk: 'No trunk meets the routing, driver, peer, bridge and capacity requirements.',
  capacity_available: 'The selected node and trunk have room for this scenario.',
  campaign_not_active: 'The campaign needs an active published revision.',
  campaign_call_kind_unavailable: 'Auto-dial is unavailable in this campaign mode.',
}
const stages = {campaign:'Campaign', dialplan:'Dialplan', voice_node:'Voice node', trunk:'SIP trunk'}
const traceReasons: Record<string,string> = {
  published_revision:'Published configuration loaded.',
  campaign_not_active:'No active revision available for this campaign.',
  campaign_call_kind_unavailable:'The campaign mode does not allow auto-dial.',
  matched:'Dialplan entry matched.',
  no_matching_entry:'No rule matched the context and digits.',
  node_capacity_available:'At least one voice node meets the channel budget.',
  no_eligible_node:'No voice node met the channel budget.',
  no_compatible_trunk:'No compatible trunk passed the filters.',
  preferred:'Campaign trunk selected.', fallback:'Campaign trunk was unavailable. A compatible trunk was selected.',
  rotation:'Compatible trunk selected by rotation.',
}
const offerFields = definitions['sip-profiles'].fields.filter(f => ['transport', 'media', 'codec', 'dtmf'].includes(f.key))

export function TelephonyPreview({ orgId }: { orgId: number }) {
  const [dirty, setDirty] = useState(false)
  const [campaignId, setCampaignId] = useState('')
  const [showCampaign, setShowCampaign] = useState(false)
  const {session} = useWorkspace()
  const allowed = session?.permissions.includes('campaigns.read')
  const campaignPath = '/api/v1/organizations/' + orgId + '/campaigns'
  const campaigns = useQuery({
    queryKey: ['registry',campaignPath], enabled:showCampaign && !!allowed,
    queryFn: ({signal}) => readDirectory<{id:number;name:string;archived_at:string|null}>(campaignPath,signal),
  })
  const preview = useMutation({
    mutationFn: async (body: object) => (await apiRequest<Plan>('/api/v1/organizations/' + orgId + '/telephony/preview', {
      method: 'POST', body: JSON.stringify(body),
    })).data,
  })
  const result = dirty ? undefined : preview.data
  const error = dirty ? undefined : preview.error
  return <section className="panel dp-sim" aria-label="Route simulation">
    <div className="dp-sim-head"><h2>Route simulation</h2><p>Test an extension against your saved entries and channel budgets.</p></div>
    <form className="dp-sim-form" onChange={() => setDirty(true)} onSubmit={event => {
      event.preventDefault()
      const values = new FormData(event.currentTarget)
      const sample = String(values.get('sample') ?? '').trim()
      const offer = Object.fromEntries(offerFields.filter(f => values.get(f.key)).map(f => [f.key, values.get(f.key)]))
      const lead = syntheticLead(values)
      setDirty(false)
      preview.mutate({ context: values.get('context'), extension: values.get('extension'), sequence: Number(values.get('sequence')),
        ...(campaignId ? {campaign_id:Number(campaignId),call_kind:values.get('call_kind')} : {}),
        ...(sample ? { opensips_sample: sample } : {}), ...(Object.keys(offer).length ? { peer_offer: offer } : {}),
        ...(Object.keys(lead).length ? {lead} : {}) })
    }}>
      <div className="dp-sim-row">
        <Field label="Dialplan context"><input name="context" required pattern="[a-z][a-z0-9_\-]{0,47}" placeholder="office" /></Field>
        <Field label="Test extension"><input name="extension" required inputMode="numeric" pattern="[0-9]{1,32}" placeholder="820" /></Field>
        <Field label="Rotation sequence"><input name="sequence" required type="number" min={0} max={1000000} defaultValue={0} /></Field>
        <Button type="submit" disabled={preview.isPending}>{preview.isPending ? 'Checking…' : 'Preview route'}</Button>
      </div>
      <div className="dp-sim-more">
      {allowed && <details onToggle={event=>setShowCampaign(event.currentTarget.open)}>
        <summary className="cursor-pointer">Campaign trunk preference</summary>
        <div className="grid gap-2 py-2 sm:grid-cols-2">
          <Field label="Campaign"><select value={campaignId} onChange={event=>setCampaignId(event.target.value)}>
            <option value="">Use dialplan rotation</option>
            {campaigns.data?.filter(row=>!row.archived_at).map(row=><option key={row.id} value={row.id}>{row.name}</option>)}
          </select></Field>
          <Field label="Call kind"><select name="call_kind" disabled={!campaignId}>
            <option value="manual">Manual dial</option><option value="auto">Auto-dial</option>
            <option value="transfer">Transfer or three-way</option>
          </select></Field>
        </div>
        {showCampaign&&campaigns.isPending&&<p role="status">Loading campaigns…</p>}
        {campaigns.isError&&<Button onClick={()=>void campaigns.refetch()}>Retry loading campaigns</Button>}
      </details>}
      <details><summary className="cursor-pointer">Lead facts for routing filters</summary>
        <div className="py-2"><TrunkLeadFields/></div>
      </details>
      <details><summary className="cursor-pointer">Peer settings and OpenSIPS sample</summary>
        <div className="grid gap-3 py-3 sm:grid-cols-2 lg:grid-cols-4">
          {offerFields.map(f => <Field key={f.key} label={f.label}><select name={f.key}>
            <option value="">Any configured value</option>
            {f.options?.map(value => <option key={value}>{value}</option>)}
          </select></Field>)}
        </div>
        <Field label="OpenSIPS 3.6 lb_list text (optional)"><textarea rows={3} name="sample" maxLength={16384}
          placeholder={'Destination:: sip:node.example.test:5060 id=1 enabled=yes auto-re=on\nResource:: dialogs max=40 load=8'} /></Field>
      </details>
      </div>
    </form>
    {error && <p role="alert">{error instanceof ApiError ? Object.values(error.fields)[0] ?? error.message : error.message}</p>}
    {result && <div role="status" className="grid gap-2">
      <strong>{reasons[result.reason]}</strong>
      <ol aria-label="Routing chain" className="grid gap-2 sm:grid-cols-2">
        {result.trace.map(step=><li key={step.stage} className="settings-output">
          <strong>{stages[step.stage]}</strong>
          <p>{traceReasons[step.reason] ?? step.reason}</p>
        </li>)}
      </ol>
      {result.campaign_revision !== null && <p>Campaign revision {result.campaign_revision}
        {result.preferred_trunk && ' · Preferred trunk ' + result.preferred_trunk}</p>}
      {result.entry && <div className="grid gap-4 border-t border-current/15 pt-3 lg:grid-cols-2">
        <PreviewDetails title="Matched route" values={{ Entry: result.entry, Group: result.group_id,
          'Server node': result.node, Driver: result.driver, Trunk: result.trunk, 'Remote peer': result.peer, Destination: result.destination }} />
        <PreviewDetails title="Channel budget" values={{ 'Node channels required': result.node_channels,
          'Trunk channels required': result.trunk_channels, 'Node channels left': result.free_after,
          'Trunk channels left': result.trunk_free_after, 'Free dialogs in sample': result.proxy_dialogs_free }} />
      </div>}
    </div>}
  </section>
}

function PreviewDetails({ title, values }: { title: string; values: Record<string, number | string | null> }) {
  return <section><h3 className="mb-2 text-sm font-semibold">{title}</h3>
    <dl className="grid grid-cols-2 gap-x-3 gap-y-2">
      {Object.entries(values).filter(([, value]) => value !== null).map(([label, value]) =>
        <div key={label} className={label === 'Destination' ? 'col-span-2' : 'min-w-0'}>
          <dt className="text-xs opacity-75">{label}</dt><dd className="break-all font-medium tabular-nums">{value}</dd>
        </div>)}
    </dl></section>
}
