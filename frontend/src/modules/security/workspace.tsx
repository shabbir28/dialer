import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, ShieldCheck, X } from 'lucide-react'
import { Button, DirtyFormGuard, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'

interface Policy { enabled: boolean; addresses: string[]; revision: number; current_ip: string }
const endpoint = '/api/v1/security/ip-allowlist'
const queryKey = ['security', 'ip-allowlist']

function Security() {
  const query = useQuery({ queryKey, queryFn: async ({ signal }) => (await apiRequest<Policy>(endpoint, { signal })).data })
  if (query.isPending) return <Skeleton label="Loading IP allowlist" />
  if (query.isError) return <ErrorState message={query.error.message} retry={() => void query.refetch()} />
  return <PolicyEditor key={query.data.revision} saved={query.data} reload={() => void query.refetch()} />
}

function PolicyEditor({ saved, reload }: { saved: Policy; reload: () => void }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [addresses, setAddresses] = useState(saved.addresses)
  const [enabled, setEnabled] = useState(saved.enabled)
  const [input, setInput] = useState('')
  const [problem, setProblem] = useState('')
  const dirty = enabled !== saved.enabled || JSON.stringify(addresses) !== JSON.stringify(saved.addresses)
  const missingSelf = enabled && !addresses.includes(saved.current_ip)
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Policy>(endpoint, {
      method: 'PUT', body: JSON.stringify({ enabled, addresses, expected_revision: saved.revision }),
    })).data,
    onSuccess: policy => { cache.setQueryData(queryKey, policy); notify('IP access policy saved') },
  })

  function add(value: string) {
    const address = value.trim()
    if (!address) return
    let valid = /^(?:0|[1-9]\d{0,2})(?:\.(?:0|[1-9]\d{0,2})){3}$/.test(address)
      && address.split('.').every(octet => Number(octet) <= 255)
    if (address.includes(':') && /^[a-fA-F0-9:.]+$/.test(address)) {
      try { new URL('http://[' + address + ']/'); valid = true } catch { valid = false }
    }
    if (!valid) { setProblem('Enter one IPv4 or IPv6 address, without a port or subnet mask.'); return }
    if (addresses.includes(address)) { setProblem('That address is already listed.'); return }
    if (addresses.length >= 128) { setProblem('You can save up to 128 addresses.'); return }
    setAddresses([...addresses, address])
    setInput('')
    setProblem('')
    save.reset()
  }

  return <div className="page-stack">
    <DirtyFormGuard dirty={dirty || !!input} />
    <PageHeader title="Security" description="Control which IP addresses can access this site.">
      <Button variant="primary" disabled={!dirty || !!input.trim() || missingSelf || save.isPending}
        onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : 'Save changes'}</Button>
    </PageHeader>
    <section className="panel space-y-4 p-4" aria-labelledby="policy-title">
      <div className="flex flex-wrap items-center gap-3"><h2 id="policy-title">IP allowlist</h2>
        <Status tone={saved.enabled ? 'good' : 'neutral'}>{saved.enabled ? 'Enforced' : 'Off'}</Status></div>
      <label className="flex items-center gap-2"><input type="checkbox" checked={enabled} disabled={save.isPending}
        onChange={e => { setEnabled(e.target.checked); save.reset() }} />Restrict access to listed IPs</label>
      <p className="text-sm">This applies to all workspaces, users and API clients. Include the public IPs used by your integrations.</p>
      <p className="text-sm">Any other IP gets 403 Forbidden for the whole site: the sign-in page, the agent phone and the API do not open.</p>
      <div className="flex flex-wrap items-center gap-3"><span>Your current IP <strong className="font-mono">{saved.current_ip}</strong></span>
        <Button disabled={save.isPending || addresses.includes(saved.current_ip)} onClick={() => add(saved.current_ip)}>Allow my IP</Button></div>
      {missingSelf && <p role="status">Add your current IP before saving this restriction.</p>}
    </section>
    <section className="panel space-y-3 p-4" aria-labelledby="addresses-title">
      <h2 id="addresses-title">Allowed addresses <span className="text-sm">({addresses.length})</span></h2>
      <form className="flex flex-wrap items-end gap-2" onSubmit={e => { e.preventDefault(); add(input) }}>
        <Field label="IPv4 or IPv6 address"><input value={input} maxLength={45} spellCheck={false}
          autoComplete="off" placeholder="203.0.113.10" disabled={save.isPending}
          onChange={e => { setInput(e.target.value); setProblem('') }} /></Field>
        <Button type="submit" disabled={!input.trim() || save.isPending}><Plus size={15}/>Add IP</Button>
      </form>
      {problem && <p role="alert">{problem}</p>}
      {addresses.length ? <ul className="divide-y divide-current/10">{addresses.map(address =>
        <li key={address} className="flex items-center justify-between gap-3 py-1">
          <span className="break-all font-mono">{address}</span>
          <Button variant="quiet" aria-label={'Remove '+address} disabled={save.isPending}
            onClick={() => { setAddresses(addresses.filter(ip => ip !== address)); setProblem(''); save.reset() }}><X size={14}/>Remove</Button>
        </li>)}</ul> : <p>No addresses added. Add your office or VPN address to get started.</p>}
      {save.isError && (save.error instanceof ApiError && save.error.status === 409
        ? <ErrorState message="Another administrator updated the policy. Reload the saved list before editing again." retry={reload} />
        : <ErrorState message={save.error instanceof ApiError ? save.error.fields.addresses ?? save.error.message : save.error.message} />)}
    </section>
  </div>
}

export default [{ path: '/security', title: 'Security', group: 'Security', permission: 'security.manage',
  icon: ShieldCheck, Component: Security }] satisfies WorkspacePage[]
