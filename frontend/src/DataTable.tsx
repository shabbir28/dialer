import { useId, useMemo, useRef, useState, type ReactNode } from 'react'
import { ArrowDown, ArrowUp, ArrowUpDown, Columns3, Ellipsis, Search } from 'lucide-react'
import { Button, EmptyState, IconButton, Modal, Select, Tabs } from './ui'
import { pageRows, projectRows, type Direction } from './table-data'
import { Pagination } from './Pagination'
import { DateFilter } from './DateFilter'
import { dayBounds, inBounds, presetNames, todayChoice, type DateChoice } from './date-range'

export interface Column<T> {
  id: string
  label: string
  value: (item: T) => string | number
  render?: (item: T) => ReactNode
}

export function RowActions({name,children}:{name:string;children:ReactNode}) {
  const id=useId()
  const menu=useRef<HTMLDivElement>(null)
  return <>
    <button className="icon-btn" type="button" aria-label={'Actions for '+name} popoverTarget={id}
      onClick={event=>{
        const el=menu.current
        if(!el)return
        const rect=event.currentTarget.getBoundingClientRect()
        el.style.left=Math.max(8,Math.min(innerWidth-188,rect.right-180))+'px'
        if(innerHeight-rect.bottom<175){el.style.bottom=innerHeight-rect.top+3+'px';el.style.top='auto'}
        else{el.style.top=rect.bottom+3+'px';el.style.bottom='auto'}
      }}><Ellipsis size={16}/></button>
    <div ref={menu} id={id} popover="auto" aria-label={'Actions for '+name} className="record-actions"
      onClick={event=>{if(event.target instanceof Element && event.target.closest('button,a'))menu.current?.hidePopover()}}>
      {children}
    </div>
  </>
}
export interface TableFilter<T> {
  segmented?: boolean
  allLabel?: string
  label: string
  options: { value: string; label: string }[]
  match: (row: T, value: string) => boolean
}

export function DataTable<T>({
  title,
  rows,
  columns,
  rowId,
  openRow,
  filter,
  actions,
  actionLabel,
  batchAction,
  pageSize = 8,
  serverPage,
  initialSort,
  empty = 'No records available',
  emptyDescription,
  emptyAction,
  searchPlaceholder,
  searchable = true,
  className = '',
  searchValue,
  register,
  selectRows = true,
  date,
  initialDate,
  serverDate,
  toolbarSelect,
}: {
  title: string
  rows: T[]
  columns: Column<T>[]
  rowId: (row: T) => string | number
  /** Pointer shortcut for tables that also provide a keyboard-accessible record link. */
  openRow?: (row: T) => void
  filter?: TableFilter<T>
  toolbarSelect?: React.ComponentProps<typeof Select>
  actions?: (row: T) => ReactNode
  actionLabel?: (row: T) => string
  batchAction?: { label: string; run: (rows: T[]) => void }
  pageSize?: number
  serverPage?: { page: number; size: number; total: number; change: (page: number) => void; resize?: (size: number) => void; busy?: boolean }
  initialSort?: { id: string; direction: Direction }
  empty?: string
  /** Explains what the table holds and how to add the first record. */
  emptyDescription?: string
  /** Shown under the empty message when nothing is filtered. */
  emptyAction?: ReactNode
  searchPlaceholder?: string
  searchable?: boolean
  className?: string
  searchValue?: (row:T)=>string
  /** Reads a row's timestamp and adds a date filter that starts on today. */
  date?: (row: T) => string | null | undefined
  /** The days shown first; today when not given. */
  initialDate?: DateChoice
  /** The same control when the server applies the window. */
  serverDate?: { value: DateChoice; change: (value: DateChoice) => void }
  register?: { recordName: string; selectRows?: boolean; emptyDescription: string; emptyAction?: ReactNode }
  /** Set false to drop the row checkboxes. */
  selectRows?: boolean
}) {
  const id = useId()
  const [search, setSearch] = useState('')
  const [filterValue, setFilterValue] = useState('')
  const [sort, setSort] = useState(initialSort)
  const [requested, setPage] = useState(1)
  const [chosenSize, setChosenSize] = useState(pageSize)
  const [hidden, setHidden] = useState<Set<string>>(() => new Set())
  const [selected, setSelected] = useState<Set<string | number>>(() => new Set())
  const [settings, setSettings] = useState(false)
  const [inspectSelection, setInspectSelection] = useState(false)
  const [localDate, setLocalDate] = useState(initialDate ?? todayChoice)
  const dateChoice = serverDate?.value ?? (date ? localDate : undefined)
  function changeDate(next: DateChoice) {
    setPage(1)
    if (serverDate) serverDate.change(next)
    else setLocalDate(next)
  }
  const bounds = date ? dayBounds(localDate) : {}
  const dated = date ? rows.filter((row) => inBounds(date(row), bounds)) : rows
  const visible = columns.filter((c) => !hidden.has(c.id))
  const matches = useMemo(
    () =>
      projectRows(
        filterValue && filter ? dated.filter((r) => filter.match(r, filterValue)) : dated,
        search,
        (r) => searchValue ? [searchValue(r)] : columns.map((c) => String(c.value(r))),
        columns.find((c) => c.id === sort?.id)?.value,
        sort?.direction ?? 'asc',
      ),
    // `dated` is derived from rows and the chosen days.
    [rows, columns, sort, search, filterValue, filter, searchValue, localDate, date],
  )
  const slice = serverPage
    ? {
        rows: matches,
        page: serverPage.page,
        last: Math.max(1, Math.ceil(serverPage.total / serverPage.size)),
      }
    : pageRows(matches, requested, chosenSize)
  const total = serverPage?.total ?? matches.length
  const count = register ? total : serverPage?.total ?? dated.length
  const recordName = register?.recordName ?? 'record'
  const selectable = selectRows && (!register || register.selectRows)
  const size = serverPage?.size ?? chosenSize
  const changePage = serverPage?.change ?? setPage
  const changeSize = serverPage ? serverPage.resize : (next: number) => {
    setChosenSize(next)
    setPage(1)
  }
  const current = matches.filter((r) => selected.has(rowId(r)))
  const filtering = Boolean(search || filterValue || toolbarSelect?.value)
  // The chosen days hide everything: say so and offer the way back.
  const outsideDates = !filtering && dateChoice !== undefined && dateChoice.preset !== 'all' &&
    (serverDate ? total === 0 : dated.length === 0 && rows.length > 0)
  const emptyState = outsideDates
    ? <div className="date-empty">
        <EmptyState title={`No records for ${presetNames[dateChoice.preset].toLowerCase()}`}>
          {serverDate ? 'Older records may be outside this date range. Choose another range above.' : `${rows.length} ${recordName}${rows.length === 1 ? ' is' : 's are'} outside this date range. Choose another range above.`}
        </EmptyState>
      </div>
    : <EmptyState title={filtering ? 'No matching records' : empty}>
        {filtering ? 'Try another search or filter.' : register?.emptyDescription ?? emptyDescription}
      </EmptyState>
  function toggle(id: string | number) {
    setSelected((old) => {
      const next = new Set(old)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }
  return (
    <section className={'panel data-panel '+className} aria-labelledby={id}>
      <div className="panel-heading">
        <h2 id={id}>{title}</h2>
        <span className="meta-number">{count.toLocaleString()} {recordName}{count === 1 ? '' : 's'}</span>
      </div>
      <div className="table-toolbar">
        {searchable&&<label className="search-input">
          <Search />
          <input
            aria-label={searchPlaceholder ?? `Search ${title.toLowerCase()}`}
            placeholder={searchPlaceholder ?? (serverPage && total > size ? 'Search this page' : 'Search records')}
            value={search}
            onChange={(e) => {
              setSearch(e.target.value)
              setPage(1)
            }}
          />
        </label>}
        {toolbarSelect && <Select {...toolbarSelect} onChange={value => {
          toolbarSelect.onChange(value)
          setPage(1)
        }} />}
        {filter?.segmented ? <Tabs label={filter.label} value={filterValue}
          tabs={[{id:'',label:filter.allLabel??'All'}, ...filter.options.map(o=>({id:o.value,label:o.label}))]}
          onChange={value=>{setFilterValue(value);setPage(1)}} /> : filter && (
          <Select
            label={filter.label}
            items={[{ value: '', label: filter.label }, ...filter.options]}
            value={filterValue}
            onChange={(v) => {
              setFilterValue(v)
              setPage(1)
            }}
          />
        )}
        {dateChoice && <DateFilter value={dateChoice} onChange={changeDate} />}
        <IconButton label={`Choose columns for ${title.toLowerCase()}`} onClick={() => setSettings(true)}>
          <Columns3 />
        </IconButton>
        {current.length > 0 &&
          (batchAction ? (
            <Button
              onClick={() => {
                batchAction.run(current)
                setSelected(new Set())
              }}
            >
              {batchAction.label} ({current.length})
            </Button>
          ) : (
            <Button onClick={() => setInspectSelection(true)}>Selected IDs ({current.length})</Button>
          ))}
      </div>
      {settings && (
        <Modal title="Visible columns" onClose={() => setSettings(false)}>
          <div className="choice-list">
            {columns.map((c) => (
              <label key={c.id}>
                <input
                  type="checkbox"
                  checked={!hidden.has(c.id)}
                  disabled={!hidden.has(c.id) && visible.length === 1}
                  onChange={() =>
                    setHidden((old) => {
                      const next = new Set(old)
                      if (next.has(c.id)) next.delete(c.id)
                      else next.add(c.id)
                      return next
                    })
                  }
                />
                {c.label}
              </label>
            ))}
          </div>
        </Modal>
      )}
      {inspectSelection && (
        <Modal title="Selected record IDs" onClose={() => setInspectSelection(false)}>
          <label className="field">
            Record IDs
            <textarea
              readOnly
              rows={6}
              value={current.map((r) => rowId(r)).join('\n')}
              onFocus={(e) => e.target.select()}
            />
          </label>
        </Modal>
      )}
      {matches.length === 0 ? (
        register || emptyAction ? <div className="register-empty">
          {emptyState}
          {!filtering && !outsideDates && (register?.emptyAction ?? emptyAction)}
        </div> : emptyState
      ) : (
        <div className="table-scroll" tabIndex={0} aria-label={`${title} table`}>
          <table>
            <thead>
              <tr>
                {selectable && <th>
                  <input
                    type="checkbox"
                    aria-label="Select page"
                    checked={slice.rows.every((r) => selected.has(rowId(r)))}
                    onChange={(e) => {
                      const add = e.target.checked
                      setSelected((old) => {
                        const next = new Set(old)
                        for (const r of slice.rows) {
                          if (add) next.add(rowId(r))
                          else next.delete(rowId(r))
                        }
                        return next
                      })
                    }}
                  />
                </th>}
                {visible.map((c) => (
                  <th
                    key={c.id}
                    data-column={c.id}
                    aria-sort={
                      sort?.id === c.id ? (sort.direction === 'asc' ? 'ascending' : 'descending') : 'none'
                    }
                  >
                    <button
                      type="button"
                      onClick={() => {
                        setPage(1)
                        setSort({
                          id: c.id,
                          direction: sort?.id === c.id && sort.direction === 'asc' ? 'desc' : 'asc',
                        })
                      }}
                    >
                      {c.label}
                      {sort?.id === c.id ? (
                        sort.direction === 'asc' ? (
                          <ArrowUp />
                        ) : (
                          <ArrowDown />
                        )
                      ) : (
                        <ArrowUpDown />
                      )}
                    </button>
                  </th>
                ))}
                {actions && <th data-column="row-actions">Actions</th>}
              </tr>
            </thead>
            <tbody>
              {slice.rows.map((r) => (
                <tr key={rowId(r)} className={openRow ? 'cursor-pointer' : undefined}
                  onClick={openRow && (event => {
                    if (event.target instanceof Element && !event.target.closest('a,button,input,label,select,textarea,[data-column="row-actions"]') && !window.getSelection()?.toString()) openRow(r)
                  })}>
                  {selectable && <td>
                    <input
                      type="checkbox"
                      aria-label={`Select record ${rowId(r)}`}
                      checked={selected.has(rowId(r))}
                      onChange={() => toggle(rowId(r))}
                    />
                  </td>}
                  {visible.map((c) => (
                    <td key={c.id} data-column={c.id}>{c.render?.(r) ?? c.value(r)}</td>
                  ))}
                  {actions && (
                    <td data-column="row-actions">
                      <div className="row-actions">{actionLabel ? <RowActions name={actionLabel(r)}>{actions(r)}</RowActions> : actions(r)}</div>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Pagination
        page={slice.page}
        size={size}
        baseSize={serverPage ? undefined : pageSize}
        total={total}
        records={`${recordName}${total === 1 ? '' : 's'}`}
        summary={serverPage && search.trim() ? `${matches.length} matches on page ${slice.page}` : undefined}
        onPage={changePage}
        onSize={changeSize}
        busy={serverPage?.busy}
      />
    </section>
  )
}
