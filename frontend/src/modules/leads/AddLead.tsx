import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { ApiError, apiRequest } from '../../workspace-api'
import { readDirectory } from '../organizations/directory'
import '../scripts/scripts.css'

interface ListRow { id: number; name: string; summary?: { archived?: boolean } }
interface LoadReport { accepted: number; duplicates: number; quarantined: { reason: string }[]; quarantined_total: number }
const REASONS: Record<string, string> = { invalid_phone: 'The phone number is not valid.', suppressed: 'This number is suppressed and cannot be added.', invalid_area_code: 'The area code is not valid.' }
const FIELDS: [string, string, number][] = [
  ['title', 'Title', 4], ['first_name', 'First', 30], ['middle_initial', 'MI', 1], ['last_name', 'Last', 30], ['address1', 'Address1', 100], ['address2', 'Address2', 100], ['address3', 'Address3', 100],
  ['city', 'City', 50], ['state', 'State', 2], ['postal_code', 'Postal Code', 10], ['province', 'Province', 50], ['country_code', 'Country', 3], ['date_of_birth', 'Date of Birth', 10],
  ['phone_code', 'DialCode', 4], ['phone_number', 'Phone', 18], ['alt_phone', 'Alt. Phone', 12], ['email', 'Email', 70], ['vendor_lead_code', 'Vendor ID', 20], ['rank', 'Rank', 5], ['owner', 'Owner', 20], ['comments', 'Comments', 120],
]

/** VICIdial's "Add A New Lead": one lead with its standard fields, into a list. */
export function AddLead() {
  const { orgId, session, organizations } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const canEdit = !!session?.permissions.includes('leads.manage') && ['manager', 'owner'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const lists = useQuery({ queryKey: ['add-lead-lists', orgId], enabled: !!orgId, queryFn: ({ signal }) => readDirectory<ListRow>(base, signal) })
  const [list, setList] = useState('')
  const [values, setValues] = useState<Record<string, string>>({ phone_code: '1', country_code: 'USA' })
  const [report, setReport] = useState<LoadReport | null>(null)
  const save = useMutation({
    mutationFn: async () => {
      const row = Object.fromEntries(Object.entries(values).filter(([, v]) => v.trim() !== '').map(([k, v]) => [k, v.trim()]))
      return (await apiRequest<LoadReport>(base + '/' + list + '/bulk-imports', { method: 'POST', body: JSON.stringify({ mode: 'apply', provenance: 'authorized-import', dupcheck: 'list', phone_length: 10, usacan_check: 'none', rows: [row] }) })).data
    },
    onSuccess: async (r) => { setReport(r); if (r.accepted > 0) { setValues({ phone_code: '1', country_code: 'USA' }); await cache.invalidateQueries({ queryKey: ['register'] }) } },
  })
  if (!orgId) return <EmptyState title="Select an organization" />
  if (lists.isPending) return <Skeleton />
  if (lists.isError) return <ErrorState message={lists.error.message} retry={() => void lists.refetch()} />
  const open = lists.data.filter((l) => !l.summary?.archived)
  const submit = (e: FormEvent) => { e.preventDefault(); setReport(null); save.mutate() }
  const message = save.error instanceof ApiError ? (Object.values(save.error.fields)[0] ?? save.error.message) : 'The lead could not be added.'
  return (
    <div className="sc">
      <PageHeader title="Add A New Lead" description="Add one lead to a list. A number that is on the DNC list or already in the list is not added." />
      {open.length === 0 ? <EmptyState title="No list yet">Create a list first. <Link to="/admin/leads?action=new-list">Add A New List</Link></EmptyState> : (
        <form className="sc-form" onSubmit={submit}>
          <label><span>Lead ID</span><input value="NEW" disabled /></label>
          <label><span>List ID</span>
            <select value={list} onChange={(e) => setList(e.target.value)} required disabled={!canEdit}>
              <option value="">Choose a list</option>
              {open.map((l) => <option key={l.id} value={l.id}>{l.id} - {l.name}</option>)}
            </select></label>
          {FIELDS.map(([key, label, max]) => (
            <label key={key}><span>{label}</span>
              {key === 'comments' ? <textarea rows={3} maxLength={max} value={values[key] ?? ''} disabled={!canEdit} onChange={(e) => setValues({ ...values, [key]: e.target.value })} />
                : <input maxLength={max} value={values[key] ?? ''} required={key === 'phone_number'} disabled={!canEdit} onChange={(e) => setValues({ ...values, [key]: e.target.value })} />}
            </label>
          ))}
          <div className="sc-actions">{canEdit && <Button type="submit" variant="primary" disabled={save.isPending || !list}>{save.isPending ? 'Adding…' : 'SUBMIT'}</Button>}</div>
          {save.isError && <p className="sc-error" role="alert">{message}</p>}
          {report && (report.accepted > 0
            ? <p role="status">The lead was added.</p>
            : <p className="sc-error" role="alert">{report.duplicates > 0 ? 'This number is already in the list.' : REASONS[report.quarantined[0]?.reason ?? ''] ?? 'The lead was not added.'}</p>)}
        </form>
      )}
    </div>
  )
}
