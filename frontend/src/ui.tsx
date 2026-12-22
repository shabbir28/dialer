import { createContext, useContext, useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type ReactNode } from 'react'
import { AlertCircle, Archive, ChevronDown, Copy, Download, Eye, Inbox, Moon, Pencil, RotateCcw, SlidersHorizontal, Sun, Trash2, X, type LucideIcon } from 'lucide-react'
import { setAppScheme, useAppScheme } from './theme'
import { Link, useBlocker } from 'react-router-dom'

/** Inside a table row's actions a plain-word button (Edit, Delete, View…) shows as an icon with the word as its tooltip. */
export const RowIconActions = createContext(false)
const rowIcons: [RegExp, LucideIcon][] = [
  [/^(edit|modify|rename)$/i, Pencil], [/^settings$/i, SlidersHorizontal], [/^delete( list)?…?$/i, Trash2], [/^archive( list)?…?$/i, Archive], [/^(duplicate|copy)$/i, Copy],
  [/^(view|open|details)$/i, Eye], [/^restore$/i, RotateCcw], [/^(download|export)( leads)?$/i, Download],
]

export function Button({
  variant = 'secondary',
  className = '',
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: 'primary' | 'secondary' | 'quiet' | 'danger' }) {
  const inRow = useContext(RowIconActions)
  const word = typeof props.children === 'string' ? props.children.trim() : ''
  const Icon = inRow && word ? rowIcons.find(([pattern]) => pattern.test(word))?.[1] : undefined
  if (Icon) {
    const { children: _word, ...rest } = props
    return <button type="button" className={`btn btn-${variant} btn-icon ${/^delete/i.test(word) ? 'btn-icon-danger' : ''} ${className}`} aria-label={word} title={word} {...rest}><Icon size={15} aria-hidden="true" /></button>
  }
  return <button type="button" className={`btn btn-${variant} ${className}`} {...props} />
}
export function IconButton({
  label,
  children,
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { label: string }) {
  return (
    <button type="button" className="icon-btn" aria-label={label} title={label} {...props}>
      {children}
    </button>
  )
}
export function ThemeButton() {
  const dark = useAppScheme() === 'dark'
  const toggle = () => setAppScheme(dark ? 'light' : 'dark')
  return <IconButton label={dark?'Switch to light theme':'Switch to dark theme'} onClick={toggle}>
    {dark?<Sun/>:<Moon/>}
  </IconButton>
}
/** Light/dark switch shown as a two-option segmented control (sidebar footer). */
export function ThemeSegment() {
  const dark = useAppScheme() === 'dark'
  return <div className="theme-segment" role="group" aria-label="Colour theme">
    <button type="button" aria-label="Switch to light theme" aria-pressed={!dark} onClick={()=>setAppScheme('light')}><Sun aria-hidden="true"/></button>
    <button type="button" aria-label="Switch to dark theme" aria-pressed={dark} onClick={()=>setAppScheme('dark')}><Moon aria-hidden="true"/></button>
  </div>
}
export function PageHeader({
  title,
  description,
  children,
}: {
  title: string
  description?: string
  children?: ReactNode
}) {
  return (
    <header className="page-intro">
      <div>
        <h1>{title}</h1>
        {description && <p>{description}</p>}
      </div>
      {children && <div className="page-actions">{children}</div>}
    </header>
  )
}
const shortDate = new Intl.DateTimeFormat('en', {month:'short',day:'numeric',timeZone:'UTC'})
const stamp = new Intl.DateTimeFormat('en', {dateStyle:'medium',timeStyle:'short',timeZone:'UTC'})

/** Readable UTC timestamp for tables; falls back to the raw text when it is not a date. */
export function formatStamp(iso: string | null | undefined, fallback = '—') {
  if (!iso) return fallback
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : stamp.format(date) + ' UTC'
}

export function DailyVolume({days,caption}:{days:{day:string;count:number}[];caption:string}) {
  const peak = Math.max(1,...days.map(day=>day.count))
  return <figure className="week-plot">
    <figcaption>{caption}</figcaption>
    <div className="plot-scroll" role="region" aria-label={caption} tabIndex={days.length > 7 ? 0 : undefined}>
      <ol className={days.length>7?'long-period':''}>{days.map(({day,count})=><li key={day}>
        <div className="bar-track"><span>{count}</span><i aria-hidden="true" style={{height:(count/peak*72)+'%'}}/></div>
        <time dateTime={day}>{shortDate.format(new Date(day+'T00:00:00Z'))}</time>
      </li>)}</ol>
    </div>
  </figure>
}
export function RegisterSummary({metrics}: {metrics: {label:string; value:number|string; to?:string}[]}) {
  return <dl className="register-summary">{metrics.map(({label,value,to})=><div key={label} className={to ? 'linked-metric' : undefined}>
    <dt>{to ? <Link to={to}>{label}</Link> : label}</dt><dd>{value}</dd>
  </div>)}</dl>
}
export function Status({
  children,
  tone = 'neutral',
}: {
  children: ReactNode
  tone?: 'good' | 'warn' | 'neutral' | 'error'
}) {
  return (
    <span className={`status status-${tone}`}>
      <i aria-hidden="true" />
      {children}
    </span>
  )
}
export function ErrorState({ message, retry }: { message: string; retry?: () => void }) {
  return (
    <div role="alert" className="state-box">
      <AlertCircle />
      <div>
        <p>{message}</p>
        {retry && <Button onClick={retry}>Try again</Button>}
      </div>
    </div>
  )
}
export function EmptyState({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="state-box state-plain">
      <div>
        <h3>{title}</h3>
        {children && <p>{children}</p>}
      </div>
    </div>
  )
}
type SkeletonVariant = 'table' | 'cards' | 'lines' | 'page' | 'dashboard'
let skeletonsShowing = 0
let skeletonLastShown = 0
/** Shimmering placeholder shaped like the content it stands in for. */
export function Skeleton({ label = 'Loading', variant = 'table' }: { label?: string; variant?: SkeletonVariant }) {
  // Quick loads finish before the placeholder is worth showing, so it stays invisible (but keeps its space) for 400 ms and then fades in.
  // One loader per screen: when another placeholder was just on screen (the page chunk, then the page data), this one takes over
  // at once without fading in again, so a page shows a single continuous loader instead of 2 or 3 separate ones.
  const [visible, setVisible] = useState(() => skeletonsShowing > 0 || Date.now() - skeletonLastShown < 700)
  const [continued] = useState(visible)
  useEffect(() => {
    let shown = false
    const show = () => { shown = true; skeletonsShowing++; setVisible(true) }
    if (visible) show()
    const timer = visible ? 0 : window.setTimeout(show, 400)
    return () => {
      window.clearTimeout(timer)
      if (shown) { skeletonsShowing--; skeletonLastShown = Date.now() }
    }
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const bars = (count: number) => Array.from({ length: count }, (_, index) => <i key={index} className="sk-bar" />)
  return (
    <div className={'skeleton sk-' + variant + (visible ? ' sk-show' : '') + (continued ? ' sk-instant' : '')} role="status" aria-busy="true" aria-live="polite">
      <span className="sr-only">{label}</span>
      {variant === 'lines' && bars(3)}
      {(variant === 'page') && <div className="sk-title"><i className="sk-bar" /><i className="sk-bar" /></div>}
      {(variant === 'cards' || variant === 'page' || variant === 'dashboard') && <div className={'sk-cards' + (variant === 'dashboard' ? ' sk-six' : '')}>{Array.from({ length: variant === 'dashboard' ? 6 : 4 }, (_, index) => <div key={index} className="sk-card"><i className="sk-bar" /><i className="sk-bar" /></div>)}</div>}
      {variant === 'dashboard' && <div className="sk-panels"><div className="sk-table">{bars(1)}{bars(1)}{bars(1)}</div><div className="sk-table">{bars(1)}{bars(1)}{bars(1)}</div></div>}
      {(variant === 'table' || variant === 'page') && <div className="sk-table">
        <div className="sk-row sk-head">{bars(4)}</div>
        {Array.from({ length: 6 }, (_, row) => <div key={row} className="sk-row">{bars(4)}</div>)}
      </div>}
    </div>
  )
}
export function DirtyFormGuard({ dirty }: { dirty: boolean }) {
  const blocker = useBlocker(dirty)
  useEffect(() => {
    if (!dirty) return
    const guard = (event: BeforeUnloadEvent) => {
      event.preventDefault()
      event.returnValue = ''
    }
    window.addEventListener('beforeunload', guard)
    return () => window.removeEventListener('beforeunload', guard)
  }, [dirty])
  if (blocker.state !== 'blocked') return null
  return (
    <Modal title="Leave this form?" onClose={blocker.reset}>
      <p>Your unsaved changes will be lost.</p>
      <div className="actions">
        <Button onClick={blocker.reset}>Keep editing</Button>
        <Button variant="danger" onClick={blocker.proceed}>
          Leave without saving
        </Button>
      </div>
    </Modal>
  )
}
export function Field({ label, children, error }: { label: string; children: ReactNode; error?: string }) {
  return (
    <label className="field">
      <span>{label}</span>
      {children}
      {error && <small role="alert">{error}</small>}
    </label>
  )
}
export function Modal({
  title,
  onClose,
  children,
  editor = false,
}: {
  title: string
  onClose: () => void
  children: ReactNode
  editor?: boolean
}) {
  const id = useId()
  const ref = useRef<HTMLDialogElement>(null)
  useEffect(() => {
    const dialog = ref.current
    const previous = document.activeElement
    dialog?.showModal()
    return () => {
      dialog?.close()
      if (previous instanceof HTMLElement && previous.isConnected) previous.focus()
    }
  }, [])
  return (
    <dialog
      ref={ref}
      aria-labelledby={id}
        className={editor ? 'modal record-editor' : 'modal'}
      onCancel={(event) => {
        event.preventDefault()
        onClose()
      }}
      onClick={(event) => {
        if (event.target === event.currentTarget) {
          const r = event.currentTarget.getBoundingClientRect()
          if (
            event.clientX < r.left ||
            event.clientX > r.right ||
            event.clientY < r.top ||
            event.clientY > r.bottom
          )
            onClose()
        }
      }}
    >
      <header>
        <h2 id={id}>{title}</h2>
        <IconButton label="Close dialog" onClick={onClose}>
          <X />
        </IconButton>
      </header>
      {children}
    </dialog>
  )
}
export function Select({
  label,
  value,
  items,
  onChange,
}: {
  label: string
  value: string
  items: { value: string; label: string }[]
  onChange: (value: string) => void
}) {
  return (
    <label className="select-wrap">
      <span className="sr-only">{label}</span>
      <select value={value} onChange={(e) => onChange(e.target.value)}>
        {items.map((x) => (
          <option key={x.value} value={x.value}>
            {x.label}
          </option>
        ))}
      </select>
      <ChevronDown aria-hidden="true" />
    </label>
  )
}
export function Tabs<T extends string>({
  label,
  tabs,
  value,
  onChange,
}: {
  label: string
  tabs: { id: T; label: string }[]
  value: T
  onChange: (id: T) => void
}) {
  return (
    <div className="tabs" role="group" aria-label={label}>
      {tabs.map((tab) => (
        <button type="button" key={tab.id} aria-pressed={value === tab.id} onClick={() => onChange(tab.id)}>
          {tab.label}
        </button>
      ))}
    </div>
  )
}
