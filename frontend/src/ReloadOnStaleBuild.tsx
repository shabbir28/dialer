import { Component, useEffect, type ErrorInfo, type ReactNode } from 'react'
import { useRouteError } from 'react-router-dom'
import { deferReload, isCallActive } from './call-guard'

const STALE_BUILD = /dynamically imported module|Importing a module script failed|error loading dynamically imported module|Unable to preload CSS/i
const GUARD = 'stale-build-reload-at'

/** A deploy replaces the hashed files an open tab still points at. Reload once to pick up the new build. */
export function reloadForNewBuild(): boolean {
  // Never end a call in progress: the reload waits until the call is saved.
  if (isCallActive()) { deferReload(); return false }
  const last = Number(sessionStorage.getItem(GUARD) ?? 0)
  if (Date.now() - last < 15_000) return false
  sessionStorage.setItem(GUARD, String(Date.now()))
  window.location.reload()
  return true
}

const isStale = (error: unknown): boolean => error instanceof Error && STALE_BUILD.test(error.message)

function Notice({ stale, onRetry }: { stale: boolean; onRetry: () => void }) {
  return (
    <div role="alert" style={{ padding: '2rem', fontFamily: 'system-ui, sans-serif' }}>
      <h1 style={{ fontSize: '1.25rem' }}>{stale ? 'Updating to the latest version' : 'This page could not be loaded'}</h1>
      <p>{stale ? 'One moment, the page reloads by itself.' : 'Please try again. If it keeps happening, reload the page.'}</p>
      <button type="button" onClick={onRetry}>{stale ? 'Reload' : 'Try again'}</button>
    </div>
  )
}

/** Last resort for the whole app (router level). */
export function ReloadOnStaleBuild() {
  const error = useRouteError()
  const stale = isStale(error)
  useEffect(() => { if (stale) reloadForNewBuild() }, [stale])
  return <Notice stale={stale} onRetry={() => window.location.reload()} />
}

/**
 * Keeps a crashing page inside its own area: the menu and top bar stay, the page retries once by itself
 * (a render can fail once while data is still arriving), and a stale build reloads instead of showing an error.
 */
export class PageBoundary extends Component<{ children: ReactNode }, { error: unknown; retried: boolean }> {
  state = { error: null as unknown, retried: false }
  static getDerivedStateFromError(error: unknown) { return { error } }
  componentDidCatch(error: unknown, info: ErrorInfo) {
    if (isStale(error)) { reloadForNewBuild(); return }
    if (!this.state.retried) window.setTimeout(() => this.setState({ error: null, retried: true }), 250)
    else console.error('Page failed to render', error, info.componentStack)
  }
  render() {
    const { error, retried } = this.state
    if (error === null) return this.props.children
    if (!retried && !isStale(error)) return null
    return <Notice stale={isStale(error)} onRetry={() => this.setState({ error: null, retried: false })} />
  }
}
