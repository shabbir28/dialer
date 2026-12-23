import { useMemo, useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router-dom'
import { EmptyState } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { Records } from '../callbacks/workspace'
import { CompliancePage } from '../compliance/workspace'
import { SuppressionRegister } from '../compliance/SuppressionRegister'
import { DncNumbers } from '../dnc/DncModule'
import { SearchLead } from './SearchLead'
import { Leads } from './workspace'
import { UploadLeads } from './UploadLeads'
import '../reports/vicidial-reports.css'
import './lists-ui.css'
import './lists-compact.css'
import './lists-polish.css'

type Permission = 'leads.read' | 'leads.manage' | 'compliance.read' | null
type Item = { key: string; label: string; permission: Permission; action?: string; view: () => ReactNode }
/** The same Lists menu as VICIdial, in the same order. The few extra screens that VICIdial keeps elsewhere come after it. */
const MENU: { group: string; items: Item[] }[] = [
  { group: 'Lists', items: [
    { key: 'lists', label: 'Show Lists', permission: 'leads.read', view: () => <Leads /> },
    { key: 'add-list', label: 'Add A New List', permission: 'leads.manage', action: 'new-list', view: () => <Leads /> },
    { key: 'search', label: 'Search For A Lead', permission: 'leads.read', view: () => <SearchLead /> },
    { key: 'add-lead', label: 'Add A New Lead', permission: 'leads.manage', view: () => null },
    { key: 'dnc', label: 'DNC Numbers', permission: 'compliance.read', view: () => <DncNumbers /> },
  ] },
  { group: 'More', items: [
    { key: 'callbacks', label: 'Callbacks', permission: null, view: () => <Records kind="callbacks" /> },
    { key: 'blacklist', label: 'Blacklist', permission: 'compliance.read', view: () => <SuppressionRegister blacklist /> },
    { key: 'compliance', label: 'Compliance', permission: 'compliance.read', view: () => <CompliancePage /> },
  ] },
]

/** One Lists module: the menu on the left, the chosen screen on the right (the same layout as Reports). */
export function LeadsHub() {
  const { session } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const [chosen, setChosen] = useState(params.get('tab') ?? '')   // kept here: the screens on the right use the address query for their own state
  const menu = useMemo(() => MENU.map((g) => ({ ...g, items: g.items.filter((i) => !i.permission || session?.permissions.includes(i.permission)) })).filter((g) => g.items.length > 0), [session])
  const visible = menu.flatMap((g) => g.items)
  const item = visible.find((i) => i.key === chosen) ?? visible[0]
  if (!item) return <EmptyState title="You have no list screens to open" />
  return (
    <div className="vr leads-hub">
      <nav className="vr-menu" aria-label="Lists">
        {menu.map((g) => (
          <div key={g.group}>
            <h3>{g.group}</h3>
            {g.items.map((i) => <button key={i.key} type="button" className={i.key === item.key ? 'on' : ''} onClick={() => { setChosen(i.key); setParams(i.action ? { action: i.action } : {}) }}>{i.label}</button>)}
          </div>
        ))}
      </nav>
      <section className="vr-main" key={item.key}>{item.key === 'add-lead'
        ? <UploadLeads onOpenList={(id) => { setChosen('lists'); setParams({ list: String(id) }) }} onNewList={() => { setChosen('add-list'); setParams({ action: 'new-list' }) }} />
        : item.view()}</section>
    </div>
  )
}
