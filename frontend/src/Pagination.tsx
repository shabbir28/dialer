import { useState } from 'react'
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react'
import { pageNumbers, pageRows } from './table-data'
import './pagination.css'

const standardSizes = [10, 25, 50, 100]

export function Pagination({
  page,
  size,
  total,
  onPage,
  onSize,
  baseSize = size,
  records = 'records',
  summary,
  step = 'page',
  busy = false,
}: {
  page: number
  size: number
  total: number
  onPage: (page: number) => void
  /** Omit to keep a fixed page size. */
  onSize?: (size: number) => void
  /** The table's own default size, kept in the list of choices. */
  baseSize?: number
  records?: string
  summary?: string
  /** Names the arrow buttons when a screen holds a second, secondary table. */
  step?: string
  busy?: boolean
}) {
  const last = Math.max(1, Math.ceil(total / size))
  const from = total ? Math.min(total, (page - 1) * size + 1) : 0
  const sizes = [...new Set([baseSize, ...standardSizes])].sort((a, b) => a - b)
  const arrow = (label: string, target: number, disabled: boolean, Icon: typeof ChevronLeft) => (
    <button type="button" className="pager-button" aria-label={label} title={label}
      disabled={busy || disabled} onClick={() => onPage(target)}>
      <Icon size={15} aria-hidden="true" />
    </button>
  )
  return (
    <div className="pager">
      <span className="pager-summary" aria-live="polite">
        {summary ?? `${from}–${Math.min(page * size, total)} of ${total} ${records}`}
      </span>
      {onSize && (
        <label className="pager-size">
          Rows per page
          <select value={size} disabled={busy} onChange={(event) => onSize(Number(event.target.value))}>
            {sizes.map((option) => <option key={option} value={option}>{option}</option>)}
          </select>
        </label>
      )}
      <div className="pager-pages">
        {arrow(`First ${step}`, 1, page <= 1, ChevronsLeft)}
        {arrow(`Previous ${step}`, page - 1, page <= 1, ChevronLeft)}
        {pageNumbers(page, last).map((number, index) =>
          number === null ? (
            <span key={'gap' + index} className="pager-gap" aria-hidden="true">…</span>
          ) : (
            <button key={number} type="button" className="pager-button pager-number" aria-label={`Go to ${number} of ${last}`}
              aria-current={number === page ? 'page' : undefined} disabled={busy && number !== page}
              onClick={() => onPage(number)}>
              {number}
            </button>
          ),
        )}
        <span className="pager-position">{page} / {last}</span>
        {arrow(`Next ${step}`, page + 1, page >= last, ChevronRight)}
        {arrow(`Last ${step}`, last, page >= last, ChevronsRight)}
      </div>
    </div>
  )
}

/** Client-side paging for small hand-built tables. */
export function usePaged<T>(rows: T[], initialSize: number) {
  const [requested, setPage] = useState(1)
  const [size, setSize] = useState(initialSize)
  const slice = pageRows(rows, requested, size)
  return {
    rows: slice.rows,
    setPage,
    pager: {
      page: slice.page,
      size,
      baseSize: initialSize,
      total: rows.length,
      onPage: setPage,
      onSize: (next: number) => {
        setSize(next)
        setPage(1)
      },
    },
  }
}
