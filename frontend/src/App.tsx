import { Fragment, lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import {
  createBrowserRouter,
  Link,
  Navigate,
  NavLink,
  Route,
  RouterProvider,
  Routes,
  useLocation,
  useNavigate,
} from 'react-router-dom'
import { PageBoundary, ReloadOnStaleBuild } from './ReloadOnStaleBuild'
import {
  Activity,
  Bell,
  Building2,
  Check,
  ChevronRight,
  FolderOpen,
  LayoutDashboard,
  LogIn,
  LogOut,
  Menu,
  PanelLeftClose,
  PanelLeftOpen,
  Search,
  ShieldCheck,
  Users,
  X,
} from 'lucide-react'
import {
  AuthLayout,
  AgentLayout,
  SupervisorLayout,
  ConsoleFrame,
} from './ContactCenterLayouts'
import { Headset, RadioTower, UserRound } from 'lucide-react'

import { EmptyState, ErrorState, IconButton, Modal, Skeleton, ThemeButton } from './ui'
import { WorkspaceProvider } from './WorkspaceProvider'
import { useWorkspace } from './workspace-context'
import { isCustomRole, platformRoleLabel, roleAllowsPage, teamLeadPages, type SessionUser, type WorkspacePage } from './workspace-types'
import { managementMenu, menuLabels, sidebarLinks } from './management-navigation'
import { Avatar, Indicator } from '@mantine/core'
import { IconUser } from '@tabler/icons-react'
import { BrandMark } from './BrandMark'
import { DestinationIcon, GroupIcon } from './navigation-icons'
import { AdminHub, SettingsHub } from './modules/settings-hub/SettingsHub'
import './design-system.css'
import './styles.css'
import './operations.css'
import './command-center.css'
import './workspace-design.css'
import './reference-theme.css'
import './topbar.css'
import './mode-switch.css'
import { setAppMode, useAppMode } from './app-mode'
import './sidebar.css'
import './ref-theme.css'
import './sign-in.css'
import './brand-theme.css'
import './ui-refresh.css'
import './button-system.css'
import './table-system.css'

const PermittedModules = lazy(async () => {
  const { modulePages } = await import('./workspace-pages')
  function Tools() {
    const { session, orgId } = useWorkspace()
    const path = useLocation().pathname.replace(/^\/tools/, '') || '/'
    const available = [...foundationPages, ...modulePages].filter(
      (page) =>
        !['/', '/agent', '/supervisor', '/sign-in'].includes(page.path) &&
        canOpenPage(page, session),
    )
    const selected = available.find((page) => page.path === path)
    return (
      <ConsoleFrame name="Contact center tools" requiresOrg={false}>
        {path === '/' ? (
          <>
            <h1>Permitted modules</h1>
            {Object.entries(directorySections(available)).map(([group, paths]) => {
              const links = paths
                .map((path) => available.find((page) => page.path === path))
                .filter((page) => page !== undefined)
              return (
                links.length > 0 && (
                  <section key={group} className="mt-6">
                    <h2>{group}</h2>
                    <div className="tool-directory">
                      {links.map((page) => (
                        <Link key={page.path} to={'/tools' + page.path}>
                          <DestinationIcon path={page.path} fallback={page.icon} />
                          {page.title}
                        </Link>
                      ))}
                    </div>
                  </section>
                )
              )
            })}
          </>
        ) : selected ? (
          <Shielded
            key={`${session?.id}-${selected.path}-${selected.requiresOrg ? orgId : 'platform'}`}
            page={selected}
          />
        ) : (
          <ErrorState message="You do not have access to this module." />
        )}
      </ConsoleFrame>
    )
  }
  return { default: Tools }
})
const LoginPage = lazy(() => import('./identity').then((module) => ({ default: module.LoginPage })))
const Overview = lazy(() => import('./Overview'))
const FoundationConsole = lazy(() => import('./FoundationConsole'))
const AgentPortal = lazy(() => import('./modules/agents/AgentPortal'))
const ApiReference = lazy(() => import('./ApiReference'))
const AccessPage = lazy(() => import('./identity').then((module) => ({ default: module.AccessPage })))
const AuditPage = lazy(() => import('./identity').then((module) => ({ default: module.AuditPage })))
const UsersModule = lazy(() => import('./modules/users/UsersModule').then((module) => ({ default: module.UsersModule })))
const publicPaths = new Set(['/lab', '/sign-in', '/foundation'])
const foundationPages: WorkspacePage[] = [
  { path: '/', title: 'Overview', group: 'Workspace', icon: LayoutDashboard, Component: Overview },
  {
    path: '/foundation',
    title: 'System health',
    group: 'Workspace',
    icon: Activity,
    Component: FoundationConsole,
  },
  {
    path: '/agent',
    title: 'Agent Screen (Simulation)',
    group: 'Users',
    icon: Headset,
    permission: 'agents.read',
    Component: AgentLayout,
  },
  {
    path: '/supervisor',
    title: 'Supervisor console',
    group: 'Real-time monitoring',
    icon: RadioTower,
    permission: 'monitoring.read',
    Component: SupervisorLayout,
  },

  { path: '/sign-in', title: 'Sign in', group: 'Account', icon: LogIn, Component: LoginPage },
  {
    path: '/access',
    title: 'My Access',
    group: 'Administration',
    icon: UserRound,
    authenticated: true,
    Component: AccessPage,
  },
  {
    path: '/identity/users',
    title: 'Users',
    group: 'Administration',
    icon: Users,
    permission: 'identity.users.read',
    // The VICIdial user screens: list, add, copy, search and modify.
    Component: UsersModule,
  },
  {
    path: '/identity/audit',
    title: 'Admin Change Log',
    group: 'Administration',
    icon: ShieldCheck,
    permission: 'identity.audit.read',
    Component: AuditPage,
  },
]
const sections: Record<string, string[]> = {
  Dashboard: ['/'],
  'Live Monitoring': ['/monitoring', '/supervisor'],
  Campaigns: ['/campaigns', '/campaigns/settings', '/dialing', '/dial-settings', '/dispositions'],
  Agents: ['/agents', '/agent', '/callbacks'],
  Users: ['/identity/users'],
  'User Groups': ['/organizations', '/organization-structure'],
  Lists: ['/leads', '/compliance'],
  Inbound: ['/inbound', '/routing'],
  Scripts: ['/scripts'],
  Reports: ['/reports', '/call-history'],
  Recordings: ['/recordings'],
  Admin: [
    '/carriers',
    '/carriers/settings',
    '/phones',
    '/servers',
    '/provider',
    '/system',
    '/foundation',
    '/integrations',
    '/billing',
    '/identity/audit',
  ],
  Account: ['/access', '/sign-in'],
}
const railCaptions: Record<string, string> = {
  Dashboard: 'Workspace', Campaigns: 'Campaign operations', Outbound: 'Telephony', Access: 'Administration',
}
function sectionOf(page: WorkspacePage) {
  return managementMenu.find(group => group.links.some(([path]) => path === page.path))?.name
    ?? Object.keys(sections).find((group) => sections[group]?.includes(page.path)) ?? page.group
}
function canOpenPage(page: WorkspacePage, session: SessionUser | null) {
  if (session?.role === 'team_lead' && !teamLeadPages.includes(page.path)) return false
  if (!roleAllowsPage(session, page.path)) return false
  const settings = sectionOf(page) === 'Settings' && !['/disposition-codes', '/softphone'].includes(page.path)
  return (!page.permission || session?.permissions.includes(page.permission)) &&
    (!settings || session?.permissions.includes('settings.read'))
}
function directorySections(pages: WorkspacePage[]) {
  return pages.reduce<Record<string, string[]>>((groups, page) => {
    (groups[sectionOf(page)] ??= []).push(page.path)
    return groups
  }, {})
}
const cache = new QueryClient({
  defaultOptions: {
    queries: { retry: false, staleTime: 15000, refetchOnWindowFocus: false },
    mutations: { retry: false },
  },
})
function Shielded({ page }: { page: WorkspacePage }) {
  const {
    session,
    sessionLoading,
    sessionError,
    refreshSession,
    orgId,
    directoryState,
    refreshOrganizations,
  } = useWorkspace()
  if (page.authenticated || page.permission || page.requiresOrg) {
    if (sessionLoading) return <Skeleton label="Checking session" />
    if (sessionError)
      return (
        <ErrorState
          message="The local identity service is unavailable."
          retry={() => void refreshSession()}
        />
      )
    if (!session) return <Navigate to="/sign-in" replace state={{ next: page.path }} />
    if (!canOpenPage(page, session))
      return <ErrorState message="You do not have permission to open this page." />
    if (page.requiresOrg && directoryState === 'error')
      return (
        <ErrorState
          message="Organization memberships could not be loaded."
          retry={() => void refreshOrganizations()}
        />
      )
    if (page.requiresOrg && orgId === null && directoryState === 'loading')
      return <Skeleton label="Loading memberships" />
    if (page.requiresOrg && orgId === null)
      return (
        <EmptyState title="Select an organization">
          This page requires an active organization membership.
        </EmptyState>
      )
  }
  return (
    <Suspense fallback={<Skeleton label="Loading page" variant={page.path === '/admin/dashboard' || page.path === '/' ? 'dashboard' : 'table'} />}>
      <page.Component />
    </Suspense>
  )
}
function WorkspaceBoot() {
  const widths = ['w80', 'w60', 'w70', 'w50', 'w80', 'w60', 'w70', 'w50']
  return (
    <div className="workspace-boot" role="status" aria-busy="true">
      <span className="sr-only">Loading workspace…</span>
      <aside className="wb-side">
        <i className="wb-logo" />
        {widths.map((width, index) => <div key={index} className="wb-item"><i className="wb-dot" /><i className={'wb-bar ' + width} /></div>)}
      </aside>
      <div className="wb-main">
        <div className="wb-top"><i className="wb-search" /><i className="wb-spacer" /><i className="wb-round" /><i className="wb-round" /><i className="wb-round" /></div>
        <main className="wb-body">
          <div className="wb-head"><i className="wb-bar tall" /><i className="wb-bar w40" /></div>
          <div className="wb-cards">{[0, 1, 2, 3, 4, 5].map(index => <div key={index} className="wb-card"><i className="wb-dot" /><i className="wb-bar w60" /><i className="wb-bar w40" /></div>)}</div>
          <div className="wb-table">{[0, 1, 2, 3, 4, 5].map(index => <div key={index} className="wb-row"><i className="wb-bar w80" /><i className="wb-bar w60" /><i className="wb-bar w70" /><i className="wb-bar w50" /></div>)}</div>
        </main>
      </div>
    </div>
  )
}
function WorkspaceApp() {
  useEffect(() => {
    document.documentElement.dataset.theme =
      localStorage.getItem('dialer.theme') === 'light' ? 'light' : 'dark'
  }, [])
  const pathname = useLocation().pathname
  const protectedRoute = !publicPaths.has(pathname)
  const [alerts, setAlerts] = useState<{ id: number; message: string }[]>([])
  const [toast, setToast] = useState('')
  const counter = useRef(0)
  const notify = useCallback((message: string) => {
    const id = ++counter.current
    setAlerts((old) => [{ id, message }, ...old].slice(0, 25))
    setToast(message)
  }, [])
  useEffect(() => {
    if (!toast) return
    const t = setTimeout(() => setToast(''), 4500)
    return () => clearTimeout(t)
  }, [toast])
  return (
    <WorkspaceProvider protectedRoute={protectedRoute} notify={notify}>
      <ProductLayout
        alerts={alerts}
        clearAlerts={() => setAlerts([])}
        toast={toast}
        dismissToast={() => setToast('')}
      />
    </WorkspaceProvider>
  )
}
function ProductLayout(props: Parameters<typeof AdminLayout>[0]) {
  const { pathname: path, search } = useLocation()
  const { session, sessionLoading, sessionError, refreshSession, networkDenied, directoryState, orgId } = useWorkspace()
  if (networkDenied) return <AuthLayout><ErrorState message="This network is restricted. Ask a Super Admin to allow your IP address." retry={() => void refreshSession()} /></AuthLayout>
  if (path === '/sign-in')
    return (
      <AuthLayout>
        <Suspense fallback={<Skeleton />}>
          <LoginPage />
        </Suspense>
      </AuthLayout>
    )
  if (session && (path === '/lab' || path === '/foundation') && session.role !== 'super_admin')
    return <Navigate replace to={path === '/foundation' ? '/tools/foundation' : '/'} />
  if (path !== '/foundation' && path !== '/lab') {
    // One loader for the whole start-up: the session and the organization list both finish before any page mounts,
    // so the page is not mounted, replaced and loaded again when the organization arrives.
    if (sessionLoading || (session && orgId === null && directoryState === 'loading')) return <WorkspaceBoot />
    if (sessionError)
      return (
        <AuthLayout>
          <ErrorState message="The sign-in service is unavailable." retry={() => void refreshSession()} />
        </AuthLayout>
      )
    if (!session) return <Navigate to="/sign-in" replace state={{ next: path + search }} />
    if (session.role === 'agent') {
      return path === '/agent' ? (
        <Suspense fallback={<Skeleton />}>
          <AgentPortal />
          {props.toast && <div className="toast" role="status">{props.toast}</div>}
        </Suspense>
      ) : <Navigate replace to="/agent" />
    }
    const management = session.permissions.includes('identity.users.read')
    // A reviewer (QA) works in the tools area; the Agent screen is only a practice console.
    const memberHome = session.permissions.includes('agents.read') && !session.permissions.includes('qa.review') ? '/agent' : '/tools'
    const home = management ? '/admin/dashboard' : session.restricted_access ? '/supervisor' : memberHome
    // A custom role with extra permissions navigates like everyone else; one with only the Softphone stays on it.
    const softphoneOnly = session.permissions.every(item => item === 'softphone.read')
    if (isCustomRole(session.role) && softphoneOnly && path !== '/tools/softphone') return <Navigate replace to="/tools/softphone" />
    if (management && (!isCustomRole(session.role) || !softphoneOnly) && path === '/tools/softphone')
      return <Navigate replace to={'/admin/softphone' + search} />
    if (path === '/') return <Navigate replace to={home} />
    if (path === '/agent')
      return session.permissions.includes('agents.read') ? (
        <AgentLayout />
      ) : (
        <ErrorState message="Agent access required." />
      )
    if (path === '/supervisor' || path === '/supervisor/reports') return <SupervisorLayout />
    if (path === '/tools' || path.startsWith('/tools/'))
      return (
        <Suspense fallback={<Skeleton />}>
          <PermittedModules />
          {props.toast && (
            <div className="toast" role="status">
              {props.toast}
            </div>
          )}
        </Suspense>
      )
    if (!management)
      return (
        <Navigate
          replace
          to={path === '/admin/api-keys' ? '/tools/api-keys' + search : path === '/admin' || path.startsWith('/admin/') ? home : '/tools' + path}
        />
      )
  }
  return <AdminLayout {...props} />
}
function AdminLayout({
  alerts,
  clearAlerts,
  toast,
  dismissToast,
}: {
  alerts: { id: number; message: string }[]
  clearAlerts: () => void
  toast: string
  dismissToast: () => void
}) {
  const { session, orgId, organizations, selectOrganization, signOut } =
    useWorkspace()
  const location = useLocation()
  const [collapsed, setCollapsed] = useState(() => localStorage.getItem('dialer.nav') === 'collapsed')
  const [overlay, setOverlay] = useState<null | 'search' | 'alerts' | 'profile' | 'org' | 'nav'>(null)
  const notifRef = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (overlay !== 'alerts') return
    const away = (event: MouseEvent) => { if (!notifRef.current?.contains(event.target as Node)) setOverlay(null) }
    const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') setOverlay(null) }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', escape)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', escape) }
  }, [overlay])
  const [search, setSearch] = useState('')
  const [groupOverrides, setGroupOverrides] = useState<Record<string, boolean>>({})
  const [busy, setBusy] = useState(false)
  const [accountError, setAccountError] = useState('')
  const [featurePages, setFeaturePages] = useState<WorkspacePage[] | null>(null)
  const [loadFailed, setLoadFailed] = useState(false)
  const [loadAttempt, setLoadAttempt] = useState(0)
  const loadFeatures = Boolean(session) || !publicPaths.has(location.pathname)
  useEffect(() => {
    if (!loadFeatures || featurePages) return
    let active = true
    setLoadFailed(false)
    import('./workspace-pages')
      .then((module) => {
        if (active) setFeaturePages(module.modulePages)
      })
      .catch(() => {
        if (active) setLoadFailed(true)
      })
    return () => {
      active = false
    }
  }, [loadFeatures, featurePages, loadAttempt])
  const pages = featurePages ? [...foundationPages, ...featurePages] : foundationPages
  const previousActor = useRef(session?.id)
  useEffect(() => {
    if (previousActor.current !== undefined && previousActor.current !== session?.id) {
      clearAlerts()
      dismissToast()
      setOverlay(null)
    }
    previousActor.current = session?.id
  }, [session?.id, clearAlerts, dismissToast])
  const adminPath = location.pathname.replace(/^\/admin(?=\/|$)/, '').replace(/^\/dashboard$/, '') || '/'
  const page = pages.find((p) => p.path === (adminPath === '/lab' ? '/' : adminPath))
  const href = (p: WorkspacePage) =>
    !session
      ? p.path === '/'
        ? '/lab'
        : p.path
      : ['/agent', '/supervisor'].includes(p.path)
        ? p.path
        : '/admin' + (p.path === '/' ? '/dashboard' : p.path)
  const nav = pages.filter(
    (p) =>
      (p.path !== '/sign-in' || !session) &&
      ((!p.authenticated && !p.permission && !p.requiresOrg) ||
        (session && canOpenPage(p, session))),
  )
  const visibleGroups = session ? managementMenu.filter(group => sidebarLinks(group).some(([path]) => nav.some(p => p.path === path))).map(g => g.name)
    : Object.keys(sections).filter(group => nav.some(p => sections[group]?.includes(p.path)))
  const onSettingsHub = !!session && adminPath === '/settings'
  const onAdminHub = !!session && adminPath === '/administration'
  const title = onSettingsHub ? 'Settings' : onAdminHub ? 'Admin' : (session && page && menuLabels.get(page.path)) || page?.title || 'Page unavailable'
  const mode = useAppMode()
  const navigate = useNavigate()
  const vicidialPage = session ? nav.find(p => p.path === '/vicidial') : undefined
  useEffect(() => {
    // Opening the app in VICIdial mode lands on the VICIdial frame instead of the dashboard.
    if (mode === 'vicidial' && vicidialPage && (adminPath === '/' || adminPath === '/lab')) navigate(href(vicidialPage), { replace: true })
  }, [mode, vicidialPage?.path, adminPath])
  const activeGroup = onSettingsHub ? 'Settings' : onAdminHub ? 'Admin' : page ? sectionOf(page) : ''
  const isOpen = (group: string) => groupOverrides[group] ?? (!session || group === activeGroup)
  useEffect(() => {
    setGroupOverrides({})
  }, [location.pathname])
  const searchResults = overlay === 'search' ? nav.filter(p =>
    [menuLabels.get(p.path), p.title, sectionOf(p)].join(' ').toLowerCase().includes(search.trim().toLowerCase())
  ) : []
  const close = () => setOverlay(null)
  useEffect(() => {
    localStorage.setItem('dialer.nav', collapsed ? 'collapsed' : 'expanded')
  }, [collapsed])
  useEffect(() => {
    document.title = title + ' · Dialvora'
    setOverlay(null)
    setAccountError('')
    window.scrollTo(0, 0)
  }, [location.key, title])
  useEffect(() => {
    const shortcut = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault()
        setSearch('')
        setOverlay((old) => (old === 'search' ? null : 'search'))
      }
    }
    window.addEventListener('keydown', shortcut)
    return () => window.removeEventListener('keydown', shortcut)
  }, [])
  function navContent(isMobile = false) {
    return (
      <>
        <Link to={session ? '/admin/dashboard' : '/lab'} className="wordmark brand-logo" aria-label="Dialvora overview">
          <BrandMark />
        </Link>
        <nav aria-label={isMobile ? 'Mobile workspace navigation' : 'Workspace navigation'}>
          {visibleGroups.map((group) => {
            const items = session ? sidebarLinks(managementMenu.find(g => g.name === group)!)
              : (sections[group] ?? []).map(path => [path, nav.find(p => p.path === path)?.title ?? ''] as const)
            const links = items.flatMap(([path, label]) => {
              const match = nav.find(p => p.path === path)
              return match ? [{page: match, label}] : []
            })
            const fallbackIcon = links[0]?.page.icon ?? FolderOpen
            const caption = session && railCaptions[group] ? <div className='rail-caption'>{railCaptions[group]}</div> : null
            if (session && (group === 'Settings' || group === 'Admin') && links[0]) {
              return <Fragment key={group}>{caption}<NavLink title={group} to={group === 'Admin' ? '/admin/administration' : '/admin/settings'} onClick={close}
                className={({isActive}) => 'nav-link primary-destination' + (isActive || activeGroup === group ? ' selected' : '')}>
                <GroupIcon group={group} fallback={links[0].page.icon}/><span>{group}</span>
              </NavLink></Fragment>
            }
            if (session && items.length === 1 && links[0]) {
              const {page: destination, label} = links[0]
              return <Fragment key={group}>{caption}<NavLink end={destination.path!=='/campaigns'} title={label} to={href(destination)} onClick={close}
                className={({isActive}) => 'nav-link primary-destination' + (isActive ? ' selected' : '')}>
                <DestinationIcon path={destination.path} fallback={destination.icon}/><span>{label}</span>
              </NavLink></Fragment>
            }
            return (
              <Fragment key={group}>{caption}<section className="nav-group">
                <button
                  type="button"
                  className="group-label group-switch"
                  title={group}
                  aria-label={group}
                  aria-expanded={isOpen(group)}
                  onClick={(event) => {
                    const opening = !isOpen(group)
                    setGroupOverrides(Object.fromEntries(visibleGroups.map((g) => [g, g === group ? opening : false])))
                    const section = event.currentTarget.closest('section')
                    if (opening && section) requestAnimationFrame(() => section.scrollIntoView({ block: 'nearest' }))
                  }}
                >
                  <GroupIcon group={group} fallback={fallbackIcon} />
                  <span>{group}</span>
                  <ChevronRight size={12} className="group-chevron" aria-hidden="true" />
                </button>
                {links.map(({page:p, label}) => (
                    <NavLink
                      key={p.path}
                      end
                      to={href(p)}
                      title={label}
                      onClick={close}
                      className={({ isActive }) =>
                        'nav-link' + (isActive ? ' selected' : '') + (!isOpen(group) ? ' folded' : '')
                      }
                    >
                      <DestinationIcon path={p.path} fallback={p.icon} />
                      <span>{label}</span>
                    </NavLink>
                  ))}
              </section></Fragment>
            )
          })}
        </nav>
        <div className="rail-foot">
          {session && (
            <button type="button" className="rail-logout" onClick={() => void logout()} disabled={busy} title="Log out">
              <LogOut aria-hidden="true" /><span>Log out</span>
            </button>
          )}
        </div>
      </>
    )
  }
  async function logout() {
    setBusy(true)
    setAccountError('')
    try {
      await signOut()
      close()
    } catch {
      setAccountError('Sign-out could not be confirmed. Try again.')
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className={'shell' + (collapsed ? ' is-collapsed' : '')}>
      <a className="skip-link" href="#main">
        Skip to content
      </a>
      <aside className="sidebar">{navContent()}</aside>
      <div className="workspace-body">
        <header className="topbar">
          <div className="top-leading">
            <span className="desktop-toggle">
              <IconButton
                label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                onClick={() => setCollapsed(!collapsed)}
              >
                {collapsed ? <PanelLeftOpen /> : <PanelLeftClose />}
              </IconButton>
            </span>
            <span className="mobile-toggle">
              <IconButton label="Open navigation" onClick={() => setOverlay('nav')}>
                <Menu />
              </IconButton>
            </span>
            <nav aria-label="Breadcrumb" className="breadcrumbs">
              <Link to={session ? '/admin/dashboard' : '/lab'}>Contact center</Link>
              <ChevronRight />
              {page && sectionOf(page) !== title && sectionOf(page) !== 'Dashboard' && (
                <>
                  <span className="crumb-section">{sectionOf(page)}</span>
                  <ChevronRight />
                </>
              )}
              <span aria-current="page">{title}</span>
            </nav>
          </div>
          <div className="top-actions">
            <button
              className="search-trigger"
              aria-label="Search workspace"
              onClick={() => {
                setSearch('')
                setOverlay('search')
              }}
            >
              <Search />
              <span>Search workspace</span>
              <kbd>Ctrl K</kbd>
            </button>
            {vicidialPage && <div className="mode-switch" role="group" aria-label="Interface mode">
              <button type="button" aria-pressed={mode === 'software'} onClick={() => { setAppMode('software'); if (page?.path === '/vicidial') navigate('/admin/dashboard') }}>Software mode</button>
              <button type="button" aria-pressed={mode === 'vicidial'} onClick={() => { setAppMode('vicidial'); navigate(href(vicidialPage)) }}>VICIdial mode</button>
            </div>}
            <ThemeButton />
            <div className="notif-wrap" ref={notifRef}>
              <IconButton label="Notifications" onClick={() => setOverlay(overlay === 'alerts' ? null : 'alerts')}>
                <Bell />
                {alerts.length > 0 && <span className="alert-dot" />}
              </IconButton>
              {overlay === 'alerts' && (
                <div className="notif-menu" role="dialog" aria-label="Notifications">
                  <header>
                    <strong>Notifications</strong>
                    {alerts.length > 0 && <button type="button" className="notif-clear" onClick={clearAlerts}>Clear all</button>}
                  </header>
                  {alerts.length ? (
                    <ul className="notice-list">
                      {alerts.map((a) => (
                        <li key={a.id}><Check />{a.message}</li>
                      ))}
                    </ul>
                  ) : (
                    <p className="notif-empty">No notifications. Confirmations of your actions appear here during this session.</p>
                  )}
                </div>
              )}
            </div>
            <button className="profile-trigger top-profile" onClick={() => setOverlay('profile')} aria-label="User profile">
              <span className="top-greeting">Hi, {session ? session.name.trim().split(/\s+/)[0] : 'Guest'}</span>
              <Indicator inline disabled={!session} color="teal" size={9} offset={3} position="bottom-end" withBorder>
                <Avatar className="top-avatar" src="/branding/profile-avatar.svg" alt="Smiling headset avatar" radius="xl" size={40} color="blue" variant="light">
                  <IconUser size={19} stroke={1.8} />
                </Avatar>
              </Indicator>
            </button>
          </div>
        </header>
        <main
          id="main"
          tabIndex={-1}
          className="main-area"
          key={
            String(session?.id ?? 'guest') +
            '-' +
            String(page?.requiresOrg || page?.path === '/' ? (orgId ?? 'local') : 'global')
          }
        >
          <PageBoundary key={location.pathname}>
          <Routes>
            <Route path="/lab" element={<Suspense fallback={<Skeleton label="Loading dashboard" />}><Overview /></Suspense>} />
            {/* Old bookmarks of the dashboard keep working. */}
            <Route path="/admin" element={<Navigate replace to="/admin/dashboard" />} />
            <Route path="/admin/administration" element={session ? (
              <AdminHub pages={nav.filter((p) => sectionOf(p) === 'Admin')} labels={menuLabels} href={href} />
            ) : <Navigate replace to="/lab" />} />
            <Route path="/admin/settings" element={session ? (
              <SettingsHub pages={nav.filter((p) => sectionOf(p) === 'Settings')} labels={menuLabels} href={href} />
            ) : <Navigate replace to="/lab" />} />
            {pages
              .filter((p) => !['/sign-in', '/agent', '/supervisor'].includes(p.path))
              .map((p) => (
                <Route
                  key={'admin' + p.path}
                  path={'/admin' + (p.path === '/' ? '/dashboard' : p.path)}
                  element={<Shielded page={p} />}
                />
              ))}
            {pages.map((p) => (
              <Route key={p.path} path={p.path} element={<Shielded page={p} />} />
            ))}
            <Route
              path="*"
              element={
                loadFailed ? (
                  <ErrorState
                    message="Workspace pages could not be loaded."
                    retry={() => setLoadAttempt((n) => n + 1)}
                  />
                ) : featurePages === null ? (
                  <Skeleton label="Loading workspace pages" variant={location.pathname === '/admin/dashboard' ? 'dashboard' : 'table'} />
                ) : (
                  <EmptyState title="Page unavailable">
                    <Link to="/" className="text-link">
                      Return to overview
                    </Link>
                  </EmptyState>
                )
              }
            />
          </Routes>
          </PageBoundary>
        </main>
      </div>
      {overlay === 'search' && (
        <Modal title="Search workspace" onClose={close}>
          <label className="search-input global-search">
            <Search />
            <input
              autoFocus
              aria-label="Find a page"
              placeholder="Find a page"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </label>
          <div className="menu-list search-results">
            {searchResults.map((p) => (
                <Link to={href(p)} onClick={close} key={p.path}>
                  <DestinationIcon path={p.path} fallback={p.icon} />
                  <span>{session ? menuLabels.get(p.path) ?? p.title : p.title}</span>
                  <small>{sectionOf(p)}</small>
                </Link>
              ))}
            {!searchResults.length && <EmptyState title="No matching pages" />}
          </div>
        </Modal>
      )}
      {overlay === 'profile' && (
        <Modal title="User profile" onClose={close}>
          <div className="menu-list">
            {session ? (
              <>
                <div className="profile-card">
                  <Indicator inline color="teal" size={12} offset={6} position="bottom-end" withBorder>
                    <Avatar src="/branding/profile-avatar.svg" alt="Smiling headset avatar" radius="xl" size={64} color="blue" variant="light"><IconUser size={32} stroke={1.6} /></Avatar>
                  </Indicator>
                  <div className="profile-who">
                    <strong>{session.name}</strong>
                    <small>{session.email}</small>
                    <div className="profile-tags">
                      <span className="profile-tag">{platformRoleLabel(session)}</span>
                      {organizations.find((o) => o.id === orgId)?.name && <span className="profile-tag subtle">{organizations.find((o) => o.id === orgId)?.name}</span>}
                      <span className="profile-tag online">Online</span>
                    </div>
                  </div>
                </div>
                <div className="profile-section">Account</div>
                <Link to="/admin/access" className="profile-item">
                  <UserRound /><span><b>My Access</b><small>Your roles and permissions</small></span>
                </Link>
                {organizations.length > 1 && (
                  <button className="profile-item" onClick={() => setOverlay('org')}>
                    <Building2 /><span><b>Switch workspace</b><small>{organizations.length} workspaces available</small></span>
                  </button>
                )}
                <Link to="/tools" className="profile-item"><FolderOpen /><span><b>All workspace tools</b><small>Every module you can open</small></span></Link>
                <button className="profile-signout" onClick={() => void logout()} disabled={busy}>
                  <LogOut />
                  Sign out
                </button>
                {accountError && <ErrorState message={accountError} />}
              </>
            ) : (
              <>
                <p>You are viewing the local fixture workspace.</p>
                <Link to="/sign-in">
                  <LogIn />
                  Sign in to the local API
                </Link>
              </>
            )}
          </div>
        </Modal>
      )}
      {overlay === 'org' && session && (
        <Modal title="Switch workspace" onClose={close}>
          <div className="menu-list">
            {organizations.map((o) => (
              <button key={o.id} aria-pressed={orgId === o.id} onClick={() => {
                selectOrganization(o.id)
                close()
              }}>
                <Building2 /><span>{o.name}</span><small>{o.role}</small>
                {orgId === o.id && <Check />}
              </button>
            ))}
          </div>
        </Modal>
      )}
      {overlay === 'nav' && (
        <Modal title="Workspace navigation" onClose={close}>
          <div className="mobile-nav">{navContent(true)}</div>
        </Modal>
      )}
      {toast && (
        <div className="toast" role="status">
          <Check />
          {toast}
          <IconButton label="Dismiss notification" onClick={dismissToast}>
            <X />
          </IconButton>
        </div>
      )}
    </div>
  )
}
const apiReference = <Suspense fallback={<Skeleton label="Loading API reference"/>}><ApiReference/></Suspense>
const router = createBrowserRouter([
  { path: '/api-reference', element: apiReference },
  { path: '/admin/api-reference', element: apiReference },
  { path: '*', element: <WorkspaceApp />, errorElement: <ReloadOnStaleBuild /> },
])
export default function App() {
  return (
    <QueryClientProvider client={cache}>
      <RouterProvider router={router} />
    </QueryClientProvider>
  )
}

