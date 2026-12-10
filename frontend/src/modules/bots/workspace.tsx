import { Bot, Settings2 } from 'lucide-react'
import { PageHeader, Status } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'
import './bots.css'

const PLANNED = [
  { title: 'Bot calls for each campaign', text: 'Choose which campaigns a bot calls for. Different campaigns can use different bots.' },
  { title: 'Hand over to an agent', text: 'When a bot call connects with a person, it is transferred to an available agent of that campaign.' },
  { title: 'Lead feed', text: 'Bot calls, lead files or both. The choice is made on the Lead Lists page and is saved already.' },
]

function Planned({ settings }: { settings: boolean }) {
  return <div className="bots-page">
    <PageHeader title={settings ? 'Bot Settings' : 'Bots'} description={settings ? 'Controls for the bot dialer.' : 'Automated outbound calling that hands people over to agents.'}>
      <Status>Coming soon</Status>
    </PageHeader>
    <section className="panel bots-soon" role="status">
      <h2>Coming soon</h2>
      <p>Bots are not connected yet. The connection will be added in a few days. Until then every call comes from lead files and nothing is dialed by a bot.</p>
    </section>
    <section className="panel bots-plan">
      <h2>{settings ? 'Settings that will be available' : 'What bots will do'}</h2>
      <ul>{PLANNED.map(item => <li key={item.title}><strong>{item.title}</strong><span>{item.text}</span></li>)}</ul>
      <label className="checkbox-row"><input type="checkbox" disabled /> {' '}Bot on: transfer connected calls from bots to agents (available when bots are connected)</label>
    </section>
  </div>
}
const Bots = () => <Planned settings={false} />
const BotSettings = () => <Planned settings />

export default [
  { path: '/bots', title: 'Bots', group: 'Bots', icon: Bot, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: Bots },
  { path: '/bot-settings', title: 'Bot Settings', group: 'Bots', icon: Settings2, authenticated: true, permission: 'campaigns.read', requiresOrg: true, Component: BotSettings },
] satisfies WorkspacePage[]
