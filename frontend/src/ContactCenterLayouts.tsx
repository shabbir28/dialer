import { lazy, Suspense, useEffect, useState, type ReactNode } from 'react'
import { BrandMark } from './BrandMark'
import { AsciiBackdrop } from './AsciiBackdrop'
import { RadioTower, ClipboardList, PhoneIncoming, LogOut } from 'lucide-react'
import { Link, NavLink, useLocation } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { readDirectory } from './modules/organizations/directory'
import { renderScript } from './modules/management/settings-model'
import { useWorkspace } from './workspace-context'
import { isCustomRole } from './workspace-types'
import { Button, EmptyState, ErrorState, PageHeader, Skeleton, ThemeButton } from './ui'

const Monitor = lazy(() => import('./modules/monitoring/Monitor'))
const Reports = lazy(() =>
  import('./modules/reports/workspace').then((m) => ({ default: m.default[0]!.Component })),
)
export function Brand() {
  return (
    <div className="product-brand brand-logo" aria-label="Dialvora">
      <BrandMark />
    </div>
  )
}
export function AuthLayout({ children }: { children: ReactNode }) {
  useEffect(() => {
    document.title = 'Sign in · Dialvora'
  }, [])
  return (
    <main className="signin-canvas">
      <AsciiBackdrop />
      <div className="signin-glow" aria-hidden="true" />
      <div className="signin-theme"><ThemeButton /></div>
      <div className="signin-panel">
        <header className="signin-bar"><Brand /></header>
        <div className="signin-body">{children}</div>
      </div>
    </main>
  )
}
export function ConsoleFrame({
  name,
  children,
  requiresOrg = true,
  badge,
}: {
  name: string
  children: ReactNode
  requiresOrg?: boolean
  badge?: ReactNode
}) {
  const { session, organizations, orgId, selectOrganization, signOut, directoryState, refreshOrganizations } =
    useWorkspace()
  const [failure, setFailure] = useState(false)
  useEffect(() => {
    document.title = name + ' · Dialvora'
  }, [name])
  return (
    <div className="station">
      <header className="station-head">
        <div className="station-identity">
          <Brand />
          <strong>{name}</strong>
          {badge}
        </div>
        <nav className="station-actions" aria-label="Portal navigation">
          <ThemeButton/>
          {session?.permissions.includes('identity.users.read') && <Link to="/admin/dashboard">Administration</Link>}
          {session && !isCustomRole(session.role) && session.role !== 'super_admin' && session.role !== 'agent' && <Link to="/tools">Permitted modules</Link>}
          {session?.permissions.includes('agents.read') && name !== 'Agent Screen' && (
            <Link to="/agent">Agent Screen</Link>
          )}
          {session?.permissions.includes('monitoring.read') && name !== 'Supervisor console' && (
            <Link to="/supervisor">Supervision</Link>
          )}
          <button onClick={() => void signOut().catch(() => setFailure(true))}>
            <LogOut size={16} />
            Sign out
          </button>
        </nav>
      </header>
      <main>
        {organizations.length > 1 && <div className="station-context">
          <label>
            Workspace{' '}
            <select
              aria-label="Switch workspace"
              value={orgId ?? ''}
              onChange={(e) => selectOrganization(Number(e.target.value))}
            >
              {organizations.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.name}
                </option>
              ))}
            </select>
          </label>
        </div>}
        {failure && <ErrorState message="Sign-out could not be confirmed. Try again." />}
        {!requiresOrg ? (
          children
        ) : directoryState === 'error' ? (
          <ErrorState message="Could not load memberships." retry={() => void refreshOrganizations()} />
        ) : directoryState === 'loading' ? (
          <Skeleton />
        ) : orgId === null ? (
          <EmptyState title="An organization membership is required" />
        ) : (
          <section key={orgId}>{children}</section>
        )}
      </main>
    </div>
  )
}
const sample = {
  reference: 'TRAIN-014',
  customer: 'Morgan Ellis',
  topic: 'Service follow-up',
  script:
    'Confirm the purpose of the scheduled follow-up. Ask whether the customer has received the service information and record their preferred next step.',
}
export function ScriptPreview() {
  const scripts = useRehearsalRecords('agent-scripts','campaigns.read')
  const [selected,setSelected] = useState('')
  const script = scripts.data?.find(row => String(row.id) === selected)
  return (
    <section className="panel">
      <div className="panel-heading">
          <h2>{script?.name ?? 'Service follow-up'}</h2>
        <ClipboardList />
      </div>
      <div className="p-6">
          {scripts.isError && <ErrorState message="Could not load organization scripts." retry={()=>void scripts.refetch()}/>}
          {Boolean(scripts.data?.length) && <label>Training script
            <select value={selected} onChange={e=>setSelected(e.target.value)}>
              <option value="">Service follow-up</option>
              {scripts.data?.map(row=><option key={row.id} value={row.id}>{row.name}</option>)}
            </select></label>}
          <p className="whitespace-pre-line">{renderScript(script?.fields.wording ?? sample.script)}</p>
        <p className="mt-4 text-muted">Training script · browser preview</p>
      </div>
    </section>
  )
}
function useRehearsalRecords(kind:string, permission:string) {
  const {orgId,session}=useWorkspace()
  const register = kind === 'agent-scripts' ? 'configuration-references' : 'configuration'
  const url='/api/v1/organizations/'+orgId+'/'+register+'/'+kind
  return useQuery({queryKey:['register',url,'all'], enabled:Boolean(orgId && session?.permissions.includes(permission)),
    queryFn:({signal})=>readDirectory<{id:number;name:string;fields:Record<string,string>}>(url,signal)})
}
function AgentExercise() {
  const outcomes = useRehearsalRecords('disposition-codes','callbacks.read')
  const [stage, setStage] = useState('Preview'),
    [notes, setNotes] = useState(''),
    [outcome, setOutcome] = useState('')
  return (
    <>
      <PageHeader
        title="Agent console"
        description="Practice a service follow-up with an assigned synthetic contact."
      />
      <div className="station-grid">
        <section className="panel">
          <div className="panel-heading">
            <h2>Assigned contact</h2>
            <PhoneIncoming />
          </div>
          <div className="station-details">
            <strong>{sample.customer}</strong>
            <span>
              {sample.reference} · {sample.topic}
            </span>
            <label>
              Call-state preview
              <select value={stage} onChange={(e) => setStage(e.target.value)}>
                {['Preview', 'Connected', 'Wrap-up'].map((x) => (
                  <option key={x}>{x}</option>
                ))}
              </select>
            </label>
            <p>
              Agent status ·{' '}
              {stage === 'Preview'
                ? 'Available'
                : stage === 'Connected'
                  ? 'In conversation'
                  : 'After-call work'}
            </p>
          </div>
        </section>
        <ScriptPreview />
        <section className="panel station-entry">
          <div className="panel-heading">
            <h2>After-call notes</h2>
          </div>
          <div className="station-details">
            <label>
              Training notes
              <textarea value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} />
            </label>
            <label>
              Disposition preview
              <select value={outcome} onChange={(e) => setOutcome(e.target.value)}>
                <option value="">Select outcome</option>
                <option>Information provided</option>
                <option>Follow-up requested</option>
                {outcomes.data?.map(row=><option key={row.id} value={'code-'+row.id}>{row.name} · {row.fields.code}</option>)}
              </select>
            </label>
            {outcomes.isError && <ErrorState message="Could not load organization disposition codes." retry={()=>void outcomes.refetch()}/>}
            <p>Notes and selections last for this exercise only.</p>
            <Button
              onClick={() => {
                setStage('Preview')
                setNotes('')
                setOutcome('')
              }}
              disabled={!notes && !outcome && stage === 'Preview'}
            >
              Reset exercise
            </Button>
          </div>
        </section>
      </div>
    </>
  )
}
export function AgentLayout() {
  const {orgId}=useWorkspace()
  return (
    <ConsoleFrame name="Agent Screen">
      <AgentExercise key={orgId} />
    </ConsoleFrame>
  )
}
export function SupervisorLayout() {
  const { session } = useWorkspace()
  const reports = useLocation().pathname.endsWith('/reports')
  const allowed = session?.permissions.includes(reports ? 'reports.read' : 'monitoring.read')
  return (
    <ConsoleFrame name="Supervisor console">
      <nav className="station-tabs">
        {session?.permissions.includes('monitoring.read') && (
          <NavLink end to="/supervisor">
            <RadioTower size={16} />
            Real-time monitoring
          </NavLink>
        )}
        {session?.permissions.includes('reports.read') && (
          <NavLink to="/supervisor/reports">Operational reports</NavLink>
        )}
      </nav>
      {allowed ? (
        <Suspense fallback={<Skeleton />}>{reports ? <Reports /> : <Monitor />}</Suspense>
      ) : (
        <ErrorState message="You do not have permission to view this report." />
      )}
    </ConsoleFrame>
  )
}
