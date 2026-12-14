import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, ErrorState, Field, Skeleton, Status } from '../../ui'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

interface State { enabled: boolean; pending_setup: boolean; recovery_codes_remaining: number }
const endpoint = '/api/v1/auth/two-factor'

/** Lets any signed-in user turn on an authenticator-app second factor for their own account. */
export function TwoFactorPanel() {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const state = useQuery({ queryKey: ['two-factor'], queryFn: async ({ signal }) => (await apiRequest<State>(endpoint, { signal })).data })
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [secret, setSecret] = useState<{ secret: string; otpauth_uri: string } | null>(null)
  const [recovery, setRecovery] = useState<string[]>([])
  const refresh = () => cache.invalidateQueries({ queryKey: ['two-factor'] })
  const post = (path: string, body: unknown) => apiRequest<Record<string, unknown>>(endpoint + path, { method: 'POST', body: JSON.stringify(body) })
  const setup = useMutation({
    mutationFn: async () => (await post('/setup', { password })).data as unknown as { secret: string; otpauth_uri: string },
    onSuccess: async data => { setSecret(data); setPassword(''); await refresh() },
  })
  const confirm = useMutation({
    mutationFn: async () => (await post('/confirm', { code })).data as unknown as { recovery_codes: string[] },
    onSuccess: async data => { setRecovery(data.recovery_codes); setSecret(null); setCode(''); notify('Two-factor authentication is on.'); await refresh() },
  })
  const disable = useMutation({
    mutationFn: () => post('/disable', { password, code }),
    onSuccess: async () => { setPassword(''); setCode(''); setRecovery([]); notify('Two-factor authentication is off.'); await refresh() },
  })
  const error = setup.error ?? confirm.error ?? disable.error
  return <section className="panel space-y-3 p-4" aria-labelledby="two-factor-title">
    <div className="flex flex-wrap items-center gap-3"><h2 id="two-factor-title">Two-factor authentication</h2>
      {state.data && <Status tone={state.data.enabled ? 'good' : 'neutral'}>{state.data.enabled ? 'On' : 'Off'}</Status>}</div>
    {state.isError ? <ErrorState message={state.error.message} retry={() => void state.refetch()} /> : !state.data ? <Skeleton label="Loading two-factor status" /> : <>
      {recovery.length > 0 && <div role="status"><p><strong>Save these recovery codes now.</strong> Each works once and they are not shown again.</p>
        <ul className="font-mono">{recovery.map(item => <li key={item}>{item}</li>)}</ul></div>}
      {!state.data.enabled && !secret && <form className="flex flex-wrap items-end gap-2" onSubmit={e => { e.preventDefault(); setup.mutate() }}>
        <Field label="Your password"><input type="password" autoComplete="current-password" value={password} required onChange={e => setPassword(e.target.value)} /></Field>
        <Button type="submit" variant="primary" disabled={setup.isPending || !password}>Set up authenticator</Button></form>}
      {secret && <form className="space-y-2" onSubmit={e => { e.preventDefault(); confirm.mutate() }}>
        <p>Add this key to an authenticator app (Google Authenticator, Authy, 1Password) as a time-based account, then enter the 6-digit code.</p>
        <p>Key <strong className="font-mono break-all">{secret.secret}</strong></p>
        <p className="text-sm break-all">Or open: <span className="font-mono">{secret.otpauth_uri}</span></p>
        <Field label="6-digit code"><input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} required onChange={e => setCode(e.target.value)} /></Field>
        <Button type="submit" variant="primary" disabled={confirm.isPending || code.length !== 6}>Turn on</Button></form>}
      {state.data.enabled && <form className="flex flex-wrap items-end gap-2" onSubmit={e => { e.preventDefault(); disable.mutate() }}>
        <p className="w-full text-sm">{state.data.recovery_codes_remaining} recovery codes left.</p>
        <Field label="Your password"><input type="password" autoComplete="current-password" value={password} required onChange={e => setPassword(e.target.value)} /></Field>
        <Field label="Authenticator or recovery code"><input value={code} maxLength={32} required onChange={e => setCode(e.target.value)} /></Field>
        <Button type="submit" variant="danger" disabled={disable.isPending || !password || !code}>Turn off</Button></form>}
      {error && <ErrorState message={error.message} />}
    </>}
  </section>
}
