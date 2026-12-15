import { useMemo, useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router-dom'
import { EmptyState } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { Records } from '../callbacks/workspace'
import { CompliancePage } from '../compliance/workspace'
import { SuppressionRegister } from '../compliance/SuppressionRegister'
import { DncNumbers } from '../dnc/DncModule'
import { AddLead } from './AddLead'
import { LeadLoader } from './LeadLoader'
import { SearchLead } from './SearchLead'
import { Leads } from './workspace'
import '../reports/vicidial-reports.css'

type Permission = 'leads.read' | 'leads.manage' | 'compliance.read' | null
const MENU: { group: string; items: { key: string; label: string; permission: Permission; view: () => ReactNode }[] }[] = [
  { group: 'Find', items: [
    { key: 'search', label: 'Search For A Lead', permission: 'leads.read', view: () => <SearchLead /> },
    { key: 'lists', label: 'Lists', permission: 'leads.read', view: () => <Leads /> },
  ] },
  { group: 'Add leads', items: [
    { key: 'add', label: 'Add A New Lead', permission: 'leads.manage', view: () => <AddLead /> },
    { key: 'load', label: 'Load New Leads', permission: 'leads.manage', view: () => <LeadLoader /> },
  ] },
  { group: 'Follow up', items: [
    { key: 'callbacks', label: 'Callbacks', permission: null, view: () => <Records kind="callbacks" /> },
  ] },
  { group: 'Compliance', items: [
    { key: 'dnc', label: 'Add DNC Number', permission: 'compliance.read', view: () => <DncNumbers /> },
    { key: 'blacklist', label: 'Blacklist', permission: 'compliance.read', view: () => <SuppressionRegister blacklist /> },
    { key: 'compliance', label: 'Compliance', permission: 'compliance.read', view: () => <CompliancePage /> },
  ] },
]

/** One Leads module: the menu on the left, the chosen screen on the right (the same layout as Reports). */
export function LeadsHub() {
  const { session } = useWorkspace()
  const [params, setParams] = useSearchParams()
  const [chosen, setChosen] = useState(params.get('tab') ?? '')   // kept here: the screens on the right use the address query for their own state
  const menu = useMemo(() => MENU.map((g) => ({ ...g, items: g.items.filter((i) => !i.permission || session?.permissions.includes(i.permission)) })).filter((g) => g.items.length > 0), [session])
  const visible = menu.flatMap((g) => g.items)
  const item = visible.find((i) => i.key === chosen) ?? visible[0]
  if (!item) return <EmptyState title="You have no lead screens to open" />
  return (
    <div className="vr leads-hub">
      <nav className="vr-menu" aria-label="Leads">
        {menu.map((g) => (
          <div key={g.group}>
            <h3>{g.group}</h3>
            {g.items.map((i) => <button key={i.key} type="button" className={i.key === item.key ? 'on' : ''} onClick={() => { setChosen(i.key); setParams({}) }}>{i.label}</button>)}
          </div>
        ))}
      </nav>
      <section className="vr-main" key={item.key}>{item.view()}</section>
    </div>
  )
}
