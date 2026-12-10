import { Suspense, useEffect, useState, type ComponentType } from 'react'
import { Link } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, Monitor } from 'lucide-react'
import { Button, ErrorState, Field, PageHeader, Skeleton } from '../../ui'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { vicidialMenu, type MenuLink } from './menu'
import './vicidial.css'

const ADDRESS = /^https?:\/\/[^@/\s]+(\/[^\s]*)?$/i

function ServerLink() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const path = '/api/v1/organizations/' + orgId + '/vicidial-link'
  const link = useQuery({ queryKey: ['vicidial-link', orgId], enabled: !!orgId,
    queryFn: ({ signal }) => apiRequest<{ url: string | null }>(path, { signal }).then(response => response.data.url) })
  const canManage = session?.permissions.includes('leads.manage') === true
  const [draft, setDraft] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [embedded, setEmbedded] = useState(false)
  useEffect(() => { if (link.isSuccess) setDraft(link.data ?? '') }, [link.isSuccess, link.data])
  const url = link.data ?? null
  const blocked = !!url && url.startsWith('http://') && window.location.protocol === 'https:'

  async function save(next: string | null) {
    if (next !== null && !ADDRESS.test(next)) { setError('Enter a full address such as https://dial.example.com/vicidial/admin.php. Do not put a username or password in it.'); return }
    setSaving(true); setError('')
    try {
      await apiRequest(path, { method: 'PUT', body: JSON.stringify({ url: next }) })
      await cache.invalidateQueries({ queryKey: ['vicidial-link', orgId] })
      setEmbedded(false)
      notify(next ? 'VICIdial address saved' : 'VICIdial address removed')
    } catch (cause) {
      setError(cause instanceof ApiError && cause.fields.url ? cause.fields.url : cause instanceof Error ? cause.message : 'Could not save the address')
    } finally { setSaving(false) }
  }

  return <div className="vici-page">
    <PageHeader title="VICIdial" description="Open your VICIdial admin from here. Sign in there with your own VICIdial account.">
      {url && <a className="btn btn-primary" href={url} target="_blank" rel="noopener noreferrer"><ExternalLink size={16} /> Open VICIdial</a>}
      {url && !blocked && <Button onClick={() => setEmbedded(value => !value)}><Monitor size={16} /> {embedded ? 'Hide here' : 'Show here'}</Button>}
    </PageHeader>
    {link.isPending ? <Skeleton variant="lines" /> : link.isError ? <ErrorState message={link.error.message} retry={() => void link.refetch()} /> : <>
      <section className="panel vici-card">
        <h2>VICIdial address</h2>
        {canManage ? <form onSubmit={(event) => { event.preventDefault(); void save(draft.trim() === '' ? null : draft.trim()) }}>
          <Field label="Admin address">
            <input type="url" inputMode="url" maxLength={300} value={draft} placeholder="https://dial.example.com/vicidial/admin.php"
              onChange={(event) => { setDraft(event.target.value); setError('') }} disabled={saving} />
          </Field>
          {error && <p role="alert">{error}</p>}
          <div className="vici-actions">
            <Button type="submit" variant="primary" disabled={saving || draft.trim() === (url ?? '')}>{saving ? 'Saving…' : 'Save address'}</Button>
            {url && <Button disabled={saving} onClick={() => void save(null)}>Remove</Button>}
          </div>
        </form> : <p>{url ?? 'No address has been set. Ask an administrator to add it.'}</p>}
        <p className="vici-note">Only the address is stored. VICIdial passwords are never saved here, so you sign in on the VICIdial page yourself.</p>
      </section>
      {url && blocked && <p className="vici-warn" role="status">This VICIdial address starts with http://, so the browser will not show it inside this page. Use “Open VICIdial”, or move VICIdial to https://.</p>}
      {url && embedded && !blocked && <section className="vici-frame">
        <iframe title="VICIdial" src={url} referrerPolicy="no-referrer" sandbox="allow-same-origin allow-scripts allow-forms allow-popups" />
        <p className="vici-note">If this stays blank, your VICIdial server does not allow being shown inside another page. Use “Open VICIdial” instead.</p>
      </section>}
    </>}
  </div>
}

type Registry = Record<string, { Component: ComponentType; permission?: string }>

/** Shows the page behind a menu link inside the VICIdial frame; pages that live outside the module list open in the main app. */
function Body({ link, registry }: { link: MenuLink; registry: Registry | null }) {
  const { session } = useWorkspace()
  if (link.path === '/vicidial-link') return <ServerLink />
  if (!registry) return <Skeleton variant="table" />
  const page = registry[link.path]
  if (!page) return <p className="vd-open">This page is part of the main app. <Link to={'/admin' + link.path}>Open {link.label}</Link></p>
  if (page.permission && !session?.permissions.includes(page.permission)) return <ErrorState message="You do not have access to this page." />
  return <Suspense fallback={<Skeleton variant="table" />}><page.Component /></Suspense>
}

function VicidialAdmin() {
  const [section, setSection] = useState('home')
  const [active, setActive] = useState<MenuLink | null>(null)
  const [registry, setRegistry] = useState<Registry | null>(null)
  useEffect(() => {
    let live = true
    void import('../../workspace-pages').then(({ modulePages }) => {
      if (live) setRegistry(Object.fromEntries(modulePages.filter(page => page.path !== '/vicidial').map(page => [page.path, { Component: page.Component, permission: page.permission }])))
    })
    return () => { live = false }
  }, [])
  const current = vicidialMenu.find(item => item.id === section)
  const pick = (id: string) => { setSection(id); setActive(null) }
  return <div className="vd">
    <header className="vd-bar">
      <button type="button" className="vd-brand" onClick={() => pick('home')}>VICIdial <small>Administration</small></button>
      <nav className="vd-menu" aria-label="VICIdial sections">
        <button type="button" aria-current={section === 'home' ? 'page' : undefined} onClick={() => pick('home')}>Home</button>
        {vicidialMenu.map(item => <button key={item.id} type="button" aria-current={section === item.id ? 'page' : undefined} onClick={() => pick(item.id)}>{item.label}</button>)}
      </nav>
    </header>
    <div className="vd-body">
      <aside className="vd-side" aria-label={current ? current.label + ' links' : 'Sections'}>
        <h2>{current?.label ?? 'Home'}</h2>
        <ul>
          {(current?.links ?? vicidialMenu.map(item => ({ label: item.label, path: item.id }))).map((link, index) => <li key={link.label + index}>
            <button type="button" aria-current={active?.label === link.label ? 'page' : undefined}
              onClick={() => current ? setActive(link) : pick(link.path)}>{link.label}</button>
          </li>)}
        </ul>
      </aside>
      <main className="vd-main">
        {active ? <>
          <h1 className="vd-title">{active.label}</h1>
          <div className="vd-content"><Body key={active.label} link={active} registry={registry} /></div>
        </> : <>
          <h1 className="vd-title">{current ? current.label : 'Administration'}</h1>
          <div className="vd-grid">
            {(current ? [current] : vicidialMenu).map(item => <section key={item.id} className="vd-card">
              <h2><button type="button" onClick={() => pick(item.id)}>{item.label}</button></h2>
              <ul>{item.links.map((link, index) => <li key={link.label + index}><button type="button" onClick={() => { setSection(item.id); setActive(link) }}>{link.label}</button></li>)}</ul>
            </section>)}
          </div>
        </>}
      </main>
    </div>
  </div>
}

export default [
  { path: '/vicidial', title: 'VICIdial', group: 'VICIdial', icon: Monitor, authenticated: true, permission: 'leads.read', requiresOrg: true, Component: VicidialAdmin },
] satisfies WorkspacePage[]
