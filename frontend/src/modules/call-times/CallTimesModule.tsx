import { useEffect, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Modal, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'
import './call-times.css'

const DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'] as const
interface Day { start: number; stop: number; afterhours: string | null }
interface CallTime {
  code: string
  state: string | null
  name: string
  comments: string | null
  user_group_id: number | null
  user_group: string | null
  default_start: number
  default_stop: number
  default_afterhours: string | null
  days: Record<(typeof DAYS)[number], Day>
  state_rules: string[]
  holiday_rules: string[]
  revision: number
}
interface Holiday {
  code: string
  name: string
  comments: string | null
  holiday_date: string
  status: 'ACTIVE' | 'INACTIVE' | 'EXPIRED'
  start_time: number
  stop_time: number
  afterhours: string | null
  user_group_id: number | null
  user_group: string | null
  revision: number
}
type Kind = 'call-times' | 'state-call-times' | 'call-time-holidays'
const TABS: [Kind, string, string][] = [['call-times', 'Call Times', 'Add A New Call Time'], ['state-call-times', 'State Call Times', 'Add A New State Call Time'], ['call-time-holidays', 'Holidays', 'Add A New Holiday']]
const errorText = (error: unknown) => error instanceof ApiError ? (Object.values(error.fields)[0] ?? error.message) : 'The change could not be saved.'
const hhmm = (n: number) => String(n).padStart(4, '0')

export function CallTimes() {
  const { orgId, session, organizations } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const kind = (params.get('tab') ?? 'call-times') as Kind
  const view = params.get('view') ?? 'list'
  const code = params.get('item')
  const base = '/api/v1/organizations/' + orgId + '/' + kind
  const canEdit = !!session?.permissions.includes('campaigns.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const cache = useQueryClient()
  const go = (next: Record<string, string>) => setParams({ tab: kind, ...next })
  const list = useQuery({ queryKey: ['call-times', orgId, kind], queryFn: ({ signal }) => readDirectory<CallTime & Holiday>(base, signal), enabled: !!orgId })
  const defaults = useMutation({
    mutationFn: () => apiRequest<{ added: number }>('/api/v1/organizations/' + orgId + '/call-times/defaults', { method: 'POST' }),
    onSuccess: () => cache.invalidateQueries({ queryKey: ['call-times'] }),
  })
  const empty = kind === 'call-times' && canEdit && list.isSuccess && list.data.length === 0
  const load = defaults.mutate
  useEffect(() => { if (empty && !defaults.isPending && !defaults.isError && !defaults.isSuccess) load() }, [empty, defaults.isPending, defaults.isError, defaults.isSuccess, load])
  if (!orgId) return <EmptyState title="Select an organization" />
  const tab = TABS.find((t) => t[0] === kind) ?? TABS[0]!
  return (
    <div className="sc">
      <PageHeader title="Call Times" description="When a campaign may dial a lead, judged in the lead's own local time. A state call time and a holiday can change the hours." />
      <nav className="sc-tabs" aria-label="Call time screens">
        {TABS.map(([k, label]) => <button key={k} type="button" className={kind === k ? 'on' : ''} onClick={() => setParams({ tab: k })}>{label}</button>)}
      </nav>
      <nav className="sc-tabs" aria-label="Actions">
        <button type="button" className={view === 'list' ? 'on' : ''} onClick={() => go({})}>Show {tab[1]}</button>
        {canEdit && <button type="button" className={view === 'add' ? 'on' : ''} onClick={() => go({ view: 'add' })}>{tab[2]}</button>}
      </nav>
      {list.isPending ? <Skeleton /> : list.isError ? <ErrorState message={list.error.message} retry={() => void list.refetch()} />
        : view === 'add' && canEdit ? <Form key={kind + 'new'} kind={kind} base={base} orgId={orgId} onDone={(c) => go({ view: 'modify', item: c })} />
        : view === 'modify' && code ? <Modify key={kind + code} kind={kind} base={base} orgId={orgId} code={code} canEdit={canEdit} onDone={() => go({})} />
        : (
          <div className="sc-scroll">
            <table className="sc-table">
              <thead>
                {kind === 'call-time-holidays'
                  ? <tr><th>Holiday ID</th><th>Name</th><th>Date</th><th>Status</th><th>Start</th><th>Stop</th><th>Admin group</th><th>Modify</th></tr>
                  : <tr><th>{kind === 'call-times' ? 'Call Time ID' : 'State Call Time ID'}</th><th>Name</th>{kind === 'state-call-times' && <th>State</th>}<th>Default start</th><th>Default stop</th><th>Admin group</th><th>Modify</th></tr>}
              </thead>
              <tbody>
                {list.data.length === 0 && (
                  <tr><td colSpan={8} className="sc-empty">
                    No {tab[1].toLowerCase()} yet
                    {kind === 'call-times' && canEdit && <> — <button type="button" className="sc-link" disabled={defaults.isPending} onClick={() => defaults.mutate()}>load the six default call times</button></>}
                  </td></tr>
                )}
                {list.data.map((r) => (
                  <tr key={r.code}>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', item: r.code })}>{r.code}</button></td>
                    <td>{r.name}</td>
                    {kind === 'state-call-times' && <td>{r.state}</td>}
                    {kind === 'call-time-holidays'
                      ? <><td>{r.holiday_date}</td><td>{r.status}</td><td>{hhmm(r.start_time)}</td><td>{hhmm(r.stop_time)}</td></>
                      : <><td>{hhmm(r.default_start)}</td><td>{hhmm(r.default_stop)}</td></>}
                    <td>{r.user_group ?? '---ALL---'}</td>
                    <td><button type="button" className="sc-link" onClick={() => go({ view: 'modify', item: r.code })}>MODIFY</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
            {defaults.isError && <p className="sc-error" role="alert">{errorText(defaults.error)}</p>}
          </div>
        )}
    </div>
  )
}

function Modify({ kind, base, orgId, code, canEdit, onDone }: { kind: Kind; base: string; orgId: number; code: string; canEdit: boolean; onDone: () => void }) {
  const item = useQuery({ queryKey: ['call-time', orgId, kind, code], queryFn: async ({ signal }) => (await apiRequest<CallTime & Holiday>(base + '/' + code, { signal })).data })
  if (item.isPending) return <Skeleton />
  if (item.isError) return <ErrorState message={item.error.message} retry={() => void item.refetch()} />
  return <Form key={item.data.revision} kind={kind} base={base} orgId={orgId} item={item.data} canEdit={canEdit} onDone={onDone} />
}

const num = (v: string) => (v === '' ? 0 : Number(v))

function Form({ kind, base, orgId, item, canEdit = true, onDone }: { kind: Kind; base: string; orgId: number; item?: CallTime & Holiday; canEdit?: boolean; onDone: (code: string) => void }) {
  const cache = useQueryClient()
  const holiday = kind === 'call-time-holidays'
  const [code, setCode] = useState(item?.code ?? '')
  const [name, setName] = useState(item?.name ?? '')
  const [comments, setComments] = useState(item?.comments ?? '')
  const [group, setGroup] = useState(item?.user_group_id ? String(item.user_group_id) : '')
  const [state, setState] = useState(item?.state ?? '')
  const [start, setStart] = useState(String(holiday ? item?.start_time ?? 0 : item?.default_start ?? 900))
  const [stop, setStop] = useState(String(holiday ? item?.stop_time ?? 0 : item?.default_stop ?? 2100))
  const [after, setAfter] = useState((holiday ? item?.afterhours : item?.default_afterhours) ?? '')
  const [date, setDate] = useState(item?.holiday_date ?? '')
  const [status, setStatus] = useState<Holiday['status']>(item?.status ?? 'ACTIVE')
  const [days, setDays] = useState<Record<(typeof DAYS)[number], { start: string; stop: string; afterhours: string }>>(() => Object.fromEntries(DAYS.map((d) => [d, { start: String(item?.days[d].start ?? 0), stop: String(item?.days[d].stop ?? 0), afterhours: item?.days[d].afterhours ?? '' }])) as Record<(typeof DAYS)[number], { start: string; stop: string; afterhours: string }>)
  const [stateRules, setStateRules] = useState<string[]>(item?.state_rules ?? [])
  const [holidayRules, setHolidayRules] = useState<string[]>(item?.holiday_rules ?? [])
  const [deleting, setDeleting] = useState(false)
  const orgBase = base.replace(/\/[a-z-]+$/, '')
  const teams = useQuery({ queryKey: ['ct-groups', orgId], queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(orgBase + '/teams', signal) })
  const states = useQuery({ queryKey: ['call-times', orgId, 'state-call-times'], queryFn: ({ signal }) => readDirectory<CallTime>(orgBase + '/state-call-times', signal), enabled: kind === 'call-times' })
  const holidays = useQuery({ queryKey: ['call-times', orgId, 'call-time-holidays'], queryFn: ({ signal }) => readDirectory<Holiday>(orgBase + '/call-time-holidays', signal), enabled: kind !== 'call-time-holidays' })

  const common = { name, comments: comments || null, user_group_id: group ? Number(group) : null }
  const body = holiday
    ? { ...common, holiday_date: date, status, start_time: num(start), stop_time: num(stop), afterhours: after || null }
    : {
      ...common, default_start: num(start), default_stop: num(stop), default_afterhours: after || null,
      ...(kind === 'state-call-times' ? { state } : {}),
      days: Object.fromEntries(DAYS.map((d) => [d, { start: num(days[d].start), stop: num(days[d].stop), afterhours: days[d].afterhours || null }])),
      state_rules: stateRules, holiday_rules: holidayRules,
    }
  const save = useMutation({
    mutationFn: async () => (await apiRequest<{ code: string }>(item ? base + '/' + item.code : base, { method: item ? 'PUT' : 'POST', body: JSON.stringify(item ? { expected_revision: item.revision, ...body } : { code, ...body }) })).data,
    onSuccess: async (saved) => { await cache.invalidateQueries({ queryKey: ['call-times'] }); await cache.invalidateQueries({ queryKey: ['call-time'] }); onDone(saved.code) },
  })
  const remove = useMutation({
    mutationFn: () => apiRequest(base + '/' + item!.code, { method: 'DELETE' }),
    onSuccess: async () => { await cache.invalidateQueries({ queryKey: ['call-times'] }); onDone('') },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const toggle = (list: string[], set: (v: string[]) => void, value: string) => set(list.includes(value) ? list.filter((v) => v !== value) : [...list, value])
  const noun = holiday ? 'holiday' : kind === 'state-call-times' ? 'state call time' : 'call time'
  return (
    <form className="sc-form" onSubmit={submit}>
      <h2>{item ? 'Modify ' + noun + ': ' + item.code : 'Add a new ' + noun}</h2>
      <label><span>{holiday ? 'Holiday ID' : 'Call Time ID'}</span><input value={code} onChange={(e) => setCode(e.target.value)} maxLength={holiday ? 30 : 10} disabled={!!item} required pattern={holiday ? '[A-Za-z0-9_\\-]{1,30}' : '[A-Za-z0-9_\\-]{1,10}'} /></label>
      <label><span>Name</span><input value={name} onChange={(e) => setName(e.target.value)} maxLength={holiday ? 100 : 30} disabled={!canEdit} required /></label>
      <label><span>Comments</span><input value={comments} onChange={(e) => setComments(e.target.value)} maxLength={255} disabled={!canEdit} /></label>
      {kind === 'state-call-times' && <label><span>State (two letters)</span><input value={state} onChange={(e) => setState(e.target.value.toUpperCase())} maxLength={2} disabled={!canEdit} required pattern="[A-Za-z]{2}" /></label>}
      {holiday && (
        <>
          <label><span>Holiday Date</span><input type="date" value={date} onChange={(e) => setDate(e.target.value)} disabled={!canEdit} required /></label>
          <label><span>Holiday Status</span>
            <select value={status} onChange={(e) => setStatus(e.target.value as Holiday['status'])} disabled={!canEdit}>
              <option>ACTIVE</option><option>INACTIVE</option><option>EXPIRED</option>
            </select></label>
        </>
      )}
      <label><span>Admin User Group</span>
        <select value={group} onChange={(e) => setGroup(e.target.value)} disabled={!canEdit}>
          <option value="">All Admin User Groups</option>
          {teams.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select></label>
      <label><span>{holiday ? 'Holiday Start Time (HHMM)' : 'Default Start (HHMM)'}</span><input type="number" min={0} max={2400} value={start} onChange={(e) => setStart(e.target.value)} disabled={!canEdit} required /></label>
      <label><span>{holiday ? 'Holiday Stop Time (HHMM)' : 'Default Stop (HHMM)'}</span><input type="number" min={0} max={2400} value={stop} onChange={(e) => setStop(e.target.value)} disabled={!canEdit} required /></label>
      <label><span>After-hours audio</span><input value={after} onChange={(e) => setAfter(e.target.value)} maxLength={100} disabled={!canEdit} /></label>
      {!holiday && (
        <fieldset className="ct-days" disabled={!canEdit}>
          <legend>Weekday hours (0 and 0 use the default)</legend>
          {DAYS.map((d) => (
            <div className="ct-day" key={d}>
              <b>{d}</b>
              <input aria-label={d + ' start'} type="number" min={0} max={2400} value={days[d].start} onChange={(e) => setDays({ ...days, [d]: { ...days[d], start: e.target.value } })} />
              <input aria-label={d + ' stop'} type="number" min={0} max={2400} value={days[d].stop} onChange={(e) => setDays({ ...days, [d]: { ...days[d], stop: e.target.value } })} />
              <input aria-label={d + ' after-hours audio'} placeholder="after-hours audio" value={days[d].afterhours} onChange={(e) => setDays({ ...days, [d]: { ...days[d], afterhours: e.target.value } })} />
            </div>
          ))}
        </fieldset>
      )}
      {kind === 'call-times' && (
        <fieldset className="ct-days" disabled={!canEdit}>
          <legend>State call time rules (one per state)</legend>
          {states.data?.length === 0 && <span>No state call times yet</span>}
          {states.data?.map((s) => <label key={s.code} className="ct-pick"><input type="checkbox" checked={stateRules.includes(s.code)} onChange={() => toggle(stateRules, setStateRules, s.code)} />{s.code} - {s.name} ({s.state})</label>)}
        </fieldset>
      )}
      {!holiday && (
        <fieldset className="ct-days" disabled={!canEdit}>
          <legend>Holiday rules</legend>
          {holidays.data?.length === 0 && <span>No holidays yet</span>}
          {holidays.data?.map((h) => <label key={h.code} className="ct-pick"><input type="checkbox" checked={holidayRules.includes(h.code)} onChange={() => toggle(holidayRules, setHolidayRules, h.code)} />{h.code} - {h.name} ({h.holiday_date}, {h.status})</label>)}
        </fieldset>
      )}
      <div className="sc-actions">
        {canEdit && <Button type="submit" variant="primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'SUBMIT'}</Button>}
        {canEdit && item && <Button variant="danger" onClick={() => setDeleting(true)}>Delete {noun}</Button>}
      </div>
      {save.isError && <p className="sc-error" role="alert">{save.error instanceof ApiError && save.error.status === 409 ? 'Someone else changed this. Reload and try again.' : errorText(save.error)}</p>}
      {deleting && item && (
        <Modal title={'Delete ' + noun + '?'} onClose={() => { if (!remove.isPending) setDeleting(false) }}>
          <p>{item.code} - {item.name} will be removed. One that a campaign, in-group or another call time still uses cannot be deleted.</p>
          {remove.isError && <p className="sc-error" role="alert">{errorText(remove.error)}</p>}
          <div className="actions"><Button variant="danger" disabled={remove.isPending} onClick={() => remove.mutate()}>Delete</Button><Button onClick={() => setDeleting(false)}>Cancel</Button></div>
        </Modal>
      )}
    </form>
  )
}
