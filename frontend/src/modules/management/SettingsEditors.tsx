import { useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { Button, ErrorState, Field, Modal } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import {
  leadOperators, openingHours, renderScript, scriptSample,
  type HoursRule, type LeadCondition, type SettingsFields,
} from './settings-model'

type Control = { id: string; value: string; setValue: (value: string) => void }
export function settingList<T>(value: string): T[] {
  return value ? JSON.parse(value) : []
}

export async function readWav(file: File) {
  if (!file.size || file.size > 262144) throw new Error('Choose a PCM WAV file up to 256 KiB.')
  const header = new TextDecoder().decode(await file.slice(0, 12).arrayBuffer())
  if (!header.startsWith('RIFF') || header.slice(8) !== 'WAVE') throw new Error('Choose a PCM WAV file.')
  return new Promise<string>((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '')
    reader.onerror = () => reject(new Error('The clip could not be read.'))
    reader.readAsDataURL(file)
  })
}

export function UploadClip({ id, value, setValue }: Control) {
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)
  return <div className="grid gap-1">
    <label htmlFor={id}>Synthetic WAV file</label>
    <input id={id} type="file" disabled={loading} accept=".wav,audio/wav" onChange={async event => {
      const input = event.currentTarget
      const file = input.files?.[0]
      setValue('')
      setError('')
      if (!file) return
      setLoading(true)
      try { setValue(await readWav(file)) } catch (error) {
        input.value = ''
        setError(error instanceof Error ? error.message : 'The clip could not be read.')
      } finally { setLoading(false) }
    }}/>
    <small>{loading ? 'Reading file…' : value ? 'Clip ready to upload' : 'Mono or stereo PCM WAV · up to 256 KiB'}</small>
    {error && <small role="alert">{error}</small>}
  </div>
}

export function CampaignSelection({ id, value, setValue, campaigns }: Control & {
  campaigns: { id: number; name: string; parent_id?: number | null; archived_at: string | null }[]
}) {
  const ids = settingList<number>(value)
  const active = campaigns.filter(item => !item.archived_at)
  const unavailable = ids.filter(id => !active.some(item => item.id === id))
  // A campaign is followed by its user groups, so two groups with the same name (Validators) are told apart by the campaign above them.
  const top = active.filter(item => !item.parent_id || !active.some(parent => parent.id === item.parent_id))
  const ordered = [
    ...top.flatMap(item => [{ ...item, group: false }, ...active.filter(child => child.parent_id === item.id).map(child => ({ ...child, group: true }))]),
    ...unavailable.map(id => ({ id, name: 'Unavailable campaign #' + id, parent_id: null, archived_at: null, group: false })),
  ]
  const hasGroups = (campaign: { id: number }) => active.some(child => child.parent_id === campaign.id)
  const toggle = (campaign: number, on: boolean) => setValue(JSON.stringify(on ? [...ids, campaign] : ids.filter(id => id !== campaign)))
  const [open, setOpen] = useState(false)
  const names = ids.map(chosen => ordered.find(item => item.id === chosen)?.name ?? 'Campaign #' + chosen)
  const summary = !ids.length ? 'Every campaign and user group' : names.length > 2 ? names.slice(0, 2).join(', ') + ' +' + (names.length - 2) : names.join(', ')
  return <div className="grid gap-1" style={{ position: 'relative' }}>
    <label htmlFor={id}>Campaigns</label>
    <button type="button" id={id} className="select-like" aria-haspopup="listbox" aria-expanded={open} onClick={() => setOpen(!open)}
      style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8, textAlign: 'left', width: '100%', minHeight: 40, padding: '0 12px', borderRadius: 12, border: '1px solid var(--border, #d6dde3)', background: 'var(--surface, #fff)' }}>
      <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{summary}</span>
      <span aria-hidden="true">{open ? '\u25B4' : '\u25BE'}</span>
    </button>
    {open && <div role="listbox" aria-multiselectable="true" className="grid gap-1" style={{ maxHeight: 240, overflowY: 'auto', padding: 8, borderRadius: 12, border: '1px solid var(--border, #d6dde3)', background: 'var(--surface, #fff)' }}>
      {ordered.map(campaign =>
        <label className={'settings-checkbox' + (campaign.group ? ' is-group' : '')} key={campaign.id} style={campaign.group ? { paddingLeft: 22 } : undefined}>
          <input type="checkbox" checked={ids.includes(campaign.id)} onChange={event => toggle(campaign.id, event.target.checked)}/>
          {campaign.group ? campaign.name : <b>{campaign.name}</b>}{!campaign.group && hasGroups(campaign) && <small> (whole campaign)</small>}
        </label>)}
    </div>}
    <small>{ids.length ? ids.length + ' selected. A whole campaign covers all of its user groups; a user group covers that group only.' : 'Nothing selected: shared by every campaign and user group.'}</small>
  </div>
}

const standardLeadFields = [
  ['subject_ref', 'Lead reference'], ['first_name', 'First name'], ['last_name', 'Last name'], ['company', 'Company'],
  ['phone_number', 'Phone number'], ['alt_phone', 'Alternate phone'], ['email', 'Email address'], ['status', 'Lead status'],
  ['city', 'City'], ['state', 'State'], ['postal_code', 'Postal code'], ['country_code', 'Country code'],
]
export function normalizeConditions(value: string) {
  return settingList<LeadCondition>(value).map(rule => ({
    ...rule, field: rule.field.trim(), values: rule.values.map(item => item.trim()).filter(Boolean),
  }))
}

export function LeadConditions({ id, value, setValue, orgId }: Control & { orgId: number }) {
  const [listId, setListId] = useState('')
  const conditions = settingList<LeadCondition>(value)
  const [preview, setPreview] = useState<{ list_id: number; rules: LeadCondition[] } | null>(null)
  const path = '/api/v1/organizations/' + orgId
  const lists = useQuery({
    queryKey: ['filter-preview-lists', orgId],
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string; fields: string[] }>(path + '/lead-lists', signal),
  })
  const result = useQuery({
    queryKey: ['lead-filter-preview', orgId, preview],
    enabled: !!preview, gcTime: 0, staleTime: Infinity, retry: false,
    queryFn: ({ signal }) => apiRequest<{list_id: number; matched: number}>(path + '/lead-filters/preview',
      { signal, method: 'POST', body: JSON.stringify(preview) }),
  })
  const choices = new Map(standardLeadFields.map(([key, label]) => [key!, label!]))
  for (const list of lists.data ?? []) for (const field of list.fields) if (!choices.has(field)) choices.set(field, field)
  function change(next: LeadCondition[]) {
    setPreview(null)
    setValue(JSON.stringify(next))
  }
  return <fieldset id={id} tabIndex={-1} className="grid gap-3">
    <legend>Conditions</legend>
    <p className="text-muted">A lead must match every condition.</p>
    <datalist id={id + '-lead-fields'}>{Array.from(choices, ([key, label]) =>
      <option key={key} value={key} label={label}/>)}</datalist>
    {conditions.map((condition, index) => {
      const patch = (changes: Partial<LeadCondition>) => change(conditions.map((item, n) => n === index ? {...item, ...changes} : item))
      return <div key={index} className="settings-rule">
        <Field label={'Field ' + (index + 1)}>
          <input list={id + '-lead-fields'} value={condition.field} maxLength={64} onChange={event => patch({field:event.target.value})}/>
        </Field>
        <Field label={'Comparison ' + (index + 1)}>
          <select value={condition.operator} onChange={event => patch({operator:event.target.value as LeadCondition['operator']})}>
            {leadOperators.map(operator => <option key={operator}>{operator}</option>)}
          </select>
        </Field>
        <Field label={'Values ' + (index + 1)}>
          <textarea rows={2} placeholder="One value per line" value={condition.values.join('\n')}
            onChange={event => patch({values:event.target.value.split('\n')})}/>
        </Field>
        <Button aria-label={'Remove condition ' + (index + 1)} onClick={() => change(conditions.filter((_, n) => n !== index))}>
          <Trash2 size={14}/>
        </Button>
      </div>
    })}
    <div className="flex flex-wrap gap-2">
      <Button disabled={conditions.length >= 12}
        onClick={() => change([...conditions, {field:'', operator:'is exactly', values:['']}])}><Plus size={14}/> Add condition</Button>
    </div>
    <div className="settings-preview-tools">
      <Field label="Lead list for preview"><select value={listId} disabled={!lists.data?.length} onChange={event => {
        setListId(event.target.value)
        setPreview(null)
      }}>
        <option value="">{lists.isPending ? 'Loading lists…' : lists.data?.length ? 'Choose a lead list' : 'No lead lists'}</option>
        {lists.data?.map(list => <option key={list.id} value={list.id}>{list.name}</option>)}
      </select></Field>
      <Button disabled={!listId || !conditions.length || result.isFetching} onClick={() => {
        const request = { list_id: Number(listId), rules: normalizeConditions(value) }
        if (preview) void result.refetch()
        else setPreview(request)
      }}>{result.isFetching ? 'Counting…' : 'Count matching leads'}</Button>
    </div>
    {lists.isError && <ErrorState message={lists.error.message} retry={() => void lists.refetch()}/>}
    {result.isError && <ErrorState message={(result.error instanceof ApiError ? Object.values(result.error.fields)[0] : undefined) ?? result.error.message}/>}
    {preview && result.data && <output aria-live="polite">
      {result.data.data.matched.toLocaleString()} matching {result.data.data.matched === 1 ? 'lead' : 'leads'}
    </output>}
  </fieldset>
}

const week = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const newRule = (kind: HoursRule['kind']): HoursRule => ({
  kind, ...(kind === 'Weekly' ? {days: [1, 2, 3, 4, 5]} : {date:''}),
  ...(kind === 'Holiday' ? {} : {opens:'09:00', closes:'17:00'}),
})
export function ScheduleRules({ id, value, setValue }: Control) {
  const rules = settingList<HoursRule>(value)
  const change = (next: HoursRule[]) => setValue(JSON.stringify(next))
  function move(index: number, destination: number) {
    const next = [...rules]
    next.splice(destination, 0, ...next.splice(index, 1))
    change(next)
  }
  return <fieldset id={id} tabIndex={-1} className="grid gap-3">
    <legend>Schedule rules</legend>
    <p className="text-muted">Holidays close for the whole day. Custom dates override weekly hours.</p>
    {rules.map((rule, index) => {
      const patch = (next: HoursRule) => change(rules.map((item, n) => n === index ? next : item))
      return <div className="settings-hours-rule" key={index}>
        <div className="settings-preview-tools">
          <Field label={'Rule type ' + (index + 1)}><select value={rule.kind}
            onChange={event => patch(newRule(event.target.value as HoursRule['kind']))}>
            <option>Weekly</option><option>Holiday</option><option>Custom</option>
          </select></Field>
          {rule.kind !== 'Weekly' && <Field label={'Date ' + (index + 1)}>
            <input type="date" value={rule.date} onChange={event => patch({...rule, date:event.target.value})}/>
          </Field>}
          {rule.kind !== 'Holiday' && <>
            <Field label={'Opens ' + (index + 1)}><input type="time" value={rule.opens} onChange={event => patch({...rule, opens:event.target.value})}/></Field>
            <Field label={'Closes ' + (index + 1)}><input type="time" value={rule.closes} onChange={event => patch({...rule, closes:event.target.value})}/></Field>
          </>}
          <div className="flex gap-1">
            <Button aria-label={'Move rule ' + (index + 1) + ' earlier'} disabled={index === 0} onClick={() => move(index, index - 1)}><ArrowUp size={14}/></Button>
            <Button aria-label={'Move rule ' + (index + 1) + ' later'} disabled={index === rules.length - 1} onClick={() => move(index, index + 1)}><ArrowDown size={14}/></Button>
            <Button aria-label={'Remove rule ' + (index + 1)} onClick={() => change(rules.filter((_, n) => n !== index))}><Trash2 size={14}/></Button>
          </div>
        </div>
        {rule.kind === 'Weekly' && <div className="flex flex-wrap gap-2">
          {week.map((day, n) => <label className="settings-checkbox" key={day}>
            <input type="checkbox" checked={rule.days?.includes(n + 1)} onChange={event => {
              const days = rule.days ?? []
              patch({...rule, days:event.target.checked ? [...days,n + 1] : days.filter(item => item !== n + 1)})
            }}/>{day}
          </label>)}
        </div>}
      </div>
    })}
    <div><Button disabled={rules.length >= 24} onClick={() => change([...rules, newRule('Weekly')])}><Plus size={14}/> Add rule</Button></div>
  </fieldset>
}

export function ScriptWording({ id, value, setValue }: Control) {
  const ref = useRef<HTMLTextAreaElement>(null)
  const [show, setShow] = useState(false)
  return <div className="grid gap-2">
    <label htmlFor={id}>Script wording *</label>
    <textarea id={id} ref={ref} rows={7} maxLength={1500} value={value} onChange={event => setValue(event.target.value)}/>
    <div className="flex flex-wrap gap-1" aria-label="Insert a script variable">
      {Object.keys(scriptSample).map(name => <Button key={name} onClick={() => {
        const input = ref.current
        const start = input?.selectionStart ?? value.length
        const token = '{' + name + '}'
        const next = value.slice(0, start) + token + value.slice(input?.selectionEnd ?? start)
        if (next.length > 1500) return
        setValue(next)
        requestAnimationFrame(() => { input?.focus(); input?.setSelectionRange(start + token.length, start + token.length) })
      }}>{'{' + name + '}'}</Button>)}
      <Button aria-expanded={show} onClick={() => setShow(!show)}>{show ? 'Hide preview' : 'Preview sample'}</Button>
    </div>
    {show && <p className="settings-output whitespace-pre-wrap">{renderScript(value) || 'Enter wording to preview.'}</p>}
  </div>
}

export function RoutingSettingPreview({ name, fields, schedule, close }: {
  name: string; fields: SettingsFields; schedule: boolean; close: () => void
}) {
  const [input, setInput] = useState('')
  const [answer, setAnswer] = useState('')
  return <Modal title={'Preview ' + name} onClose={close}>
    <form className="grid gap-3" onSubmit={event => {
      event.preventDefault()
      const instant = new Date(input + 'Z')
      const result = openingHours(fields, instant)
      setAnswer((result.open ? 'Within hours' : 'Outside hours') + ' · ' + result.target + ' · ' + result.localTime)
    }}>
      <p className="text-muted">Evaluate this saved rule locally.</p>
      <Field label={schedule ? 'Timestamp (UTC)' : 'Test digits'}>
        <input required type={schedule ? 'datetime-local' : 'text'} value={input}
          pattern={schedule ? undefined : '[0-9*#]{1,48}'} onChange={event => {setInput(event.target.value);setAnswer('')}}/>
      </Field>
      <Button type="submit" variant="primary">Run preview</Button>
      {answer && <output className="settings-output" aria-live="polite">{answer}</output>}
    </form>
  </Modal>
}
