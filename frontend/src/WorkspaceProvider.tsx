import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { useLocation, useNavigate } from 'react-router-dom'
import { ApiError, apiRequest, initializeCsrf } from './workspace-api'
import { WorkspaceContext } from './workspace-context'
import type { Organization, SessionUser } from './workspace-types'

export function WorkspaceProvider({
  children,
  notify,
  protectedRoute,
}: {
  children: ReactNode
  notify: (message: string) => void
  protectedRoute: boolean
}) {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const cache = useQueryClient()
  const [session, setSession] = useState<SessionUser | null>(null)
  const [sessionLoading, setSessionLoading] = useState(
    () => protectedRoute || sessionStorage.getItem('dialer.session') === 'active',
  )
  const [sessionError, setSessionError] = useState(false)
  const [networkDenied, setNetworkDenied] = useState(false)
  const [directoryState, setDirectoryState] = useState<'loading' | 'ready' | 'error'>('loading')
  const [organizations, setOrganizations] = useState<Organization[]>([])
  const [orgId, setOrgId] = useState<number | null>(null)
  const currentUser = useRef<number | null>(null)
  const authSerial = useRef(0)
  const orgSerial = useRef(0)
  const orgOptions = useRef<Organization[]>([])
  const signedIn = useCallback(
    (user: SessionUser) => {
      authSerial.current++
      if (currentUser.current !== user.id) {
        setDirectoryState('loading')
        cache.clear()
        orgOptions.current = []
        setOrganizations([])
        setOrgId(null)
        orgSerial.current++
      }
      currentUser.current = user.id
      sessionStorage.setItem('dialer.session', 'active')
      setSession(user)
      setNetworkDenied(false)
      setSessionLoading(false)
      setSessionError(false)
    },
    [cache],
  )
  const clear = useCallback(() => {
    authSerial.current++
    orgSerial.current++
    cache.clear()
    orgOptions.current = []
    currentUser.current = null
    setSession(null)
    setSessionLoading(false)
    setSessionError(false)
    setOrgId(null)
    setOrganizations([])
    sessionStorage.removeItem('dialer.session')
    sessionStorage.removeItem('dialer.org')
  }, [cache])
  const refreshSession = useCallback(async () => {
    const serial = ++authSerial.current
    setSessionLoading(true)
    setSessionError(false)
    try {
      const reply = await apiRequest<SessionUser>('/api/v1/auth/me')
      if (serial === authSerial.current) signedIn(reply.data)
    } catch (error) {
      if (serial !== authSerial.current) return
      if (error instanceof ApiError && error.status === 401) { setNetworkDenied(false); clear() }
      else {
        setSessionError(true)
        setSessionLoading(false)
      }
    }
  }, [signedIn, clear])
  useEffect(() => {
    if (
      !currentUser.current &&
      (protectedRoute || pathname === '/sign-in' || sessionStorage.getItem('dialer.session') === 'active')
    )
      void refreshSession()
  }, [protectedRoute, pathname, refreshSession])
  useEffect(() => {
    const expire = () => clear()
    const deny = () => { clear(); setNetworkDenied(true) }
    window.addEventListener('workspace:unauthenticated', expire)
    window.addEventListener('workspace:network-denied', deny)
    return () => {
      window.removeEventListener('workspace:unauthenticated', expire)
      window.removeEventListener('workspace:network-denied', deny)
    }
  }, [clear])
  // The live dashboard runs on a websocket and makes no HTTP requests, so keep the session fresh while
  // someone is actually looking at the page. Hidden tabs do not ping and still time out when idle.
  const signedInUser = session?.id ?? null
  useEffect(() => {
    if (!signedInUser) return
    const ping = () => {
      if (document.visibilityState === 'visible') void apiRequest('/api/v1/auth/me').catch(() => undefined)
    }
    const timer = window.setInterval(ping, 5 * 60 * 1000)
    document.addEventListener('visibilitychange', ping)
    return () => {
      window.clearInterval(timer)
      document.removeEventListener('visibilitychange', ping)
    }
  }, [signedInUser])
  const refreshOrganizations = useCallback(async () => {
    const user = currentUser.current
    if (!user) return
    setDirectoryState('loading')
    const serial = ++orgSerial.current
    const all: Organization[] = []
    try {
      for (let page = 1; ; page++) {
        const result = await apiRequest<Organization[]>(`/api/v1/organizations?per_page=100&page=${page}`)
        if (!Array.isArray(result.data) || serial !== orgSerial.current || currentUser.current !== user)
          return
        all.push(...result.data)
        const total = typeof result.meta.total === 'number' ? result.meta.total : Infinity
        if (!result.data.length || result.data.length < 100 || all.length >= total) break
      }
      setDirectoryState('ready')
      orgOptions.current = all
      setOrganizations(all)
      const remembered = Number(sessionStorage.getItem('dialer.org'))
      setOrgId((previous) =>
        all.some((o) => o.id === previous)
          ? previous
          : (all.find((o) => o.id === remembered)?.id ?? all[0]?.id ?? null),
      )
    } catch {
      if (serial === orgSerial.current) {
        setDirectoryState('error')
        orgOptions.current = []
        setOrganizations([])
        setOrgId(null)
      }
    }
  }, [])
  useEffect(() => {
    if (session?.id) void refreshOrganizations()
  }, [session?.id, refreshOrganizations])
  const selectOrganization = useCallback(
    (id: number | null) => {
      if (id !== null && !orgOptions.current.some((o) => o.id === id)) return
      cache.clear()
      if (id === null) sessionStorage.removeItem('dialer.org')
      else sessionStorage.setItem('dialer.org', String(id))
      setOrgId(id)
    },
    [cache],
  )
  const signOut = useCallback(async () => {
    await initializeCsrf()
    await apiRequest('/api/v1/auth/logout', { method: 'POST', body: '{}' })
    clear()
    await navigate('/sign-in', { replace: true })
    notify('Signed out')
  }, [clear, notify, navigate])
  const permissions=organizations.find(o=>o.id===orgId)?.permissions
  return (
    <WorkspaceContext.Provider
      value={{
        session:session && permissions ? {...session,permissions} : session,
        sessionLoading,
        sessionError,
        networkDenied,
        signedIn,
        refreshSession,
        signOut,
        orgId,
        organizations,
        selectOrganization,
        refreshOrganizations,
        directoryState,
        notify,
      }}
    >
      {children}
    </WorkspaceContext.Provider>
  )
}
