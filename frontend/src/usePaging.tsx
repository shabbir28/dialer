import { useState, type ReactNode } from 'react'
import { Pagination } from './Pagination'

/** Pages a plain list: the rows of the current page and the pager to put under the table. */
export function usePaging<T>(rows: T[], initialSize = 10, records = 'records', always = false): { rows: T[]; pager: ReactNode | null } {
  const [page, setPage] = useState(1)
  const [size, setSize] = useState(initialSize)
  const last = Math.max(1, Math.ceil(rows.length / size))
  const current = Math.min(page, last)
  const pager = always || rows.length > Math.min(initialSize, 10)
    ? <Pagination page={current} size={size} total={rows.length} baseSize={initialSize} records={records} onPage={setPage} onSize={(next) => { setSize(next); setPage(1) }} />
    : null
  return { rows: rows.slice((current - 1) * size, current * size), pager }
}
