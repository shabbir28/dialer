import { useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ErrorState, Skeleton } from '../../ui'
import { apiRequest } from '../../workspace-api'

/** VICIdial's "Copy ...": choose the record to copy, then fill in the new ID on the add form that starts from its settings. */
export function CopyFrom<T>({ label, rows, base, render }: { label: string; rows: { code: string; name: string }[]; base: string; render: (source: T) => ReactNode }) {
  const [code, setCode] = useState(rows[0]?.code ?? '')
  const source = useQuery({ queryKey: ['copy-source', base, code], enabled: code !== '', queryFn: async ({ signal }) => (await apiRequest<T>(base + '/' + code, { signal })).data })
  if (rows.length === 0) return <p className="sc-empty">Nothing to copy yet</p>
  return (
    <div className="sc-form">
      <h2>{label}</h2>
      <label><span>Source</span>
        <select value={code} onChange={(e) => setCode(e.target.value)}>{rows.map((r) => <option key={r.code} value={r.code}>{r.code} - {r.name}</option>)}</select></label>
      {source.isPending ? <Skeleton /> : source.isError ? <ErrorState message={source.error.message} retry={() => void source.refetch()} /> : render(source.data)}
    </div>
  )
}
