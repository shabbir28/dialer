import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ErrorState, Skeleton } from '../../ui'
import { DataTable } from '../../DataTable'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'

interface List { id: number; name: string; fields: string[]; summary?: { archived: boolean; leads: number } }
interface Lead { id: number; subject_ref: string; attributes: Record<string, string>; provenance: string }

/** Leads of one list, shown under the filter register so a filter can be checked against real rows. */
export function FilterLeads() {
  const { orgId } = useWorkspace()
  const base = '/api/v1/organizations/' + orgId + '/lead-lists'
  const [picked, setPicked] = useState('')
  const lists = useQuery({ queryKey: ['register', base, 'directory'], enabled: !!orgId,
    queryFn: ({ signal }) => readDirectory<List>(base + '?include_archived=1', signal) })
  const options = (lists.data ?? []).filter(list => !list.summary?.archived)
  const list = options.find(row => String(row.id) === picked) ?? options[0]
  const leads = useQuery({ queryKey: ['filter-leads', orgId, list?.id], enabled: !!list,
    queryFn: ({ signal }) => readDirectory<Lead>(base + '/' + list!.id + '/records', signal) })
  const fields = list?.fields ?? []
  return <section className="page-stack" aria-label="Leads">
    <div className="table-toolbar">
      <h2>Leads</h2>
      {options.length > 0 && <label>Lead list{' '}
        <select value={String(list?.id ?? '')} onChange={event => setPicked(event.target.value)}>
          {options.map(row => <option key={row.id} value={row.id}>{row.name} · {row.summary?.leads ?? 0} leads</option>)}
        </select></label>}
    </div>
    {lists.isPending || (!!list && leads.isPending) ? <Skeleton /> :
      lists.isError ? <ErrorState message={lists.error.message} retry={() => void lists.refetch()} /> :
      leads.isError ? <ErrorState message={leads.error.message} retry={() => void leads.refetch()} /> :
      <DataTable title="Leads" rows={leads.data ?? []} rowId={row => row.id} empty="No leads in this list"
        searchPlaceholder="Search leads" actionLabel={row => row.subject_ref}
        searchValue={row => [row.subject_ref, ...Object.values(row.attributes)].join(' ')}
        columns={[
          { id: 'ref', label: 'Reference', value: row => row.subject_ref },
          ...fields.map(key => ({ id: 'f-' + key, label: key.replace(/_/g, ' '), value: (row: Lead) => row.attributes[key] ?? '—' })),
        ]} />}
  </section>
}
