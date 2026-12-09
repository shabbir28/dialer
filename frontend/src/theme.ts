import { useSyncExternalStore } from 'react'

type Scheme = 'light' | 'dark'

function readScheme(): Scheme {
  const value = document.documentElement.dataset.theme ?? localStorage.getItem('dialer.theme')
  return value === 'light' ? 'light' : 'dark'
}

function subscribe(update: () => void) {
  const observer = new MutationObserver(update)
  observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
  return () => observer.disconnect()
}

export function useAppScheme(): Scheme {
  return useSyncExternalStore(subscribe, readScheme)
}

export function setAppScheme(scheme: Scheme) {
  document.documentElement.dataset.theme = scheme
  localStorage.setItem('dialer.theme', scheme)
}
