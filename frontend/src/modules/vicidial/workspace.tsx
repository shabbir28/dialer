import { lazy, Suspense, useEffect, useState, type ComponentType } from 'react'
import { Link } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { BarChart3, Cog, ExternalLink, Filter, List, ListChecks, Megaphone, Monitor, PhoneIncoming, ScrollText, UserCog, Users, UsersRound, type LucideIcon } from 'lucide-react'
import { Button, ErrorState, Field, PageHeader, Skeleton } from '../../ui'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import { reportColumns, vicidialMenu, type MenuLink, type MenuSection } from './menu'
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

const UsersPage = lazy(() => import('../../identity').then(module => ({ default: module.UsersPage })))

type Registry = Record<string, { Component: ComponentType; permission?: string }>

const icons: Record<string, LucideIcon> = {
  reports: BarChart3, users: Users, campaigns: Megaphone, lists: List, scripts: ScrollText, filters: Filter,
  inbound: PhoneIncoming, groups: UsersRound, remote: UserCog, admin: Cog,
}

/** Shows the page behind a menu link inside the VICIdial frame; pages that live outside the module list open in the main app. */
function Body({ path, label, registry }: { path: string; label: string; registry: Registry | null }) {
  const { session } = useWorkspace()
  if (path === '/vicidial-link') return <ServerLink />
  if (path === '/identity/users') return session?.permissions.includes('identity.users.read') ? <Suspense fallback={<Skeleton variant="table" />}><UsersPage /></Suspense> : <ErrorState message="You do not have access to this page." />
  if (!registry) return <Skeleton variant="table" />
  const page = registry[path]
  if (!page) return <p className="vd-note">This page is part of the main app. <Link to={'/admin' + path}>Open {label}</Link></p>
  if (page.permission && !session?.permissions.includes(page.permission)) return <ErrorState message="You do not have access to this page." />
  return <Suspense fallback={<Skeleton variant="table" />}><page.Component /></Suspense>
}

function Clock() {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => { const timer = window.setInterval(() => setNow(new Date()), 1000); return () => window.clearInterval(timer) }, [])
  const date = now.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
  return <time>{date} {now.toLocaleTimeString('en-US', { hour12: true })}</time>
}

type Open = { label: string; path?: string; section: string } | null

function VicidialAdmin() {
  const { session } = useWorkspace()
  const [section, setSection] = useState('reports')
  const [open, setOpen] = useState<Open>(null)
  const [registry, setRegistry] = useState<Registry | null>(null)
  useEffect(() => {
    let live = true
    void import('../../workspace-pages').then(({ modulePages }) => {
      if (live) setRegistry(Object.fromEntries(modulePages.filter(page => page.path !== '/vicidial').map(page => [page.path, { Component: page.Component, permission: page.permission }])))
    })
    return () => { live = false }
  }, [])
  const current: MenuSection = vicidialMenu.find(item => item.id === section) ?? vicidialMenu[0]!
  const Icon = icons[current.id] ?? List
  const go = (id: string) => { setSection(id); setOpen(null) }
  const openLink = (link: MenuLink | { label: string; path?: string }) => setOpen({ label: link.label, path: link.path, section })

  return <div className="vd">
    <aside className="vd-side">
      <button type="button" className="vd-logo" onClick={() => go('reports')} aria-label="VICIdial administration home"><b>VICI</b>dial</button>
      <h2>ADMINISTRATION</h2>
      <nav aria-label="VICIdial sections">
        {vicidialMenu.map(item => { const ItemIcon = icons[item.id] ?? ListChecks
          return <button key={item.id} type="button" aria-current={section === item.id ? 'page' : undefined} onClick={() => go(item.id)}><ItemIcon size={14} aria-hidden="true" />{item.label}</button> })}
      </nav>
      <footer>VICIdial-style view<br />of this workspace<br />Dialvora</footer>
    </aside>
    <div className="vd-right">
      <div className="vd-top"><span><button type="button" onClick={() => go('reports')}>HOME</button> | {session?.name ?? 'Guest'}</span><Clock /></div>
      <main className="vd-main">
        <h1 className="vd-head"><Icon size={34} aria-hidden="true" /><span>{open ? open.label : current.title}{!open && current.id === 'reports' && <small> (System Summary)</small>}</span></h1>
        {open && <p className="vd-subnav">
          {current.links.map((link, index) => <span key={link.label + index}>{index > 0 && ' | '}
            <button type="button" aria-current={open.label === link.label ? 'page' : undefined} onClick={() => openLink(link)}>{link.label}</button></span>)}
        </p>}
        {open ? (open.path ? <div className="vd-content"><Body key={open.label} path={open.path} label={open.label} registry={registry} /></div>
          : <p className="vd-note" role="status">“{open.label}” is not available in this workspace yet. The reports that are available are linked on this page.</p>)
        : current.id === 'reports' ? <div className="vd-cols">
          {reportColumns.map((column, index) => <div key={index}>
            {column.map(group => <section key={group.heading}>
              <h2>{group.heading}</h2>
              <ul>{group.reports.map((report, position) => <li key={report.label + position}><button type="button" onClick={() => openLink(report)}>{report.label}</button></li>)}</ul>
            </section>)}
          </div>)}
        </div> : <section className="vd-cols one"><div><ul>{current.links.map((link, index) => <li key={link.label + index}><button type="button" onClick={() => openLink(link)}>{link.label}</button></li>)}</ul></div></section>}
      </main>
    </div>
  </div>
}

export default [
  { path: '/vicidial', title: 'VICIdial', group: 'VICIdial', icon: Monitor, authenticated: true, permission: 'leads.read', requiresOrg: true, Component: VicidialAdmin },
] satisfies WorkspacePage[]
