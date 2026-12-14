import { useState } from 'react'
import { AudioLines } from 'lucide-react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { z } from 'zod'
import { ActionForm, Register } from '../RegisterTools'
import { readDirectory } from '../organizations/directory'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { Button, ErrorState, Modal, PageHeader, Tabs } from '../../ui'
import type { WorkspacePage } from '../../workspace-types'

interface Recording {
  id: number
  label: string
  call_id: number
  subject_ref: string
  retain_until: string
}
interface Rubric {
  id: number
  name: string
  criteria: string[]
  weights?: Record<string, number> | null
  critical?: string[]
}
interface Evaluation {
  id: number
  revision: number
  template_id: number
  reviewer_id: number
  scores: Record<string, number>
  weighted_score?: number
  critical_failed?: boolean
  critical_failures?: string[]
}
function Recordings() {
  const { orgId, session, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/'
  const [section, setSection] = useState('recordings'),
    [form, setForm] = useState(''),
    [record, setRecord] = useState<Recording | null>(null)
  const [rubric, setRubric] = useState<Rubric | null>(null),
    [audio, setAudio] = useState(''),
    [issue, setIssue] = useState(''),
    [busy, setBusy] = useState(false)
  const manage =
    session?.permissions.includes('recordings.manage') &&
    ['owner', 'manager'].includes(organizations.find((o) => o.id === orgId)?.role ?? '')
  const reviewer = session?.permissions.includes('qa.review') === true
  const choices = useQuery({
    queryKey: ['qa-template-list', orgId],
    enabled: reviewer,
    queryFn: ({ signal }) => readDirectory<Rubric>(base + 'qa-templates', signal),
  })
  const calls = useQuery({
    queryKey: ['media-call-list', orgId],
    enabled: form === 'metadata',
    queryFn: ({ signal }) =>
      readDirectory<{ id: number; correlation_id: string }>(base + 'calls', signal),
  })
  const evaluations = useQuery({
    queryKey: ['qa-scores', orgId, record?.id],
    enabled: !!record && reviewer,
    queryFn: ({ signal }) =>
      readDirectory<Evaluation>(base + 'recordings/' + record?.id + '/evaluations', signal),
  })
  const clear = () => {
    setForm('')
    setRubric(null)
  }
  async function refresh(text: string) {
    await Promise.all([
      cache.invalidateQueries({ queryKey: ['register'] }),
      cache.invalidateQueries({ queryKey: ['qa-scores'] }),
      cache.invalidateQueries({ queryKey: ['qa-template-list'] }),
    ])
    notify(text)
  }
  async function play(row: Recording) {
    setBusy(true)
    setIssue('')
    try {
      const path = base + 'recordings/' + row.id + '/'
      const { data } = await apiRequest<{ grant: string }>(path + 'grants', { method: 'POST', body: '{}' })
      const response = await apiRequest<{ media_type: string; audio_base64: string }>(path + 'playback', {
        method: 'POST',
        body: JSON.stringify({ grant: data.grant }),
      })
      setAudio(response.data.audio_base64)
    } catch (e) {
      setIssue(e instanceof Error ? e.message : 'Playback unavailable')
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="grid gap-6">
      <PageHeader
        title={record ? record.label : 'Recordings and QA'}
        description="Private metadata and quality reviews for synthetic recordings"
      >
        {record ? (
          <Button
            onClick={() => {
              setRecord(null)
              clear()
            }}
          >
            All recordings
          </Button>
        ) : (
          manage && (
            <Button
              variant="primary"
              onClick={() => setForm(section === 'recordings' ? 'metadata' : 'template')}
            >
              {section === 'recordings' ? 'Register sample' : 'New QA template'}
            </Button>
          )
        )}
      </PageHeader>
      {!record && reviewer && (
        <Tabs
          label="Recording views"
          tabs={[
            { id: 'recordings', label: 'Recording metadata' },
            { id: 'templates', label: 'QA templates' },
          ]}
          value={section}
          onChange={setSection}
        />
      )}
      {issue && <ErrorState message={issue} />}
      {busy && <p role="status">Checking playback access…</p>}
      {record ? (
        <>
          <label>
            Review template{' '}
            <select
              value={rubric?.id ?? ''}
              onChange={(e) =>
                setRubric(choices.data?.find((t) => t.id === Number(e.target.value)) ?? null)
              }
            >
              <option value="">Select a rubric</option>
              {choices.data?.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.name}
                </option>
              ))}
            </select>
          </label>
          {choices.isError && <ErrorState message={choices.error.message} retry={() => void choices.refetch()} />}
          {evaluations.isError && <ErrorState message={evaluations.error.message} retry={() => void evaluations.refetch()} />}
          <Button disabled={!rubric || !evaluations.data} onClick={() => setForm('score')}>
            Record evaluation
          </Button>
          <Register<Evaluation>
            dated
            key={record.id}
            title="Evaluation history"
            url={base + 'recordings/' + record.id + '/evaluations'}
            empty="No QA evaluations"
            columns={[
              { id: 'revision', label: 'Revision', value: (r) => r.revision },
              {
                id: 'rubric',
                label: 'Template',
                value: (r) => choices.data?.find((t) => t.id === r.template_id)?.name ?? r.template_id,
              },
              { id: 'reviewer', label: 'Reviewer ID', value: (r) => r.reviewer_id },
              { id: 'total', label: 'Score (0-100)', value: (r) => r.weighted_score ?? '—' },
              {
                id: 'compliance',
                label: 'Compliance',
                value: (r) => (r.critical_failed ? 'Critical failure' : 'No critical failure'),
                render: (r) => (r.critical_failed ? <strong role="status">Critical failure: {r.critical_failures?.join(', ')}</strong> : 'No critical failure'),
              },
              {
                id: 'score',
                label: 'Scores',
                value: (r) =>
                  Object.entries(r.scores)
                    .map(([k, n]) => k + ' ' + n + '/5')
                    .join(' · '),
              },
            ]}
          />
        </>
      ) : section === 'templates' ? (
        <Register<Rubric>
          title="QA templates"
          url={base + 'qa-templates'}
          empty="No QA templates"
          columns={[
            { id: 'name', label: 'Template', value: (r) => r.name },
            { id: 'criteria', label: 'Criteria', value: (r) => r.criteria.join(', ') },
            { id: 'weights', label: 'Weights', value: (r) => (r.weights ? Object.entries(r.weights).map(([k, n]) => k + ' ' + n + '%').join(' · ') : 'Equal') },
            { id: 'critical', label: 'Critical', value: (r) => (r.critical?.length ? r.critical.join(', ') : '—') },
          ]}
        />
      ) : (
        <Register<Recording>
          title="Synthetic recording metadata"
          url={base + 'recordings'}
          empty="No registered recordings"
          columns={[
            { id: 'label', label: 'Recording', value: (r) => r.label },
            { id: 'subject', label: 'Subject', value: (r) => r.subject_ref },
            {
              id: 'retention',
              label: 'Retain until',
              value: (r) => new Date(r.retain_until).toLocaleDateString(),
            },
          ]}
          actions={
            reviewer
              ? (r) => (
                  <>
                    <Button disabled={busy} onClick={() => void play(r)}>
                      Play sample
                    </Button>
                    <Button onClick={() => setRecord(r)}>Review QA</Button>
                  </>
                )
              : undefined
          }
        />
      )}
      {form === 'metadata' &&
        (calls.isPending ? (
          <p role="status">Loading simulated calls…</p>
        ) : calls.isError ? (
          <ErrorState message={calls.error.message} />
        ) : !calls.data.length ? (
          <div className="panel p-4">
            Replay a synthetic call before registering its sample. <Button onClick={clear}>Close</Button>
          </div>
        ) : (
          <ActionForm
            title="Register synthetic sample"
            fields={[
              {
                name: 'call_id',
                label: 'Simulated call',
                options: calls.data.map((c) => ({ value: String(c.id), label: c.correlation_id })),
              },
              { name: 'label', label: 'Recording label' },
              { name: 'subject_ref', label: 'Synthetic subject reference' },
              { name: 'retain_until', label: 'Retention end', type: 'datetime-local' },
            ]}
            schema={z.object({
              subject_ref: z.string().regex(/^sub_[a-z0-9][a-z0-9_-]{0,74}$/),
              label: z.string().min(1).max(100),
            })}
            onClose={clear}
            onSave={async (v) => {
              await apiRequest(base + 'recordings', {
                method: 'POST',
                body: JSON.stringify({
                  ...v,
                  call_id: Number(v.call_id),
                  retain_until: new Date(v.retain_until ?? '').toISOString(),
                }),
              })
              await refresh('Synthetic sample registered')
            }}
          />
        ))}
      {form === 'template' && (
        <ActionForm
          title="New QA template"
          fields={[
            { name: 'name', label: 'Template name' },
            {
              name: 'criteria',
              label: 'Criteria',
              help: 'Comma-separated lowercase criterion names. Each is scored from 0 to 5.',
            },
            { name: 'weights', label: 'Weights (optional)', help: 'name:percent pairs adding up to 100, for example clarity:60, accuracy:40. Leave empty for equal weights.' },
            { name: 'critical', label: 'Critical criteria (optional)', help: 'Comma-separated. A score of 0 on one of these is flagged as a compliance failure, whatever the total.' },
          ]}
          schema={z.object({ name: z.string().min(1), criteria: z.string().min(1), weights: z.string().optional(), critical: z.string().optional() })}
          onClose={clear}
          onSave={async (v) => {
            await apiRequest(base + 'qa-templates', {
              method: 'POST',
              body: JSON.stringify({
                name: v.name,
                criteria: (v.criteria ?? '').split(',').map((x) => x.trim()),
                ...(v.weights?.trim() ? { weights: Object.fromEntries(v.weights.split(',').map((pair) => { const [key, value] = pair.split(':'); return [(key ?? '').trim(), Number(value)] })) } : {}),
                ...(v.critical?.trim() ? { critical: v.critical.split(',').map((x) => x.trim()) } : {}),
              }),
            })
            await refresh('Template saved')
          }}
        />
      )}
      {form === 'score' && rubric && record && (
        <ActionForm
          title={rubric.name}
          fields={rubric.criteria.map((c) => ({
            name: c,
            label: c,
            options: ['0', '1', '2', '3', '4', '5'],
          }))}
          schema={z.object({})}
          onClose={clear}
          onSave={async (v) => {
            const last =
              evaluations.data?.find((e) => e.template_id === rubric.id && e.reviewer_id === session?.id)
                ?.revision ?? 0
            await apiRequest(base + 'recordings/' + record.id + '/evaluations', {
              method: 'POST',
              body: JSON.stringify({
                template_id: rubric.id,
                base_revision: last,
                scores: Object.fromEntries(rubric.criteria.map((c) => [c, Number(v[c])])),
              }),
            })
            await refresh('Evaluation recorded')
          }}
        />
      )}
      {audio && (
        <Modal title="Synthetic calibration sample" onClose={() => setAudio('')}>
          <audio controls aria-label="Synthetic calibration tone" src={'data:audio/wav;base64,' + audio} />
        </Modal>
      )}
    </div>
  )
}
export default [
  {
    path: '/recordings',
    title: 'Call Recordings & QA',
    group: 'Operations',
    icon: AudioLines,
    Component: Recordings,
    requiresOrg: true,
    authenticated: true,
    permission: 'recordings.read',
  },
] satisfies WorkspacePage[]
