import { useId, useMemo, useRef, useState, type ReactNode } from 'react'
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronLeft, ChevronRight, Columns3, Ellipsis, Search } from 'lucide-react'
import { Button, EmptyState, IconButton, Modal, Select, Tabs } from './ui'
import { pageRows, projectRows, type Direction } from './table-data'

export interface Column<T> {
  id: string
  label: string
  value: (item: T) => string | number
  render?: (item: T) => ReactNode
}

function RowActions({name,children}:{name:string;children:ReactNode}) {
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
  filter,
  actions,
  actionLabel,
  batchAction,
  pageSize = 8,
  serverPage,
  initialSort,
  empty = 'No records available',
  searchPlaceholder,
  searchable = true,
  className = '',
  searchValue,
  register,
}: {
  title: string
  rows: T[]
  columns: Column<T>[]
  rowId: (row: T) => string | number
  filter?: TableFilter<T>
  actions?: (row: T) => ReactNode
  actionLabel?: (row: T) => string
  batchAction?: { label: string; run: (rows: T[]) => void }
  pageSize?: number
  serverPage?: { page: number; size: number; total: number; change: (page: number) => void }
  initialSort?: { id: string; direction: Direction }
  empty?: string
  searchPlaceholder?: string
  searchable?: boolean
  className?: string
  searchValue?: (row:T)=>string
  register?: { recordName: string; selectRows?: boolean; emptyDescription: string; emptyAction?: ReactNode }
}) {
  const id = useId()
  const [search, setSearch] = useState('')
  const [filterValue, setFilterValue] = useState('')
  const [sort, setSort] = useState(initialSort)
  const [requested, setPage] = useState(1)
  const [hidden, setHidden] = useState<Set<string>>(() => new Set())
  const [selected, setSelected] = useState<Set<string | number>>(() => new Set())
  const [settings, setSettings] = useState(false)
  const [inspectSelection, setInspectSelection] = useState(false)
  const visible = columns.filter((c) => !hidden.has(c.id))
  const matches = useMemo(
    () =>
      projectRows(
        filterValue && filter ? rows.filter((r) => filter.match(r, filterValue)) : rows,
        search,
        (r) => searchValue ? [searchValue(r)] : columns.map((c) => String(c.value(r))),
        columns.find((c) => c.id === sort?.id)?.value,
        sort?.direction ?? 'asc',
      ),
    [rows, columns, sort, search, filterValue, filter, searchValue],
  )
  const slice = serverPage
    ? {
        rows: matches,
        page: serverPage.page,
        last: Math.max(1, Math.ceil(serverPage.total / serverPage.size)),
      }
    : pageRows(matches, requested, pageSize)
  const total = serverPage?.total ?? matches.length
  const count = register ? total : serverPage?.total ?? rows.length
  const recordName = register?.recordName ?? 'record'
  const selectable = !register || register.selectRows
  const size = serverPage?.size ?? pageSize
  const changePage = serverPage?.change ?? setPage
  const current = matches.filter((r) => selected.has(rowId(r)))
  const filtering = Boolean(search || filterValue)
  const emptyState = <EmptyState title={filtering ? 'No matching records' : empty}>
    {filtering ? 'Try another search or filter.' : register?.emptyDescription}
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
        register ? <div className="register-empty">
          {emptyState}
          {!filtering && register.emptyAction}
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
                <tr key={rowId(r)}>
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
      {(total > 0 || slice.page > 1) && (
        <footer className="table-footer">
          <span>
            {serverPage && search.trim()
              ? `${matches.length} matches on page ${slice.page}`
              : `${Math.min(total, (slice.page - 1) * size + 1)}–${Math.min(slice.page * size, total)} of ${total}`}
          </span>
          <div>
            <IconButton
              label="Previous page"
              disabled={slice.page <= 1}
              onClick={() => changePage(slice.page - 1)}
            >
              <ChevronLeft />
            </IconButton>
            <IconButton
              label="Next page"
              disabled={slice.page >= slice.last}
              onClick={() => changePage(slice.page + 1)}
            >
              <ChevronRight />
            </IconButton>
          </div>
        </footer>
      )}
    </section>
  )
}
