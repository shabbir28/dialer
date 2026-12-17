import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Search } from 'lucide-react'
import { DestinationIcon } from '../../navigation-icons'
import type { WorkspacePage } from '../../workspace-types'
import './settings-hub.css'

export type Category = { title: string; blurb: string; paths: string[] }

/** Settings are grouped by what an administrator is trying to do, not by where they were stored. */
const settingsCategories: Category[] = [
  { title: 'Call flow', blurb: 'How calls are routed and timed.',
    paths: ['/dial-patterns', '/time-conditions', '/scripts', '/disposition-codes', '/pause-codes', '/status-groups'] },
  { title: 'Audio & messages', blurb: 'What callers and agents hear.',
    paths: ['/audio-library', '/soundboards', '/music-on-hold', '/vm-message-groups'] },
  { title: 'Data & filtering', blurb: 'Lead fields and the filters that shape lists.',
    paths: ['/custom-fields', '/filters'] },
  { title: 'Agent tools', blurb: 'What agents work with on their desk.',
    paths: ['/softphone'] },
  { title: 'System', blurb: 'Platform-wide behaviour.',
    paths: ['/platform-settings', '/global-settings'] },
]

const settingsHints: Record<string, string> = {
  '/dial-patterns': 'Match dialed numbers to outbound routes',
  '/time-conditions': 'Open hours and holiday routing rules',
  '/scripts': 'Agent call scripts shown during calls',
  '/disposition-codes': 'Outcomes agents set after a call',
  '/pause-codes': 'Reasons an agent can pause for',
  '/status-groups': 'Bundle statuses for campaigns',
  '/audio-library': 'Upload and manage recordings and prompts',
  '/soundboards': 'One-click audio clips for agents',
  '/music-on-hold': 'Hold music classes',
  '/vm-message-groups': 'Voicemail greetings and groups',
  '/custom-fields': 'Extra fields on lead records',
  '/filters': 'Lead filters used by campaigns',
  '/softphone': 'Browser phone defaults and devices',
  '/platform-settings': 'Platform configuration',
  '/global-settings': 'Defaults applied everywhere',
}

type HubProps = { pages: WorkspacePage[]; labels: Map<string, string>; href: (page: WorkspacePage) => string }

const adminCategories: Category[] = [
  { title: 'Telephony', blurb: 'Phones, carriers and the servers behind them.',
    paths: ['/admin-phones', '/admin-carriers', '/admin-servers', '/admin-conferences', '/admin-conf-templates', '/admin-voicemail', '/admin-cid-groups'] },
  { title: 'Scheduling', blurb: 'When people and campaigns are available.',
    paths: ['/call-times', '/admin-shifts'] },
  { title: 'Groups & statuses', blurb: 'Reusable groups, aliases and status lists.',
    paths: ['/admin-system-statuses', '/admin-status-groups', '/admin-queue-groups', '/admin-phone-aliases', '/admin-group-aliases', '/admin-vm-message-groups', '/admin-music-on-hold', '/admin-settings-containers'] },
  { title: 'Appearance', blurb: 'Labels and colors agents see on screen.',
    paths: ['/admin-screen-labels', '/admin-screen-colors'] },
  { title: 'Security & system', blurb: 'Access control and platform behaviour.',
    paths: ['/admin-system-settings', '/admin-ip-lists'] },
]

const adminHints: Record<string, string> = {
  '/call-times': 'Hours campaigns may dial, with holidays',
  '/admin-phones': 'Phone extensions and their settings',
  '/admin-carriers': 'Trunks and carrier routing',
  '/admin-servers': 'Dialer and telephony servers',
  '/admin-system-settings': 'System-wide configuration',
  '/admin-shifts': 'Agent work shifts',
  '/admin-conf-templates': 'Conference configuration templates',
  '/admin-conferences': 'Conference rooms',
  '/admin-screen-labels': 'Rename labels in the agent screen',
  '/admin-screen-colors': 'Color themes for the agent screen',
  '/admin-system-statuses': 'Built-in call statuses',
  '/admin-status-groups': 'Bundle statuses together',
  '/admin-cid-groups': 'Caller ID groups',
  '/admin-voicemail': 'Voicemail boxes',
  '/admin-music-on-hold': 'Hold music classes',
  '/admin-vm-message-groups': 'Voicemail message groups',
  '/admin-settings-containers': 'Reusable settings blocks',
  '/admin-ip-lists': 'Allowed and blocked IP addresses',
  '/admin-queue-groups': 'Queue groupings',
  '/admin-phone-aliases': 'Alias names for phones',
  '/admin-group-aliases': 'Alias names for groups',
}

export function SettingsHub(props: HubProps) {
  return <GroupHub {...props} title="Settings" blurb="Everything that configures your contact center, in one place."
    categories={settingsCategories} hints={settingsHints} />
}

export function AdminHub(props: HubProps) {
  return <GroupHub {...props} title="Admin" blurb="Telephony, scheduling and system administration, grouped by task."
    categories={adminCategories} hints={adminHints} />
}

function GroupHub({ pages, labels, href, title, blurb, categories, hints }: HubProps & {
  title: string; blurb: string; categories: Category[]; hints: Record<string, string>
}) {
  const [query, setQuery] = useState('')
  const q = query.trim().toLowerCase()
  const sections = useMemo(() => categories.map((category) => ({
    ...category,
    items: category.paths.flatMap((path) => {
      const page = pages.find((p) => p.path === path)
      if (!page) return []
      const label = labels.get(path) ?? page.title
      return `${label} ${hints[path] ?? ''} ${category.title}`.toLowerCase().includes(q) ? [{ page, label }] : []
    }),
  })).filter((section) => section.items.length > 0), [pages, labels, q, categories, hints])

  return (
    <div className="settings-hub">
      <header className="settings-hero">
        <div>
          <h1>{title}</h1>
          <p>{blurb}</p>
        </div>
        <label className="settings-find">
          <Search aria-hidden="true" />
          <input type="search" value={query} onChange={(e) => setQuery(e.target.value)}
            placeholder={`Find in ${title}…`} aria-label={`Find in ${title}`} />
        </label>
      </header>
      {sections.length === 0 && <p className="settings-empty">Nothing matches “{query}”.</p>}
      {sections.map((section) => (
        <section key={section.title} className="settings-section">
          <div className="settings-section-head">
            <h2>{section.title}</h2>
            <span>{section.blurb}</span>
          </div>
          <div className="settings-grid">
            {section.items.map(({ page, label }) => (
              <Link key={page.path} to={href(page)} className="settings-card">
                <span className="settings-card-icon"><DestinationIcon path={page.path} fallback={page.icon} /></span>
                <span className="settings-card-text">
                  <strong>{label}</strong>
                  <small>{hints[page.path] ?? ''}</small>
                </span>
              </Link>
            ))}
          </div>
        </section>
      ))}
    </div>
  )
}
