import { PageHeader } from '../../ui'

/** The campaign-wise dialer settings page. Nothing is configurable yet: the settings are added step by step. */
export function DialerSettings() {
  return (
    <>
      <PageHeader title="Dialer Settings" description="Campaign-wise dialer settings." />
      <section className="vc-card" aria-label="Dialer settings" style={{ padding: 24 }}>
        <h2 style={{ margin: 0, fontSize: 18 }}>Coming soon</h2>
        <p style={{ margin: '8px 0 0' }}>Dialer settings for each campaign will appear here.</p>
      </section>
    </>
  )
}
