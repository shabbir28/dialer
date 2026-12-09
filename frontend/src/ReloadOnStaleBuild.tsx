import { useEffect } from 'react'
import { useRouteError } from 'react-router-dom'

const STALE_BUILD = /dynamically imported module|Importing a module script failed|error loading dynamically imported module/i
const GUARD = 'stale-build-reload-at'

/** A deploy replaces the hashed files an open tab still points at. Reload once to pick up the new build. */
export function reloadForNewBuild(): boolean {
  const last = Number(sessionStorage.getItem(GUARD) ?? 0)
  if (Date.now() - last < 15_000) return false
  sessionStorage.setItem(GUARD, String(Date.now()))
  window.location.reload()
  return true
}

export function ReloadOnStaleBuild() {
  const error = useRouteError()
  const stale = error instanceof Error && STALE_BUILD.test(error.message)
  useEffect(() => { if (stale) reloadForNewBuild() }, [stale])
  return (
    <div role="alert" style={{ padding: '2rem', fontFamily: 'system-ui, sans-serif' }}>
      <h1 style={{ fontSize: '1.25rem' }}>{stale ? 'A new version is available' : 'Something went wrong'}</h1>
      <p>{stale ? 'Reloading to get the latest version…' : 'This page could not be shown. Reload to try again.'}</p>
      <button type="button" onClick={() => window.location.reload()}>Reload</button>
    </div>
  )
}
