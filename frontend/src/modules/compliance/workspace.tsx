import { useState } from 'react'
import { Ban, ShieldCheck } from 'lucide-react'
import { SuppressionRegister } from './SuppressionRegister'
import { DncNumbers } from '../dnc/DncModule'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { DataTable } from '../../DataTable'
import { readDirectory } from '../organizations/directory'
import { z } from 'zod'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, Modal, PageHeader, Skeleton, Status, Tabs } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'
import { ActionForm, Register, type FormValues } from '../RegisterTools'

interface Consent {
  id: number
  subject_ref: string
  scope: string
  evidence_ref: string
  expires_at: string
  revoked_at: string | null
}
interface Suppression {
  reason:string|null
  id: number
  subject_ref: string
  source: string
  recorded_at: string
}
const subject = z
  .string()
  .regex(/^sub_[a-z0-9][a-z0-9_-]{0,74}$/, 'Use a synthetic reference beginning with sub_')
const scopes = ['outbound', 'callback', 'recording']
const subjects = (raw: string) =>
  raw
    .split(/[,\n]/)
    .map((value) => value.trim())
    .filter(Boolean)
const subjectField = {
  name: 'subject_ref',
  label: 'Subject reference',
  help: 'Use an opaque synthetic reference, such as sub_sample.',
}
const scopeField = { name: 'scope', label: 'Consent scope', options: scopes }
const consentColumns = [
  { id: 'subject', label: 'Subject', value: (r: Consent) => r.subject_ref },
  { id: 'scope', label: 'Scope', value: (r: Consent) => r.scope },
  { id: 'evidence', label: 'Evidence reference', value: (r: Consent) => r.evidence_ref },
  { id: 'expiry', label: 'Expires', value: (r: Consent) => new Date(r.expires_at).toLocaleDateString() },
  {
    id: 'state',
    label: 'Consent',
    value: (r: Consent) =>
      r.revoked_at ? 'Revoked' : Date.parse(r.expires_at) <= Date.now() ? 'Expired' : 'Recorded',
  },
]
export function CompliancePage() {
  const { orgId, organizations, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const [tab, setTab] = useState('consents')
  const [action, setAction] = useState('')
  const [revoke, setRevoke] = useState<number | null>(null)
  const [decision, setDecision] = useState('')
  const base = '/api/v1/organizations/' + orgId + '/compliance/'
  const suppressions=useQuery({queryKey:['register',base+'suppressions','all'],enabled:tab==='suppressions',
    queryFn:({signal})=>readDirectory<Suppression>(base+'suppressions',signal)})
  const membership = organizations.find((org) => org.id === orgId)?.role
  const manage = Boolean(
    session?.permissions.includes('compliance.manage') && ['owner', 'manager'].includes(membership ?? ''),
  )
  async function submit(path: string, body: unknown) {
    await apiRequest(base + path, { method: 'POST', body: JSON.stringify(body) })
    await cache.invalidateQueries({ queryKey: ['register', base + tab] })
    await cache.invalidateQueries({ queryKey: ['overview'] })
    notify('Compliance register updated')
  }
  const grant = (v: FormValues) =>
    submit('consents', {
      ...v,
      expires_at: new Date(v.expires_at ?? '').toISOString(),
      retention_review_at: new Date(v.retention_review_at ?? '').toISOString(),
    })
  return (
    <div className="grid gap-6">
      <PageHeader
        title="Compliance"
        description="Consent evidence, suppression and eligibility for this organization"
      >
        <Button onClick={() => setAction('evaluate')}>Check eligibility</Button>
        {manage && (
          <Button variant="primary" onClick={() => setAction(tab === 'suppressions' ? 'import' : 'grant')}>
            {tab === 'suppressions' ? 'Import suppression' : 'Record consent'}
          </Button>
        )}
      </PageHeader>
      <Tabs
        label="Compliance registers"
        value={tab}
        onChange={setTab}
        tabs={[
          { id: 'consents', label: 'Consent records' },
          { id: 'suppressions', label: 'Do not contact' },
          ...(['owner', 'manager'].includes(membership ?? '')
            ? [{ id: 'retention-review', label: 'Retention review' }]
            : []),
        ]}
      />
      {tab === 'suppressions' ? (
        <>{suppressions.isPending?<Skeleton/>:suppressions.isError?<ErrorState message={suppressions.error.message} retry={()=>void suppressions.refetch()}/>:<DataTable<Suppression>
          title="Suppression register"
          date={r=>r.recorded_at} rows={suppressions.data} rowId={r=>r.id} pageSize={25}
          filter={{label:'Source',options:[...new Set(suppressions.data.map(r=>r.source))].sort().map(value=>({value,label:value})),match:(r,v)=>r.source===v}}
          empty="No suppressed subjects"
          columns={[
            { id: 'subject', label: 'Subject', value: (r) => r.subject_ref },
            { id: 'source', label: 'Source', value: (r) => r.source },
            { id: 'reason', label: 'Reason', value: (r) => r.reason??'—' },
            { id: 'time', label: 'Recorded', value: (r) => new Date(r.recorded_at).toLocaleString() },
          ]}
        />}</>
      ) : (
        <Register<Consent>
          dated
          key={base + tab}
          title={tab === 'consents' ? 'Consent records' : 'Evidence due for review'}
          url={base + tab}
          empty={tab === 'consents' ? 'No consent recorded' : 'No evidence due for review'}
          columns={consentColumns}
          actions={
            manage
              ? (r) => !r.revoked_at && <Button onClick={() => setRevoke(r.id)}>Revoke</Button>
              : undefined
          }
        />
      )}
      {action === 'grant' && (
        <ActionForm
          title="Record consent"
          onClose={() => setAction('')}
          fields={[
            subjectField,
            scopeField,
            { name: 'source', label: 'Evidence source', options: ['lab', 'request', 'import'] },
            {
              name: 'evidence_ref',
              label: 'Evidence reference',
              help: 'Use an opaque evidence ID beginning with ev_.',
            },
            { name: 'expires_at', label: 'Consent expiry', type: 'datetime-local' },
            { name: 'retention_review_at', label: 'Retention review date', type: 'datetime-local' },
          ]}
          schema={z.object({
            subject_ref: subject,
            evidence_ref: z.string().regex(/^ev_[a-z0-9][a-z0-9_-]{0,75}$/),
            expires_at: z.string().min(1),
            retention_review_at: z.string().min(1),
          })}
          onSave={grant}
        />
      )}
      {action === 'import' && (
        <ActionForm
          title="Import suppression"
          submitLabel="Import"
          onClose={() => setAction('')}
          fields={[
            {
              name: 'subjects',
              label: 'Subject references',
              type: 'multiline',
              help: 'One reference per line. Existing entries are counted as duplicates.',
            },
            {name:'reason',label:'Reason',optional:true},
          ]}
          schema={z.object({
            subjects: z
              .string()
              .refine(
                (v) => z.array(subject).min(1).max(250).safeParse(subjects(v)).success,
                'Enter 1–250 valid synthetic references',
              ),
          })}
          onSave={async (v) => {
            const { data } = await apiRequest<{ added: number; duplicates: number }>(
              base + 'suppressions/import',
              { method: 'POST', body: JSON.stringify({ subjects: subjects(v.subjects ?? ''),...v.reason?{reason:v.reason}:{} }) },
            )
            await cache.invalidateQueries({ queryKey: ['register', base + tab] })
            notify(data.added + ' added · ' + data.duplicates + ' duplicates')
          }}
        />
      )}
      {action === 'evaluate' && (
        <ActionForm
          title="Check eligibility"
          submitLabel="Check"
          onClose={() => setAction('')}
          fields={[subjectField, scopeField]}
          schema={z.object({ subject_ref: subject })}
          onSave={async (v) => {
            const { data } = await apiRequest<{ eligible: boolean; reason: string }>(base + 'eligibility', {
              method: 'POST',
              body: JSON.stringify(v),
            })
            setDecision(data.reason.replaceAll('_', ' '))
          }}
        />
      )}
      {decision && (
        <Modal title="Eligibility decision" onClose={() => setDecision('')}>
          <Status tone="warn">Ineligible</Status>
          <p>Reason: {decision}</p>
        </Modal>
      )}
      {revoke !== null && (
        <ActionForm
          title="Revoke consent"
          submitLabel="Confirm revocation"
          onClose={() => setRevoke(null)}
          fields={[]}
          schema={z.object({})}
          onSave={() => submit('consents/' + revoke + '/revoke', {})}
        />
      )}
    </div>
  )
}
export default [
  { path: '/dnc', title: 'Add DNC Number', group: 'Lists', icon: ShieldCheck, authenticated: true,
    requiresOrg: true, permission: 'compliance.read', Component: DncNumbers },
  { path: '/suppressions', title: 'Suppressions', group: 'Lists', icon: ShieldCheck, authenticated: true,
    requiresOrg: true, permission: 'compliance.read', Component: SuppressionRegister },
  { path: '/blacklist', title: 'Blacklist', group: 'Lists', icon: Ban, authenticated: true,
    requiresOrg: true, permission: 'compliance.read', Component: () => <SuppressionRegister blacklist/> },
  {
    path: '/compliance',
    title: 'Compliance',
    group: 'Operations',
    icon: ShieldCheck,
    authenticated: true,
    requiresOrg: true,
    permission: 'compliance.read',
    Component: CompliancePage,
  },
] satisfies WorkspacePage[]
