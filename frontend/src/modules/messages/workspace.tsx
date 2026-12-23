import { MessageCircle } from 'lucide-react'
import { PageHeader } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

/** Messages sent from the dialer to customers will live here. Nothing is sent yet. */
function Messages() {
  return (
    <>
      <PageHeader title="Messages" description="Text messages sent from the dialer to your customers." />
      <section className="panel" style={{ padding: '48px 24px', textAlign: 'center', display: 'grid', gap: 10, justifyItems: 'center' }}>
        <MessageCircle size={36} aria-hidden="true" />
        <h2 style={{ margin: 0 }}>Coming soon</h2>
        <p style={{ margin: 0, color: 'var(--muted)' }}>Messaging is not ready yet. Nothing is sent from the dialer until it is switched on.</p>
      </section>
    </>
  )
}

export default [
  { path: '/messages', title: 'Messages', group: 'Operations', icon: MessageCircle, authenticated: true, Component: Messages },
] satisfies WorkspacePage[]
