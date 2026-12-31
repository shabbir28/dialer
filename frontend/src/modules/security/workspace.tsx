import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, Link2, Plus, RefreshCw, ShieldCheck, Trash2 } from 'lucide-react'
import { Button, DirtyFormGuard, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import './security.css'

interface Policy { enabled: boolean; addresses: string[]; labels: string[]; revision: number; current_ip: string; access_path: string | null }
interface Entry { ip: string; label: string }
const endpoint = '/api/v1/security/ip-allowlist'
const queryKey = ['security', 'ip-allowlist']

function Security() {
  const query = useQuery({ queryKey, queryFn: async ({ signal }) => (await apiRequest<Policy>(endpoint, { signal })).data })
  if (query.isPending) return <Skeleton label="Loading IP allowlist" />
  if (query.isError) return <ErrorState message={query.error.message} retry={() => void query.refetch()} />
  return <PolicyEditor key={query.data.revision} saved={query.data} reload={() => void query.refetch()} />
}

const fromPolicy = (p: Policy): Entry[] => p.addresses.map((ip, i) => ({ ip, label: p.labels?.[i] ?? '' }))

/** One literal IPv4 or IPv6 address (no port, no mask); the server checks it again. */
function validIp(address: string): boolean {
  if (/^(?:0|[1-9]\d{0,2})(?:\.(?:0|[1-9]\d{0,2})){3}$/.test(address)) return address.split('.').every(octet => Number(octet) <= 255)
  if (address.includes(':') && /^[a-fA-F0-9:.]+$/.test(address)) {
    try { new URL('http://[' + address + ']/'); return true } catch { return false }
  }
  return false
}

function PolicyEditor({ saved, reload }: { saved: Policy; reload: () => void }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [entries, setEntries] = useState<Entry[]>(() => fromPolicy(saved))
  const [enabled, setEnabled] = useState(saved.enabled)
  const [ip, setIp] = useState('')
  const [label, setLabel] = useState('')
  const [problem, setProblem] = useState('')
  const dirty = enabled !== saved.enabled || JSON.stringify(entries) !== JSON.stringify(fromPolicy(saved))
  const mine = entries.some(e => e.ip === saved.current_ip)
  const missingSelf = enabled && !mine
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Policy>(endpoint, {
      method: 'PUT',
      body: JSON.stringify({ enabled, addresses: entries.map(e => e.ip), labels: entries.map(e => e.label.trim()), expected_revision: saved.revision }),
    })).data,
    onSuccess: policy => { cache.setQueryData(queryKey, policy); notify('IP access saved') },
  })
  const link = useMutation({
    mutationFn: async (make: boolean) => (await apiRequest<Policy>(endpoint + '/access-link', { method: make ? 'POST' : 'DELETE' })).data,
    onSuccess: (policy, make) => { cache.setQueryData(queryKey, policy); notify(make ? 'New access link made' : 'Access link turned off') },
  })
  const fullLink = saved.access_path ? window.location.origin + saved.access_path : ''
  const copyLink = () => void navigator.clipboard?.writeText(fullLink).then(() => notify('Access link copied'), () => notify('Copy the link by hand'))

  function add(value: string, note: string) {
    const address = value.trim()
    if (!address) return
    if (!validIp(address)) { setProblem('Enter one IPv4 or IPv6 address, without a port or subnet mask.'); return }
    if (entries.some(e => e.ip === address)) { setProblem('That address is already listed.'); return }
    if (entries.length >= 128) { setProblem('You can save up to 128 addresses.'); return }
    setEntries([...entries, { ip: address, label: note.trim().slice(0, 80) }])
    setIp('')
    setLabel('')
    setProblem('')
    save.reset()
  }
  const change = (next: Entry[]) => { setEntries(next); setProblem(''); save.reset() }
  const discard = () => { setEntries(fromPolicy(saved)); setEnabled(saved.enabled); setIp(''); setLabel(''); setProblem(''); save.reset() }

  return <div className="sec-page">
    <DirtyFormGuard dirty={dirty || !!ip} />
    <PageHeader title="Security" description="Only the IP addresses listed here can open Dialvora.">
      {dirty && <span className="sec-unsaved">Unsaved changes</span>}
      <Button variant="quiet" disabled={!dirty || save.isPending} onClick={discard}>Discard</Button>
      <Button variant="primary" disabled={!dirty || !!ip.trim() || missingSelf || save.isPending}
        onClick={() => save.mutate()}>{save.isPending ? 'Saving…' : 'Save changes'}</Button>
    </PageHeader>

    <section className="panel sec-card" aria-labelledby="sec-gate-title">
      <div className="sec-gate">
        <div>
          <h2 id="sec-gate-title">IP allowlist <Status tone={saved.enabled ? 'good' : 'neutral'}>{saved.enabled ? 'Enforced' : 'Off'}</Status></h2>
          <p>{enabled ? 'Every other IP gets 403 Forbidden. The sign-in page does not open for it.' : 'Off: any IP can open the sign-in page.'}</p>
        </div>
        <label className="sec-switch">
          <input type="checkbox" role="switch" checked={enabled} disabled={save.isPending} onChange={e => { setEnabled(e.target.checked); save.reset() }} />
          <span aria-hidden="true" />Restrict access
        </label>
      </div>
      <div className="sec-you">
        <span>Your IP</span><code>{saved.current_ip}</code>
        {mine ? <Status tone="good">Allowed</Status>
          : <Button variant="secondary" disabled={save.isPending} onClick={() => add(saved.current_ip, 'This computer')}>Allow my IP</Button>}
      </div>
      {missingSelf && <p className="sec-warn" role="status">Add your own IP before you switch the allowlist on.</p>}
    </section>

    <section className="panel sec-card" aria-labelledby="sec-link-title">
      <div className="sec-gate">
        <div>
          <h2 id="sec-link-title">Access link <Status tone={saved.access_path ? 'good' : 'neutral'}>{saved.access_path ? 'On' : 'Off'}</Status></h2>
          <p>Open it from a blocked network and sign in as a super admin: that network is added to the list for good.</p>
        </div>
        <div className="sec-link-actions">
          {saved.access_path ? <>
            <Button variant="secondary" onClick={copyLink}><Copy size={14} aria-hidden="true" />Copy link</Button>
            <Button variant="quiet" disabled={link.isPending} onClick={() => { if (window.confirm('Make a new link? The current link stops working.')) link.mutate(true) }}><RefreshCw size={14} aria-hidden="true" />New link</Button>
            <Button variant="quiet" disabled={link.isPending} onClick={() => { if (window.confirm('Turn off the access link?')) link.mutate(false) }}>Turn off</Button>
          </> : <Button variant="primary" disabled={link.isPending} onClick={() => link.mutate(true)}><Link2 size={14} aria-hidden="true" />Create link</Button>}
        </div>
      </div>
      {saved.access_path && <div className="sec-link" title="Keep this link private: anyone with it can try to sign in there">
        <code>{window.location.origin}/access/{saved.access_path.slice(8, 12)}<span aria-hidden="true">••••••••••••</span>{saved.access_path.slice(-4)}</code>
        <span>Keep it private. Five tries per network every 15 minutes.</span>
      </div>}
      {link.isError && <ErrorState message={link.error.message} />}
    </section>

    <section className="panel sec-card" aria-labelledby="sec-list-title">
      <div className="sec-list-head"><h2 id="sec-list-title">Allowed addresses</h2><span className="sec-count">{entries.length} / 128</span></div>
      <form className="sec-add" onSubmit={e => { e.preventDefault(); add(ip, label) }}>
        <label><span>IP address</span><input value={ip} maxLength={45} spellCheck={false} autoComplete="off" placeholder="203.0.113.10"
          disabled={save.isPending} onChange={e => { setIp(e.target.value); setProblem('') }} /></label>
        <label><span>Description</span><input value={label} maxLength={80} autoComplete="off" placeholder="Where it is, e.g. Karachi office"
          disabled={save.isPending} onChange={e => setLabel(e.target.value)} /></label>
        <Button type="submit" variant="primary" disabled={!ip.trim() || save.isPending}><Plus size={15} aria-hidden="true" />Add IP</Button>
      </form>
      {problem && <p className="sec-error" role="alert">{problem}</p>}
      <table className="sec-table">
        <thead><tr><th>IP address</th><th>Description</th><th aria-label="Actions" /></tr></thead>
        <tbody>
          {entries.length === 0 && <tr><td colSpan={3} className="sec-empty">No addresses yet. Add your office or VPN address.</td></tr>}
          {entries.map((entry, i) => <tr key={entry.ip}>
            <td><code>{entry.ip}</code>{entry.ip === saved.current_ip && <span className="sec-tag">You</span>}</td>
            <td><input className="sec-label" value={entry.label} maxLength={80} placeholder="Add a description" aria-label={'Description of ' + entry.ip}
              disabled={save.isPending} onChange={e => change(entries.map((x, j) => j === i ? { ...x, label: e.target.value } : x))} /></td>
            <td className="sec-row-actions"><Button variant="quiet" aria-label={'Remove ' + entry.ip} disabled={save.isPending}
              onClick={() => change(entries.filter((_, j) => j !== i))}><Trash2 size={14} aria-hidden="true" />Remove</Button></td>
          </tr>)}
        </tbody>
      </table>
    </section>
    {save.isError && (save.error instanceof ApiError && save.error.status === 409
      ? <ErrorState message="Another administrator updated the allowlist. Reload it before editing again." retry={reload} />
      : <ErrorState message={save.error instanceof ApiError ? save.error.fields.addresses ?? save.error.fields.labels ?? save.error.message : save.error.message} />)}
  </div>
}

export default [{ path: '/security', title: 'Security', group: 'Security', permission: 'security.manage',
  icon: ShieldCheck, Component: Security }] satisfies WorkspacePage[]
