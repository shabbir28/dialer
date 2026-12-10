import type { ReactNode } from 'react'
import { useAppScheme } from './theme'
import { MantineProvider, createTheme } from '@mantine/core'
import '@mantine/core/styles.layer.css'
import '@mantine/charts/styles.layer.css'

/**
 * Mantine supplies the component kit (Paper, NavLink, Avatar, Sparkline...). Its styles live in a CSS layer,
 * so the app's own unlayered styles keep priority and nothing outside Mantine components changes.
 */
const theme = createTheme({
  fontFamily: "'Geist Variable', 'Inter Variable', Inter, 'Segoe UI', system-ui, sans-serif",
  primaryColor: 'brand',
  colors: {
    brand: ['#e8f6f8', '#cfeaee', '#a7d6de', '#7cc1cd', '#58afbf', '#349daf', '#2b8696', '#236f7d', '#1b5863', '#13414a'],
  },
  primaryShade: 5,
  defaultRadius: 'md',
  headings: { fontFamily: "'Geist Variable', 'Inter Variable', Inter, 'Segoe UI', system-ui, sans-serif" },
})

export function MantineRoot({ children }: { children: ReactNode }) {
  const scheme = useAppScheme()
  return (
    <MantineProvider theme={theme} forceColorScheme={scheme} cssVariablesSelector=":root" getRootElement={() => document.documentElement}>
      {children}
    </MantineProvider>
  )
}
