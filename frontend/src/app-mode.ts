import { useSyncExternalStore } from 'react'

/** Two ways to use the same workspace: the normal software layout, or the VICIdial-style admin frame. */
export type AppMode = 'software' | 'vicidial'

const KEY = 'dialer.mode'

function readMode(): AppMode {
  const value = document.documentElement.dataset.mode ?? localStorage.getItem(KEY)
  return value === 'vicidial' ? 'vicidial' : 'software'
}

function subscribe(update: () => void) {
  const observer = new MutationObserver(update)
  observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode'] })
  return () => observer.disconnect()
}

export function useAppMode(): AppMode {
  return useSyncExternalStore(subscribe, readMode)
}

export function setAppMode(mode: AppMode) {
  document.documentElement.dataset.mode = mode
  try { localStorage.setItem(KEY, mode) } catch { /* private mode: the choice lasts for this tab only */ }
}

/** Called once at start so the saved mode is applied before the first paint. */
export function restoreAppMode() {
  try { document.documentElement.dataset.mode = localStorage.getItem(KEY) === 'vicidial' ? 'vicidial' : 'software' } catch { document.documentElement.dataset.mode = 'software' }
}
