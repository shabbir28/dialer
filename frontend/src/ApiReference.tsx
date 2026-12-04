import { useEffect, useRef, useState, type ComponentProps } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, BookOpen, ChevronDown, ChevronRight, Code2, ExternalLink, KeyRound, Menu, RefreshCw, Search } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { Authentication, GettingStarted } from './api-reference/GuidePages'
import { Method, OperationPage, type Credentials } from './api-reference/OperationPage'
import { keyGroupOrder, operationList, specPath, type ApiDocument, type Entry } from './api-reference/spec'
import './api-reference/api-reference.css'
import { EmptyState, ErrorState, Skeleton, ThemeButton } from './ui'

type History = ComponentProps<typeof OperationPage>['history']

export default function ApiReference() {
  const [params] = useSearchParams()
  const [search, setSearch] = useState('')
  const [open, setOpen] = useState<Record<string, boolean>>({})
  const [menu, setMenu] = useState(false)
  // The key stays in memory only; it is gone when the page is left or reloaded.
  const [credentials, setCredentials] = useState<Credentials>({ header: 'X-API-Key', key: '' })
  const [history, setHistory] = useState<Record<string, History>>({})
  const filter = useRef<HTMLInputElement>(null)
  useEffect(() => {
    window.document.title = 'API Reference · Custom Dialer'
    window.document.documentElement.dataset.theme = localStorage.getItem('dialer.theme') === 'light' ? 'light' : 'dark'
    const shortcut = (event: KeyboardEvent) => {
      if (!(event.ctrlKey || event.metaKey) || (event.key !== 'k' && event.key !== '/')) return
      event.preventDefault()
      setMenu(true)
      requestAnimationFrame(() => filter.current?.focus())
    }
    window.addEventListener('keydown', shortcut)
    return () => window.removeEventListener('keydown', shortcut)
  }, [])
  useEffect(() => {
    setMenu(false)
    window.scrollTo(0, 0)
  }, [params])
  const specification = useQuery({
    queryKey: ['public-openapi'],
    queryFn: async ({ signal }) => {
      const result = await fetch(specPath, { credentials: 'omit', signal })
      if (!result.ok) throw new Error('The API specification could not be loaded.')
      const document: ApiDocument = await result.json()
      if (!document.openapi?.startsWith('3.') || !document.paths || !document.info || !document.components)
        throw new Error('The API specification is invalid.')
      return document
    },
  })
  const document = specification.data
  const operations = document ? operationList(document) : []
  const rank = (entry: Entry) => {
    const place = entry.auth === 'API key' ? keyGroupOrder.indexOf(entry.group) : -1
    return place < 0 ? keyGroupOrder.length : place
  }
  const ordered = [...operations].sort((a, b) =>
    Number(a.auth !== 'API key') - Number(b.auth !== 'API key') || rank(a) - rank(b) || a.group.localeCompare(b.group))
  const selected = ordered.find((entry) => entry.id === params.get('operation'))
  const doc = selected ? '' : params.get('doc') === 'authentication' ? 'authentication' : 'getting-started'
  const index = selected ? ordered.indexOf(selected) : -1
  const terms = search.toLowerCase().trim().split(/\s+/).filter(Boolean)
  const matches = ordered.filter((entry) => {
    const text = [entry.method, entry.path, entry.title, entry.permission, entry.group, entry.auth].join(' ').toLowerCase()
    return terms.every((term) => text.includes(term))
  })
  const section = (label: string, entries: Entry[]) => {
    const groups = new Map<string, Entry[]>()
    for (const entry of entries) groups.set(entry.group, [...(groups.get(entry.group) ?? []), entry])
    return entries.length > 0 && (
      <>
        <h2>{label}</h2>
        {Array.from(groups, ([group, list]) => {
          const id = label + group
          const expanded = terms.length > 0 || (open[id] ?? (selected ? list.includes(selected) : id === 'Call-Control APICalls'))
          return (
            <div key={id}>
              <button type="button" className="docs-folder" aria-expanded={expanded} onClick={() => setOpen({ ...open, [id]: !expanded })}>
                {group}{expanded ? <ChevronDown size={15} aria-hidden="true" /> : <ChevronRight size={15} aria-hidden="true" />}
              </button>
              {expanded && list.map((entry) => (
                <Link key={entry.id} className="docs-item docs-child" to={'?operation=' + encodeURIComponent(entry.id)}
                  aria-current={selected === entry ? 'page' : undefined}>
                  <span>{entry.title}</span><Method method={entry.method} />
                </Link>
              ))}
            </div>
          )
        })}
      </>
    )
  }

  return (
    <div className="docs">
      <header className="docs-top">
        <button type="button" className="docs-icon docs-menu" aria-label="Show documentation menu" aria-expanded={menu} onClick={() => setMenu(!menu)}><Menu size={18} aria-hidden="true" /></button>
        <Link className="docs-brand" to="/"><span><BookOpen size={17} aria-hidden="true" /></span><b>Custom Dialer</b></Link>
        <small>{document ? 'v' + document.info.version : ''}</small>
        <nav aria-label="Documentation sections">
          <Link to="?doc=getting-started" aria-current={doc ? 'page' : undefined}><BookOpen size={15} aria-hidden="true" /> Guides</Link>
          <Link to="?operation=keyGetCalls" aria-current={selected ? 'page' : undefined}><Code2 size={15} aria-hidden="true" /> API Reference</Link>
        </nav>
        <div className="docs-actions">
          <button type="button" className="docs-button docs-search" onClick={() => { setMenu(true); requestAnimationFrame(() => filter.current?.focus()) }}>
            <Search size={14} aria-hidden="true" /> Search <kbd>CTRL-K</kbd>
          </button>
          <Link className="docs-button" to="/admin/api-keys"><ArrowLeft size={14} aria-hidden="true" /> API keys</Link>
          <button type="button" className="docs-button" onClick={() => void specification.refetch()} disabled={specification.isFetching}><RefreshCw size={14} aria-hidden="true" /> Refresh</button>
          <Link className="docs-primary" to="/admin/api-keys?create=1"><KeyRound size={14} aria-hidden="true" /> Create key</Link>
          <a className="docs-button" href={specPath}>OpenAPI JSON <ExternalLink size={13} aria-hidden="true" /></a>
          <ThemeButton />
        </div>
      </header>
      <div className="docs-layout">
        <nav className={'docs-side' + (menu ? ' is-open' : '')} aria-label="API operations">
          <label className="docs-filter">
            <Search size={14} aria-hidden="true" />
            <input ref={filter} type="search" aria-label="Search API operations" placeholder="Filter" value={search} onChange={(e) => setSearch(e.target.value)} />
            <kbd>CTRL-/</kbd>
          </label>
          <h2>Documentation</h2>
          <Link className="docs-item" to="?doc=getting-started" aria-current={doc === 'getting-started' ? 'page' : undefined}><span><BookOpen size={15} aria-hidden="true" /> Getting Started</span></Link>
          <Link className="docs-item" to="?doc=authentication" aria-current={doc === 'authentication' ? 'page' : undefined}><span><KeyRound size={15} aria-hidden="true" /> Authentication</span></Link>
          {section('Call-Control API', matches.filter((entry) => entry.auth === 'API key'))}
          {section('Application API', matches.filter((entry) => entry.auth !== 'API key'))}
          {document && !matches.length && <p className="docs-muted">No matching operations.</p>}
        </nav>
        <main className="docs-main">
          {specification.isPending ? <Skeleton label="Loading API specification" />
            : specification.isError ? <ErrorState message={specification.error.message} retry={() => void specification.refetch()} />
            : selected && document ? <OperationPage key={selected.id} document={document} entry={selected}
              previous={ordered[index - 1]} next={ordered[index + 1]} credentials={credentials} onCredentials={setCredentials}
              history={history[selected.id] ?? []}
              onResult={(result) => setHistory((all) => ({ ...all, [selected.id]: [result, ...(all[selected.id] ?? [])].slice(0, 20) }))} />
            : doc === 'authentication' ? <Authentication />
            : document ? <GettingStarted endpoints={ordered.filter((entry) => entry.permission)} />
            : <EmptyState title="No documentation" />}
        </main>
      </div>
    </div>
  )
}
