import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, Monitor } from 'lucide-react'
import { Button, ErrorState, Field, PageHeader, Skeleton } from '../../ui'
import { apiRequest, ApiError } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import type { WorkspacePage } from '../../workspace-types'
import './vicidial.css'

const ADDRESS = /^https?:\/\/[^@/\s]+(\/[^\s]*)?$/i

function VicidialPage() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const path = '/api/v1/organizations/' + orgId + '/vicidial-link'
  const link = useQuery({ queryKey: ['vicidial-link', orgId], enabled: !!orgId,
    queryFn: ({ signal }) => apiRequest<{ url: string | null }>(path, { signal }).then(response => response.data.url) })
  const canManage = session?.permissions.includes('leads.manage') === true
  const [draft, setDraft] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [embedded, setEmbedded] = useState(false)
  useEffect(() => { if (link.isSuccess) setDraft(link.data ?? '') }, [link.isSuccess, link.data])
  const url = link.data ?? null
  const blocked = !!url && url.startsWith('http://') && window.location.protocol === 'https:'

  async function save(next: string | null) {
    if (next !== null && !ADDRESS.test(next)) { setError('Enter a full address such as https://dial.example.com/vicidial/admin.php. Do not put a username or password in it.'); return }
    setSaving(true); setError('')
    try {
      await apiRequest(path, { method: 'PUT', body: JSON.stringify({ url: next }) })
      await cache.invalidateQueries({ queryKey: ['vicidial-link', orgId] })
      setEmbedded(false)
      notify(next ? 'VICIdial address saved' : 'VICIdial address removed')
    } catch (cause) {
      setError(cause instanceof ApiError && cause.fields.url ? cause.fields.url : cause instanceof Error ? cause.message : 'Could not save the address')
    } finally { setSaving(false) }
  }

  return <div className="vici-page">
    <PageHeader title="VICIdial" description="Open your VICIdial admin from here. Sign in there with your own VICIdial account.">
      {url && <a className="btn btn-primary" href={url} target="_blank" rel="noopener noreferrer"><ExternalLink size={16} /> Open VICIdial</a>}
      {url && !blocked && <Button onClick={() => setEmbedded(value => !value)}><Monitor size={16} /> {embedded ? 'Hide here' : 'Show here'}</Button>}
    </PageHeader>
    {link.isPending ? <Skeleton variant="lines" /> : link.isError ? <ErrorState message={link.error.message} retry={() => void link.refetch()} /> : <>
      <section className="panel vici-card">
        <h2>VICIdial address</h2>
        {canManage ? <form onSubmit={(event) => { event.preventDefault(); void save(draft.trim() === '' ? null : draft.trim()) }}>
          <Field label="Admin address">
            <input type="url" inputMode="url" maxLength={300} value={draft} placeholder="https://dial.example.com/vicidial/admin.php"
              onChange={(event) => { setDraft(event.target.value); setError('') }} disabled={saving} />
          </Field>
          {error && <p role="alert">{error}</p>}
          <div className="vici-actions">
            <Button type="submit" variant="primary" disabled={saving || draft.trim() === (url ?? '')}>{saving ? 'Saving…' : 'Save address'}</Button>
            {url && <Button disabled={saving} onClick={() => void save(null)}>Remove</Button>}
          </div>
        </form> : <p>{url ?? 'No address has been set. Ask an administrator to add it.'}</p>}
        <p className="vici-note">Only the address is stored. VICIdial passwords are never saved here, so you sign in on the VICIdial page yourself.</p>
      </section>
      {url && blocked && <p className="vici-warn" role="status">This VICIdial address starts with http://, so the browser will not show it inside this page. Use “Open VICIdial”, or move VICIdial to https://.</p>}
      {url && embedded && !blocked && <section className="vici-frame">
        <iframe title="VICIdial" src={url} referrerPolicy="no-referrer" sandbox="allow-same-origin allow-scripts allow-forms allow-popups" />
        <p className="vici-note">If this stays blank, your VICIdial server does not allow being shown inside another page. Use “Open VICIdial” instead.</p>
      </section>}
    </>}
  </div>
}

export default [
  { path: '/vicidial', title: 'VICIdial', group: 'VICIdial', icon: Monitor, authenticated: true, permission: 'leads.read', requiresOrg: true, Component: VicidialPage },
] satisfies WorkspacePage[]
