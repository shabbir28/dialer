import { useState } from 'react'
import { FilterLeads } from './FilterLeads'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  BookOpen,
  Cable,
  Clock,
  Headset,
  ListFilter,
  ListTree,
  Mic,
  Phone,
  Shield,
  SlidersHorizontal,
  Users,
} from 'lucide-react'
import { z } from 'zod'
import definitions from '../../../../backend/resources/configuration-catalog.json'
import { LocalMedia } from './LocalMedia'
import { HoldMusicPlay } from './HoldMusicPlay'
import { canViewDispositionActivity, DispositionActivityPage, DispositionMetrics } from './DispositionActivity'
import { TelephonyPreview } from './TelephonyPreview'
import { CidResponsePreview } from './CidResponsePreview'
import {
  CampaignSelection, LeadConditions, RoutingSettingPreview, ScheduleRules, ScriptWording, UploadClip, normalizeConditions,
} from './SettingsEditors'
import { legacyCondition, legacyHours, type SettingsFields } from './settings-model'
import { TrunkConditions, normalizeTrunkConditions } from '../configuration-review/TrunkTools'
import { registerFilter, registerViews } from './register-views'
import { outboundCatalog, vendorCost, type OutboundRow } from './outbound-register'
import './outbound.css'
import './dialplan-compact.css'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { ActionForm, type FormValues, type InputField } from '../RegisterTools'
import { Button, PageHeader, EmptyState, ErrorState, RegisterSummary, Skeleton, Modal, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import type { WorkspacePage } from '../../workspace-types'

interface SettingField {
  help?: string
  optional?: boolean
  format?: string
  key: string
  label: string
  type?: string
  min?: number
  max?: number
  pattern?: string
  options?: string[]
  control?: string
  initial?: string
  reference?: string
}
interface Definition {
  title: string
  item: string
  group: string
  description: string
  domain: string
  fields: SettingField[]
  sections?: Record<string, string[]>
  nameLabel?: string
}
interface Row {
  id: number
  name: string
  version: number
  fields: SettingsFields
  access?: { guest_pin_set: boolean; host_pin_set: boolean }
}
type Editor = { mode: 'create'; copy?: Row; upload?: boolean } | { mode: 'edit' | 'archive'; row: Row }

const compactColumns: Record<string, string[]> = {
  'audio-library': ['purpose', 'notes'],
  soundboards: ['description', 'layout', 'campaign_ids'],
  'time-conditions': ['zone', 'schedule', 'open_destination', 'closed_destination'],
  'agent-scripts': ['offered'],
  'disposition-codes': ['code', 'category', 'position', 'campaign_ids'],
  'pause-codes': ['code', 'position', 'campaign_id', 'billable', 'approval', 'time_limit'],
  'custom-fields': ['key', 'type', 'position', 'required', 'read_only'],
  'lead-filters': ['description', 'rules', 'campaign_ids', 'active'],
  'music-on-hold': ['clips', 'order', 'active'],
  'queue-groups': ['queues', 'active'],
  'status-groups': ['statuses'],
  'cid-groups': ['sources', 'strategy', 'active'],
  'vm-message-groups': ['messages', 'rotation', 'active'],
}

/** A disposition code from its label: the first and the last letter, e.g. "Call Back" gives "ck". */
function dispositionCode(label: string) {
  const letters = label.replace(/[^a-z0-9]/gi, '').toLowerCase()
  return letters.length > 1 ? letters.charAt(0) + letters.charAt(letters.length - 1) : letters
}

function configurationMetrics(kind: string, rows: Row[], total: number) {
  const sum = (key: string) => rows.reduce((n, row) => n + Number(row.fields[key]), 0)
  const distinct = (key: string) => new Set(rows.map((row) => row.fields[key])).size
  const indicators: Record<string, () => [string, string | number]> = {
    'remote-agents': () => ['Open lines', sum('lines')],
    conferences: () => ['Room seats', sum('seats')],
    'audio-library': () => ['Audio purposes', distinct('purpose')],
    'caller-id-sources': () => ['Referenced pools', distinct('pool')],
    'transfer-destinations': () => ['Codecs in use', distinct('codec')],
    'lead-vendors': () => [
      'Average cost per lead (cents)',
      rows.length ? (sum('cost') / rows.length).toLocaleString(undefined, { maximumFractionDigits: 1 }) : '—',
    ],
    'time-conditions': () => ['Time zones', distinct('zone')],
    'custom-fields': () => ['Field types', distinct('type')],
    'lead-filters': () => ['Active filters', rows.filter(row => row.fields.active !== 'No').length],
    'disposition-codes': () => ['Outcome categories', distinct('category')],
    'sip-profiles': () => ['Ready trunks', rows.filter(row => row.fields.status === 'ready').length],
    'load-balancing': () => ['Configured channels', sum('channel_limit')],
    'dialplan-entries': () => ['Enabled entries', rows.filter(row => row.fields.status === 'enabled').length],
  }
  const signal = indicators[kind]?.()
  const suffix = total > rows.length ? ' on this page' : ''
  return [
    { label: 'Total records', value: total },
    { label: 'Revised records' + suffix, value: rows.filter((row) => row.version > 1).length },
    ...(signal ? [{ label: signal[0] + suffix, value: signal[1] }] : []),
  ]
}

function Catalog({ kind, definition: d }: { kind: string; definition: Definition }) {
  const { orgId, organizations, session, notify } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const [campaignFilter, setCampaignFilter] = useState({ orgId, value: '' })
  const selectedCampaign = kind === 'disposition-codes' && campaignFilter.orgId === orgId ? campaignFilter.value : ''
  const [archive, setArchive] = useState<Editor | null>(null)
  const [media, setMedia] = useState<Row | null>(null)
  const [sample,setSample] = useState<Row | null>(null)
  const [routingPreview, setRoutingPreview] = useState<Row | null>(null)
  const [message,setMessage] = useState<number|null>(null)
  const hasMedia =
    (kind === 'audio-library' || kind === 'soundboards') && session?.permissions.includes('recordings.read')
  const canListen = kind === 'music-on-hold' && !!orgId && !!session?.permissions.includes('recordings.read')
    && !!session?.permissions.includes('settings.read')
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/configuration/' + kind
  const prefix = useLocation().pathname.startsWith('/tools/') ? '/tools' : '/admin'
  const assetKind = kind === 'sip-profiles' ? 'carrier' : kind === 'load-balancing' ? 'server' : kind === 'extension-profiles' ? 'endpoint' : null
  const inventoryLabel = assetKind === 'server' ? 'Server' : assetKind === 'endpoint' ? 'Extension' : 'Trunk'
  const remote = kind === 'remote-agents'
  const inventoryPath = '/api/v1/organizations/' + orgId + '/carrier-assets'
  const inventory = useQuery({
    queryKey: ['registry', inventoryPath], enabled: !!orgId && !!session?.permissions.includes('carriers.read') && (remote || !!assetKind || d.fields.some(f => f.reference === 'trunk')),
    queryFn: ({ signal }) => readDirectory<{ id:number; code: string; name: string; kind: string; archived_at: string | null }>(inventoryPath, signal),
  })
  const numbersPath = '/api/v1/organizations/' + orgId + '/inbound/destinations'
  const inboundNumbers = useQuery({
    queryKey:['registry',numbersPath], enabled:!!orgId && remote && !!session?.permissions.includes('inbound.read'),
    queryFn:({signal})=>readDirectory<{id:number;name:string;kind:string;status:string}>(numbersPath,signal),
  })
  const transfersPath = '/api/v1/organizations/' + orgId + '/configuration/transfer-destinations'
  const transfers = useQuery({
    queryKey:['register',transfersPath,'all'], enabled:!!orgId && remote && !!session?.permissions.includes('routing.read'),
    queryFn:({signal})=>readDirectory<Row>(transfersPath,signal),
  })
  const answerTargets = [
    {value:'',label:'Synthetic reference'},
    ...(inventory.data??[]).filter(row=>row.kind==='endpoint'&&!row.archived_at).map(row=>({value:'extension:'+row.id,label:'Extension · '+row.name})),
    ...(inboundNumbers.data??[]).filter(row=>row.kind==='did'&&row.status==='approved').map(row=>({value:'number:'+row.id,label:'Number · '+row.name})),
    ...(transfers.data??[]).map(row=>({value:'transfer:'+row.id,label:'Transfer destination · '+row.name})),
  ]
  const assets = (inventory.data ?? []).filter(a => a.kind === assetKind && !a.archived_at)
  const campaignsPath = '/api/v1/organizations/' + orgId + '/campaigns'
  const membersPath = '/api/v1/organizations/' + orgId + '/memberships'
  const members = useQuery({queryKey:['directory',membersPath],enabled:!!orgId && kind === 'extension-profiles' && !!session?.permissions.includes('organizations.read'),
    queryFn:({signal})=>readDirectory<{id:number;name:string}>(membersPath,signal)})
  const campaigns = useQuery({
    queryKey: ['registry', campaignsPath], enabled: !!orgId && !!session?.permissions.includes('campaigns.read')
      && d.fields.some(f => f.reference === 'campaign' || f.key === 'campaign_ids'),
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string; parent_id?: number | null; archived_at: string | null }>(campaignsPath, signal),
  })
  const summaryColumns = kind === 'sip-profiles' ? ['asset_code','group_id','driver','peer','status','channel_limit','used_channels']
    : kind === 'load-balancing' ? ['asset_code','group_id','major','driver','status','channel_limit','used_channels','reserve'] : compactColumns[kind]
  const role = organizations.find((o) => o.id === orgId)?.role
  const writable =
    session?.permissions.includes(d.domain + '.manage') && (role === 'owner' || role === 'manager')
  const defaults = kind === 'global-defaults'
  const inbox = kind === 'voicemail'
  const collection = useQuery({
    queryKey: ['register', base, 'all'],
    enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<Row>(base, signal),
  })
  const rows = collection.data ?? []
  const registerRows = selectedCampaign
    ? rows.filter(row => {
      const served = [row.fields.campaign_id, ...(Array.isArray(row.fields.campaign_ids) ? row.fields.campaign_ids : [])].filter(id => id != null).map(String)
      return selectedCampaign === 'global' ? served.length === 0 : served.includes(selectedCampaign)
    })
    : rows
  function dispositionCampaignOptions() {
    const linked = new Set(rows.flatMap(row => row.fields.campaign_id == null ? [] : [String(row.fields.campaign_id)]))
    const names = new Map([...linked].map(id => [id, 'Campaign #' + id]))
    for (const campaign of campaigns.data ?? []) {
      const id = String(campaign.id)
      if (!campaign.archived_at || linked.has(id)) names.set(id, campaign.name)
    }
    for (const row of rows) for (const id of Array.isArray(row.fields.campaign_ids) ? row.fields.campaign_ids : []) if (!names.has(String(id))) names.set(String(id), 'Campaign #' + id)
    // Each campaign is followed by its user groups.
    const all = (campaigns.data ?? []).filter(campaign => names.has(String(campaign.id)))
    const top = all.filter(campaign => !campaign.parent_id || !all.some(parent => parent.id === campaign.parent_id))
    const ordered = [
      ...top.sort((a, b) => a.name.localeCompare(b.name)).flatMap(campaign => [
        { value: String(campaign.id), label: campaign.name },
        ...all.filter(child => child.parent_id === campaign.id).map(child => ({ value: String(child.id), label: '\u2003' + child.name })),
      ]),
      ...[...names].filter(([id]) => !all.some(campaign => String(campaign.id) === id)).map(([value, label]) => ({ value, label })),
    ]
    return [
      { value: '', label: 'All campaigns' },
      { value: 'global', label: 'Every campaign (shared)' },
      ...ordered,
    ]
  }
  const editingId = params.get('edit')
  const cidPath = '/api/v1/organizations/' + orgId + '/configuration/cid-apis'
  const cidMappings = useQuery({
    queryKey:['register',cidPath,'all'], enabled:!!orgId && kind === 'caller-id-sources',
    queryFn:({signal})=>readDirectory<Row>(cidPath,signal),
  })
  const editingRow = editingId ? collection.data?.find(record => String(record.id) === editingId) : undefined
  const duplicateSource = collection.data?.find(record=>String(record.id)===params.get('duplicate'))
  const editor: Editor | null = !writable ? null : archive ?? (params.has('new') ? {mode:'create',copy:duplicateSource} :
    editingRow ? {mode:'edit', row:editingRow} : null)
  const uploading = kind === 'audio-library' && editor?.mode === 'create' && params.has('upload')
  function setEditor(next: Editor | null) {
    if (next?.mode === 'archive') { setArchive(next); return }
    setArchive(null)
    const updated = new URLSearchParams(params)
    for (const key of ['new','edit','version','duplicate','upload']) updated.delete(key)
    if (next?.mode === 'create') {
      updated.set('new','1')
      if(next.upload)updated.set('upload','1')
      if(next.copy)updated.set('duplicate',String(next.copy.id))
    }
    if (next?.mode === 'edit') { updated.set('edit',String(next.row.id)); updated.set('version',String(next.row.version)) }
    setParams(updated, {replace: !next})
  }
  const mark = useMutation({
    mutationFn: (message: Row) =>
      apiRequest(base + '/' + message.id, {
        method: 'PATCH',
        body: JSON.stringify({
          expected_version: message.version,
          name: message.name,
          fields: {
            ...message.fields,
            state: message.fields.state === 'Heard' ? 'Unheard' : 'Heard',
          },
        }),
      }),
    onSuccess: async () => {
      await cache.invalidateQueries({ queryKey: ['register', base] })
      notify('Listening status updated')
    },
  })
  const transferState = useMutation({
    mutationFn: (item: OutboundRow) => apiRequest(base+'/'+item.id,{
      method:'PATCH',body:JSON.stringify({name:item.name,expected_version:item.version,
        fields:{...item.fields,active:(item.fields.active??'Yes')==='Yes'?'No':'Yes'}}),
    }),
    onSuccess: async () => {
      await cache.invalidateQueries({queryKey:['register',base]})
      notify('Transfer state saved')
    },
    onError: async error => {
      if (error instanceof ApiError && error.status===409) await cache.invalidateQueries({queryKey:['register',base]})
    },
  })
  const row = editor && editor.mode !== 'create' ? editor.row : undefined
  const initial = editor?.mode === 'create' ? editor.copy : row
  const savedFields = initial?.fields ?? {}
  const isRoutingPreview = kind === 'time-conditions'
  const outbound = outboundCatalog[kind]
  const opened = inbox ? collection.data?.find(item=>item.id===message) : undefined
  const vendor = kind === 'lead-vendors'
  const conference = kind === 'conferences'
  const editorSections = outbound?.panelGroups ? Object.fromEntries(Object.entries(outbound.panelGroups).map(([tab,panels])=>[tab,Object.values(panels).flat()]))
    : vendor ? {'Who they are':d.sections!.Contact!,Commercials:d.sections!.Commercials!} : d.sections
  const outboundRows:OutboundRow[] = outbound ? [
    ...((collection.data ?? []) as OutboundRow[]),
    ...(kind==='caller-id-sources' ? (cidMappings.data as OutboundRow[] | undefined ?? [])
      .map(mapping=>({...mapping,apiMapping:true})) : []),
  ] : []
  const fields: InputField[] = [
    {
      name: 'name',
      label: d.nameLabel ?? (inbox ? 'Subject' : 'Name'),
      placeholder:vendor?'Supplier name':conference?'Support huddle':undefined,
      initial: initial ? (row ? initial.name : initial.name+' (copy)').slice(0,100) : (defaults ? 'Lab defaults' : undefined),
    },
    ...d.fields.map((f): InputField => ({
      name: f.key,
      label: vendor&&f.key==='cost'?'Usual cost per lead':f.label,
      help: vendor&&f.key==='cost'?'Use up to two decimal places. Record the actual purchase cost on the lead list.':f.help,
      placeholder:vendor?{contact:'Primary contact',website:'https://',notes:'Terms or replacement policy'}[f.key as 'contact'|'website'|'notes']
        :conference&&f.key==='extension'?'e.g. 800':undefined,
      optional: f.optional,
      switch: f.control === 'switch',
      // Dispositions pick their campaigns and user groups in the one Campaigns list below.
      // The menu position is automatic and the keyboard shortcut is no longer used; the code follows the label until it is typed over.
      ...(kind==='disposition-codes'&&['campaign_id','position','shortcut'].includes(f.key)?{show:()=>false}:{}),
      ...(kind==='disposition-codes'&&f.key==='code'&&editor?.mode==='create'&&!editor.copy?{autoFill:{from:'name',make:dispositionCode}}:{}),
      visibleWhen: remote && f.key==='endpoint' ? {field:'answer_target',equals:''}
        : f.reference==='cid-api' ? {field:'strategy',equals:'CID API'}
        : kind==='transfer-destinations'&&f.key==='fixed_number'?{field:'caller_id',equals:'Fixed number'}
        : kind==='custom-fields'&&f.key==='choices'?{field:'type',equals:'Choice'}
        : undefined,
      show: kind==='time-conditions'&&f.key.endsWith('_destination') ? values=>values[f.key.replace('_destination','_type')]!=='None'
        : undefined,
      options: f.reference === 'member' ? [{value:'',label:'Unassigned'}, ...(members.data ?? []).map(m=>({value:String(m.id),label:m.name}))]
        : f.reference === 'cid-api' ? [{value:'',label:'No CID API'}, ...(cidMappings.data ?? []).map(m=>({value:String(m.id),label:m.name}))]
        : f.reference === 'campaign' ? [{ value: '', label: 'Every campaign' }, ...(campaigns.data ?? []).filter(c => !c.archived_at).map(c => ({value: String(c.id), label: c.name}))]
        : f.reference === 'trunk' ? [{ value: '', label: 'Use campaign default' }, ...(inventory.data ?? []).filter(a => a.kind === 'carrier' && !a.archived_at).map(a => ({value: a.code, label: a.name}))]
        : f.reference === 'remote-target' ? answerTargets
        : vendor && f.key==='status' ? [{value:'active',label:'Active'},{value:'inactive',label:'Inactive'}]
        : f.key === 'asset_code' && assetKind ? [{ value: '', label: 'Select inventory asset' }, ...assets.map(a => ({ value: a.code, label: a.name + ' · ' + a.code }))]
        : f.options && f.optional ? [{ value: '', label: 'Unspecified' }, ...f.options] : f.options,
      type: f.type === 'integer' ? 'number' : f.type === 'multiline' || f.type==='csv' ? f.type : 'text',
      initial: vendor&&f.key==='cost'?vendorCost(Number(savedFields.cost??0)):
        f.key==='rules'?JSON.stringify(savedFields.rules??legacyCondition(savedFields)):
        f.key==='schedule'?JSON.stringify(savedFields.schedule??legacyHours(savedFields)):
        f.key==='routing_conditions'?JSON.stringify(savedFields.routing_conditions??[]):
        f.key==='campaign_ids'&&kind==='disposition-codes'?JSON.stringify([...(savedFields.campaign_id?[savedFields.campaign_id]:[]),...(Array.isArray(savedFields.campaign_ids)?savedFields.campaign_ids:[])]):
        f.key==='campaign_id'&&kind==='disposition-codes'?'':
        f.key==='campaign_ids'?JSON.stringify(savedFields.campaign_ids??(kind!=='disposition-codes'&&savedFields.campaign_id?[savedFields.campaign_id]:[])):
        savedFields[f.key] != null ? String(savedFields[f.key]) : f.key==='columns' ? '4' : f.initial,
      render: f.key==='rules'&&orgId?control=><LeadConditions {...control} orgId={orgId}/>
        : f.key==='schedule'?control=><ScheduleRules {...control}/>
        : f.key==='routing_conditions'?control=><TrunkConditions {...control}/>
        : f.key==='campaign_ids'?control=><CampaignSelection {...control} campaigns={campaigns.data??[]}/>
        : kind==='agent-scripts'&&f.key==='wording'?control=><ScriptWording {...control}/>:undefined,
    })),
  ]
  const conferencePins = ['guest_pin','host_pin'] as const
  if (conference) {
    for (const pin of conferencePins) {
      const label = pin==='guest_pin'?'Guest PIN':'Host PIN'
      const clear = 'clear_'+pin
      const configured = row?.access?.[`${pin}_set`]
      fields.push({name:pin,label,type:'password',inputMode:'numeric',optional:true,
        placeholder:configured?'PIN already set':pin==='guest_pin'?'Optional guest PIN':'Optional host PIN',
        help:configured?'Enter 4 to 12 digits to replace the PIN.':'Use 4 to 12 digits to configure access.',
        show:values=>values[clear]!=='Yes'})
      if (configured) fields.push({name:clear,label:pin==='guest_pin'?'Remove guest PIN':'Remove host PIN',switch:true,initial:'No'})
    }
  }
  if (uploading) fields.push({name:'audio',label:'Synthetic WAV file',render:control=><UploadClip {...control}/>})
  const legacyFields = kind==='lead-filters' ? ['field','operator','value','campaign_id']
    : kind==='time-conditions' ? ['days','opens','closes'] : []
  // Dispositions: the menu position and keyboard shortcut are automatic, so they are not on the form at all.
  const visibleFields = fields.filter(field => !legacyFields.includes(field.name) && !(uploading && field.name === 'asset_ref')
    && !(kind === 'disposition-codes' && ['position', 'shortcut', 'campaign_id'].includes(field.name)))
  if ((compactColumns[kind] || defaults) && editorSections) {
    const order = Object.values(editorSections).flat()
    visibleFields.sort((a, b) => order.indexOf(a.name) - order.indexOf(b.name))
  }
  // Keep the stored reference visible while its directory loads or if the asset was archived.
  for (const field of fields) {
    if (field.options && field.initial && !field.options.some(option =>
      (typeof option === 'string' ? option : option.value) === field.initial)) {
      field.options = [...field.options, {value:field.initial, label:'Saved selection · ' + field.initial}]
    }
  }
  const rules = Object.fromEntries(
    d.fields.map((f) => {
      if (f.type === 'list') return [f.key, z.string().optional()]
      if (vendor && f.key==='cost') {
        return [f.key,z.string().trim().regex(/^\d+(\.\d{1,2})?$/,'Enter a cost with up to two decimal places.').refine(value=>Number(value)<=10000,'Enter a cost of 10,000 or less.')]
      }
      if (f.type === 'integer') {
        const integer = z.string().min(1).transform(Number).pipe(z.number().int().min(f.min!).max(f.max!))
        return [f.key, f.optional ? z.union([z.literal(''), integer]).optional() : integer]
      }
      let rule = z
        .string()
        .trim()
        .min(1)
        .max(f.max ?? 160)
      if (f.pattern) rule = rule.regex(new RegExp(f.pattern), 'Enter a valid ' + f.label.toLowerCase())
      if (f.format === 'email') rule = rule.email()
      return [f.key, f.optional ? z.union([z.literal(''), rule]).optional() : rule]
    }),
  )
  async function save(values: FormValues) {
    if (!editor) return
    const archive = editor.mode === 'archive'
    const access: Record<string,string|boolean> = {}
    if (conference && !archive) {
      for (const pin of conferencePins) {
        const clear = 'clear_'+pin
        if (values[clear]==='Yes') access[clear]=true
        else if (values[pin]) access[pin]=values[pin]
      }
    }
    const payload = archive
      ? { expected_version: row!.version }
      : {
          name: values.name?.trim(),
          fields: Object.fromEntries(
            d.fields
              .filter((f) => {
                if (remote && f.key==='endpoint' && values.answer_target) return false
                if (f.reference==='cid-api' && values.strategy!=='CID API') return false
                if (legacyFields.includes(f.key) || (kind==='custom-fields'&&f.key==='choices'&&values.type!=='Choice')) return false
                const field = fields.find(item => item.name === f.key)
                if (field?.show && !field.show(values)) return false
                return !f.optional || values[f.key]?.trim()
              })
              .map((f) => [f.key, vendor&&f.key==='cost'?Math.round(Number(values[f.key])*100):
                f.key === 'rules' ? normalizeConditions(values[f.key]!) :
                f.key === 'routing_conditions' ? normalizeTrunkConditions(values[f.key]!) :
                f.type === 'list' ? JSON.parse(values[f.key]!) :
                f.type === 'integer' ? Number(values[f.key]) : values[f.key]?.trim()]),
          ),
          ...(uploading ? { audio: values.audio } : {}),
          ...(Object.keys(access).length ? { access } : {}),
          ...(row ? { expected_version: row.version } : {}),
        }
    try {
      await apiRequest(base + (row ? '/' + row.id : ''), {
        method: archive ? 'DELETE' : row ? 'PATCH' : 'POST',
        body: JSON.stringify(payload),
      })
    } catch (error) {
      if (!(error instanceof ApiError)) throw error
      if (error.fields.record) throw new Error(error.fields.record)
      if (error.status === 409) {
        await cache.invalidateQueries({ queryKey: ['register', base] })
        throw new Error('This record changed. Close the form and reopen the latest revision.')
      }
      const fields = Object.fromEntries(
        Object.entries(error.fields).map(([key, value]) => [key.replace(/^(fields|access)\./, '').split('.')[0], value]),
      )
      throw new ApiError(error.status, error.message, error.requestId, fields)
    }
    await cache.invalidateQueries({ queryKey: ['register', base] })
    await cache.invalidateQueries({ queryKey: ['campaign-reference', base] })
    if (kind === 'extension-profiles') await cache.invalidateQueries({queryKey:['softphone',orgId]})
    if (kind === 'disposition-codes') await cache.invalidateQueries({queryKey:['softphone-dispositions',orgId]})
    if (conference) await cache.invalidateQueries({queryKey:['inbound',orgId,'number-targets']})
    notify(archive ? 'Record deleted' : 'Record saved')
  }
  const canCreate = !defaults || (collection.isSuccess && collection.data.length === 0)
  if (writable && editingId && collection.isPending) return <Skeleton />
  if (writable && editingId && collection.isError) return <ErrorState message={collection.error.message} retry={() => void collection.refetch()} />
  if (writable && editingId && (!editingRow || String(editingRow.version) !== params.get('version'))) return <section>
    <PageHeader title="Record changed"><Button onClick={() => setEditor(null)}>Return to register</Button></PageHeader>
    <p>Open the latest revision from the register.</p></section>
  if (editor?.mode==='create' && params.has('duplicate') && collection.isPending) return <Skeleton/>
  if (editor && editor.mode !== 'archive') return <ActionForm key={kind + ':' + (initial?.id ?? (uploading?'upload':'new'))}
    editor grouped={vendor} sections={editorSections} panelGroups={outbound?.panelGroups} description={outbound?.editorDescription}
    title={uploading ? 'Upload audio' : (row ? 'Edit ' : initial ? 'Duplicate ' : 'New ') + (outbound?.heading??d.item)} fields={visibleFields}
    submitLabel={uploading ? 'Upload audio' : outbound?(row?'Save changes':outbound.submit):'Save'}
    schema={z.object({name: z.string().trim().min(1,'Enter a name.').max(100), ...rules,
      ...(conference ? Object.fromEntries(conferencePins.map(pin=>[pin,z.string().optional()])) : {}),
      ...(uploading ? {audio:z.string().min(1,'Choose a PCM WAV file.')} : {})})}
    onClose={() => setEditor(null)} onSave={save} />
  return (
    <div className={(outbound||inbox||compactColumns[kind]?'outbound-register':'page-stack')+(kind==='dialplan-entries'?' dp-compact':'')}>
      <PageHeader title={defaults ? 'Global Settings' : d.title} description={outbound?.description(outboundRows)??d.description}>
        {kind === 'cid-apis' && <Link className="btn btn-secondary" to={prefix+'/caller-id-sources'}>Caller ID sources</Link>}
        <Button disabled={collection.isFetching} onClick={() => {void collection.refetch();if(kind==='caller-id-sources')void cidMappings.refetch()}}>{collection.isFetching ? 'Refreshing…' : 'Refresh'}</Button>
        {kind==='transfer-destinations'&&session?.permissions.includes('carriers.read')&&<Link className="btn btn-secondary" to={prefix+'/sip-profiles'}>SIP profile</Link>}
        {kind==='caller-id-sources'&&writable&&<Link className="btn btn-secondary" to={prefix+'/cid-apis?new=1'}>New CID API</Link>}
        {assetKind && <Link className="btn btn-secondary" to={prefix + (assetKind === 'server' ? '/servers' : assetKind === 'endpoint' ? '/phones' : '/carriers')}>
          {inventoryLabel} inventory
        </Link>}
        {writable && canCreate && (
          kind === 'audio-library' ? <>
            <Button onClick={() => setEditor({mode:'create'})}>New audio reference</Button>
            <Button variant="primary" onClick={() => setEditor({mode:'create',upload:true})}>Upload audio</Button>
          </> : <Button variant="primary" onClick={() => setEditor({ mode: 'create' })}>New {d.item}</Button>
        )}
      </PageHeader>
      {assetKind && inventory.isError && <ErrorState message={inventory.error.message} retry={() => void inventory.refetch()} />}
      {assetKind && inventory.isSuccess && assets.length === 0 && <p>Add an inventory record before creating a profile.</p>}
      {defaults || inbox ? (
        collection.isPending ? (
          <Skeleton />
        ) : collection.isError ? (
          <ErrorState message={collection.error.message} retry={() => void collection.refetch()} />
        ) : defaults ? (
          <section className="panel p-4">
            <h2>Call and audio defaults</h2>
            {collection.data[0] ? (
              <>
                <div className="settings-defaults">
                  {Object.entries(d.sections??{}).map(([heading, keys]) => <section key={heading}>
                    <h3>{heading}</h3><dl>
                      {d.fields.filter(field=>keys.includes(field.key)).map(field=>
                        <div key={field.key}><dt>{field.label}</dt><dd>{String(collection.data[0]!.fields[field.key]??'—')}</dd></div>)}
                    </dl>
                  </section>)}
                </div>
                {writable && (
                  <Button onClick={() => setEditor({ mode: 'edit', row: collection.data[0]! })}>
                    Edit defaults
                  </Button>
                )}
              </>
            ) : (
              <EmptyState title="No defaults configured" />
            )}
          </section>
        ) : (
          <>
            <RegisterSummary metrics={[{label:'Messages',value:collection.data.length},
              {label:'Unheard',value:collection.data.filter(item=>item.fields.state==='Unheard').length}]}/>
            {mark.isError && <ErrorState message={mark.error.message} />}
            <DataTable
              title="Messages"
              className="outbound-table" actionLabel={item=>item.name}
              searchPlaceholder="Search subject or mailbox"
              searchValue={item=>[item.name,item.fields.extension].join(' ')}
              register={{recordName:'message',emptyDescription:'Saved rehearsal messages appear here when a synthetic message is added.'}}
              filter={{label:'Listening status',segmented:true,options:['Unheard','Heard'].map(value=>({value,label:value})),match:(item,value)=>item.fields.state===value}}
              rows={collection.data}
              rowId={(r) => r.id}
              empty="No voicemail messages"
              columns={[
                {id:'name',label:'Subject',value:item=>item.name,render:item=><Button variant="quiet" onClick={()=>setMessage(item.id)}>{item.name}</Button>},
                {id:'extension',label:'Mailbox',value:item=>String(item.fields.extension??'—')},
                {id:'state',label:'Listening status',value:item=>String(item.fields.state??'Unheard'),render:item=><Status tone={item.fields.state==='Unheard'?'warn':'neutral'}>{String(item.fields.state??'Unheard')}</Status>},
              ]}
              actions={
                writable
                  ? (r) => (
                      <>
                        <Button disabled={mark.isPending} onClick={() => mark.mutate(r)}>
                          Mark {r.fields.state === 'Heard' ? 'unheard' : 'heard'}
                        </Button>
                        <Button onClick={() => setEditor({ mode: 'archive', row: r })}>Delete</Button>
                      </>
                    )
                  : undefined
              }
            />
            {opened&&<Modal title={opened.name} onClose={()=>setMessage(null)}>
              <p>Mailbox {String(opened.fields.extension)} · {String(opened.fields.state)}</p>
              <section className="panel p-3"><h3>Synthetic transcript</h3><p className="whitespace-pre-wrap break-words">{String(opened.fields.transcript??'')}</p></section>
              {writable&&<Button onClick={()=>mark.mutate(opened)} disabled={mark.isPending}>Mark {opened.fields.state==='Heard'?'unheard':'heard'}</Button>}
              <Button onClick={()=>setMessage(null)}>Close message</Button>
            </Modal>}
          </>
        )
      ) : outbound ? (
        collection.isPending || (kind==='caller-id-sources'&&cidMappings.isPending) ? <Skeleton/> :
        collection.isError ? <ErrorState message={collection.error.message} retry={()=>void collection.refetch()}/> :
        kind==='caller-id-sources'&&cidMappings.isError ? <ErrorState message={cidMappings.error.message} retry={()=>void cidMappings.refetch()}/> : <>
          <RegisterSummary metrics={outbound.metrics(outboundRows)}/>
          {transferState.isError&&<ErrorState message={transferState.error.message}/>}
          <DataTable<OutboundRow> title={d.title} className="outbound-table" rows={outboundRows}
            register={{recordName:d.item,emptyDescription:outbound.emptyDescription,emptyAction:writable&&
              <Button variant="primary" onClick={()=>setEditor({mode:'create'})}>Add {d.item==='CID API'?'a CID API':'the first '+d.item}</Button>}}
            rowId={item=>(item.apiMapping?'api:':'row:')+item.id} actionLabel={item=>item.name}
            columns={outbound.columns.map(column=>{
              if(remote&&column.id==='campaign_id')return {...column,value:row=>campaigns.data?.find(c=>c.id===row.fields.campaign_id)?.name??(row.fields.campaign_id?'Campaign #'+row.fields.campaign_id:'No campaign')}
              if(remote&&column.id==='endpoint')return {...column,value:row=>row.fields.answer_target?answerTargets.find(target=>target.value===row.fields.answer_target)?.label??'Unavailable selection':row.fields.endpoint??'—'}
              if(kind==='transfer-destinations'&&column.id==='active'&&writable)return {...column,render:(item:OutboundRow)=><Button
                className="outbound-state-button" aria-label={'Transfer state for '+item.name+': '+column.value(item)} disabled={transferState.isPending}
                onClick={()=>transferState.mutate(item)}>{column.render?.(item)}</Button>}
              return column
            })}
            searchPlaceholder={registerViews[kind]?.search??'Search '+d.title.toLowerCase()} searchValue={outbound.search}
            initialSort={{id:kind==='transfer-destinations'?'priority':'name',direction:'asc'}}
            filter={kind==='caller-id-sources'?{label:'Type',allLabel:'All types',segmented:true,
              options:['Random','By state','By area code','CID API'].map(value=>({value,label:value})),
              match:(item,selected)=>(item.apiMapping?'CID API':item.fields.strategy??'Random')===selected}:registerFilter(kind)}
            empty={'No '+d.title.toLowerCase()+' yet'} pageSize={25}
            actions={writable||kind==='cid-apis'||kind==='caller-id-sources'?item=><>
              {(item.apiMapping||kind==='cid-apis')&&<Button onClick={()=>setSample(item as Row)}>Test mapping</Button>}
              {writable&&(item.apiMapping?<Link className="btn btn-quiet" to={prefix+'/cid-apis?edit='+item.id+'&version='+(item as Row).version}>Edit</Link>:<>
                <Button onClick={()=>setEditor({mode:'edit',row:item as Row})}>Edit</Button>
                {kind==='transfer-destinations'&&<Button onClick={()=>setEditor({mode:'create',copy:item as Row})}>Duplicate</Button>}
                <Button onClick={()=>setEditor({mode:'archive',row:item as Row})}>Delete</Button>
              </>)}
            </>:undefined}/>
        </>
      ) : (
        collection.isPending ? <Skeleton /> : collection.isError ? <ErrorState message={collection.error.message} retry={() => void collection.refetch()} /> : <>
        {kind === 'disposition-codes' && orgId && canViewDispositionActivity(session)
          ? <DispositionMetrics org={orgId} campaign={selectedCampaign} metrics={configurationMetrics(kind, registerRows, registerRows.length)} />
          : <RegisterSummary metrics={configurationMetrics(kind, registerRows, registerRows.length)} />}
        <DataTable<Row>
          title={d.title}
          className={compactColumns[kind] ? 'outbound-table' : undefined}
          register={compactColumns[kind] ? {recordName:d.item,emptyDescription:d.description} : undefined}
          actionLabel={r=>r.name}
          rows={registerRows} rowId={r => r.id} pageSize={25}
          toolbarSelect={kind === 'disposition-codes' ? {
            label: 'Filter by campaign', value: selectedCampaign, items: dispositionCampaignOptions(),
            onChange: value => setCampaignFilter({ orgId, value }),
          } : undefined}
          empty={'No ' + d.title.toLowerCase() + ' yet'}
          searchPlaceholder={registerViews[kind]?.search ?? 'Search ' + d.title.toLowerCase()}
          searchValue={compactColumns[kind] ? r => [r.name, ...Object.values(r.fields).filter(value => !Array.isArray(value))].join(' ') : undefined}
          initialSort={['disposition-codes','pause-codes','custom-fields'].includes(kind)
            ? {id:'position',direction:'asc'} : undefined}
          filter={registerFilter(kind) ?? (() => {
            const field = d.fields.find(f => f.key === 'status') ?? d.fields.find(f => f.options && !f.control)
            return field?.options ? {label: 'All ' + field.label.toLowerCase(), options: field.options.map(v => ({value:v,label:v})),
              match: (r: Row, v: string) => r.fields[field.key] === v} : undefined
          })()}
          columns={[
            { id: 'name', label: d.nameLabel ?? 'Name', value: (r) => r.name },
            ...(canListen ? [{ id: 'listen', label: 'Listen', value: (r: Row) => r.name,
              render: (r: Row) => <HoldMusicPlay orgId={orgId!} classId={r.id} name={r.name} clips={String(r.fields.clips ?? '')} /> }] : []),
            ...d.fields.filter(f => summaryColumns ? summaryColumns.includes(f.key) : !f.control && !f.reference && !(d.sections && f.optional && !['status','description','shortcut'].includes(f.key))).map((f) => ({
              id: f.key,
              label: f.label,
              value: (r: Row) => {
                if (f.key === 'schedule') return (Array.isArray(r.fields.schedule) ? r.fields.schedule : legacyHours(r.fields)).length + ' rules'
                if (f.key === 'rules') return (Array.isArray(r.fields.rules) ? r.fields.rules : legacyCondition(r.fields)).length + ' conditions'
                if (f.key === 'campaign_ids' && kind === 'disposition-codes') return [...(r.fields.campaign_id ? [r.fields.campaign_id] : []), ...(Array.isArray(r.fields.campaign_ids) ? r.fields.campaign_ids : [])].map(id => campaigns.data?.find(c => c.id === id)?.name ?? 'Campaign #' + id).join(', ') || '—'
                if (f.key === 'campaign_ids') return Array.isArray(r.fields.campaign_ids) ? r.fields.campaign_ids.length : (r.fields.campaign_id ? 1 : 0)
                if (f.key === 'campaign_id') return campaigns.data?.find(c=>c.id===r.fields.campaign_id)?.name ?? (r.fields.campaign_id?'Campaign #'+r.fields.campaign_id:'All campaigns')
                const value = r.fields[f.key] ?? f.initial ?? (f.key === 'used_channels' ? 'Unknown' : '—')
                return typeof value === 'number' ? value : String(value)
              },
            })),
            ...(kind === 'load-balancing' ? [{ id: 'headroom', label: 'Available in scenario', value: (r: Row) =>
              r.fields.status !== 'ready' ? 0 : r.fields.used_channels == null ? 'Unknown'
              : Math.max(0, Number(r.fields.channel_limit) - Number(r.fields.used_channels) - Number(r.fields.reserve)) }] : []),
            { id: 'revision', label: 'Revision', value: (r) => r.version },
          ]}
          actions={
            writable || hasMedia || kind === 'cid-apis' || isRoutingPreview
              ? (r) => (
                  <>
                    {kind === 'cid-apis' && <Button onClick={()=>setSample(r)}>Test mapping</Button>}
                    {isRoutingPreview && <Button onClick={()=>setRoutingPreview(r)}>Run preview</Button>}
                    {hasMedia && (
                      <Button onClick={() => setMedia(r)}>
                        {kind === 'soundboards' ? 'Open soundboard' : 'Audio clip'}
                      </Button>
                    )}
                    {writable && (
                      <>
                        <Button onClick={() => setEditor({ mode: 'edit', row: r })}>Edit</Button>
                        <Button onClick={() => setEditor({ mode: 'archive', row: r })}>Delete</Button>
                      </>
                    )}
                  </>
                )
              : undefined
          }
        /></>
      )}
      {kind === 'dialplan-entries' && orgId && session?.permissions.includes('carriers.read') && <TelephonyPreview key={orgId} orgId={orgId} />}
      {sample && <CidResponsePreview fields={sample.fields as OutboundRow['fields']} close={()=>setSample(null)} />}
      {routingPreview && <RoutingSettingPreview name={routingPreview.name} fields={routingPreview.fields}
        schedule={kind==='time-conditions'} close={()=>setRoutingPreview(null)} />}
      {media && orgId && (
        <LocalMedia
          orgId={orgId}
          row={{...media, fields: {columns: Number(media.fields.columns), layout: String(media.fields.layout ?? 'Fixed')}}}
          kind={kind}
          writable={!!writable}
          close={() => setMedia(null)}
        />
      )}
      {editor?.mode === 'archive' && (
        <ActionForm
          title={'Delete ' + row!.name + '? It is removed from the lists and can no longer be used. Calls already saved keep their record.'} fields={[]} schema={z.object({})} submitLabel="Delete"
          onClose={() => setEditor(null)}
          onSave={save}
        />
      )}
    </div>
  )
}

const icons = {
  agents: Headset,
  inbound: Phone,
  leads: ListFilter,
  campaigns: BookOpen,
  routing: SlidersHorizontal,
  carriers: Cable,
  compliance: Shield,
  recordings: Mic,
  callbacks: ListTree,
}
export function CallDefaults() {
  return <Catalog kind="global-defaults" definition={definitions['global-defaults']} />
}
function DispositionsPage() {
  const [params] = useSearchParams()
  const { orgId, session } = useWorkspace()
  if (params.get('view') === 'activity' && orgId) {
    return canViewDispositionActivity(session) ? <DispositionActivityPage key={orgId} org={orgId} />
      : <ErrorState message="You need call reporting access to view saved dispositions." />
  }
  return <Catalog kind="disposition-codes" definition={definitions['disposition-codes']} />
}
function LeadFiltersPage() {
  return <><Catalog kind="lead-filters" definition={definitions['lead-filters']} /><FilterLeads /></>
}
export const catalogPages: WorkspacePage[] = Object.entries(definitions)
  .filter(([kind]) => kind !== 'global-defaults' && kind !== 'blacklist')
  .map(([kind, definition]) => ({
    path: '/' + kind,
    title: definition.title,
    group: definition.group,
    icon: kind === 'time-conditions' ? Clock : (icons[definition.domain as keyof typeof icons] ?? Users),
    authenticated: true,
    requiresOrg: true,
    permission: definition.domain + '.read',
    Component: kind === 'disposition-codes' ? DispositionsPage : kind === 'lead-filters' ? LeadFiltersPage : () => <Catalog kind={kind} definition={definition} />,
  }))
