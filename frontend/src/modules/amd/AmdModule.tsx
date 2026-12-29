import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Download, X } from 'lucide-react'
import { Pagination, usePaged } from '../../Pagination'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import './amd.css'

interface Step {
  step: 'key' | 'register' | 'connect' | 'script' | 'database' | 'listener' | 'dialplan'
  number: number
  ok: boolean
  checked: boolean
  http_status: number | null
  message: string
  result: string | null
  checked_at: string | null
  runnable: boolean
  script_path: string | null
}
interface AmdStatus { steps: Step[]; ready: boolean }
type AmdCalls = 'auto' | 'manual' | 'both'
interface AmdCampaign { id: number; name: string; amd_enabled: boolean; amd_calls: AmdCalls; machines_today: number }
interface AmdResult { id: number; kind: 'auto' | 'manual'; status: 'HUMAN' | 'MACHINE' | 'UNSURE'; cause: string | null; number: string; campaign: string | null; at: string }

function exportResults(rows: AmdResult[]) {
  const cell = (value: string) => '"' + value.replace(/"/g, '""') + '"'
  const lines = [['Time', 'Campaign', 'Call', 'Number', 'Result'].join(','), ...rows.map(row => [new Date(row.at).toLocaleString(), row.campaign ?? '', row.kind === 'auto' ? 'Auto' : 'Manual', row.number,
    row.status === 'MACHINE' ? 'Machine' : row.status === 'HUMAN' ? 'Human' : 'Not sure'].map(cell).join(','))]
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }))
  link.download = 'amd-results-' + new Date().toISOString().slice(0, 10) + '.csv'
  link.click()
  URL.revokeObjectURL(link.href)
}

const titles: Record<Step['step'], string> = {
  key: 'Put the AMDY API key on the server',
  register: 'Register this server with AMDY',
  connect: 'Test the detection stream',
  script: 'Install the detection script',
  database: 'Update the database',
  listener: 'Let the call listener hear AMD events',
  dialplan: 'Add the hook to the dialplan',
}
const dialplan = `; the full file is infrastructure/asterisk/extensions_dialer.conf
; in [dialer-auto], between MixMonitor and Queue
 same => n,GotoIf($["\${AMD_ON}" != "1"]?queue)
 same => n,EAGI(amdy-amd.py)
 same => n,GotoIf($["\${AMDSTATUS}" = "MACHINE"]?machine)
 same => n(queue),Queue(\${EXTEN},,,,120,,,dialer-autohdr^s^1)
 same => n,Hangup()
 same => n(machine),UserEvent(AmdMachine,Queue: \${EXTEN},Number: \${AUTO_DEST})
 same => n,Hangup()`

function Code({ children }: { children: string }) {
  return <pre className="amd-code"><code>{children}</code></pre>
}

export function AmdModule() {
  const { orgId, notify } = useWorkspace()
  const cache = useQueryClient()
  const url = '/api/v1/organizations/' + orgId + '/amd'
  const status = useQuery({ queryKey: ['amd', orgId], enabled: !!orgId, queryFn: ({ signal }) => apiRequest<AmdStatus>(url, { signal }).then(reply => reply.data) })
  const refresh = (data: AmdStatus) => cache.setQueryData(['amd', orgId], data)
  const run = useMutation({
    mutationFn: (step: 'register' | 'connect') => apiRequest<AmdStatus>(url + '/checks/' + step, { method: 'POST', body: '{}' }).then(reply => reply.data),
    onSuccess: (data, step) => {
      refresh(data)
      const row = data.steps.find(item => item.step === step)
      notify(row?.ok ? 'Step ' + row.number + ' passed' : 'Step ' + (row?.number ?? '') + ' did not pass')
    },
    onError: error => notify(error instanceof Error ? error.message : 'The check could not run'),
  })
  const campaigns = useQuery({ queryKey: ['amd-campaigns', orgId], enabled: !!orgId, queryFn: ({ signal }) => apiRequest<AmdCampaign[]>(url + '/campaigns', { signal }).then(reply => reply.data) })
  const switchCampaign = useMutation({
    mutationFn: ({ campaign, ...change }: { campaign: number | null; enabled?: boolean; calls?: AmdCalls }) =>
      apiRequest<AmdCampaign[]>(url + '/campaigns' + (campaign === null ? '' : '/' + campaign), { method: 'PUT', body: JSON.stringify(change) }).then(reply => reply.data),
    onSuccess: data => { cache.setQueryData(['amd-campaigns', orgId], data); notify('AMD saved') },
    onError: error => notify(error instanceof Error ? error.message : 'Could not save'),
  })
  const results = useQuery({ queryKey: ['amd-results', orgId], enabled: !!orgId, refetchInterval: 15000, queryFn: ({ signal }) => apiRequest<AmdResult[]>(url + '/results', { signal }).then(reply => reply.data) })
  const paged = usePaged(results.data ?? [], 5)
  const busy = run.isPending
  const steps = status.data?.steps ?? []
  const done = steps.filter(step => step.ok).length

  function actions(step: Step) {
    switch (step.step) {
      case 'key': return <>
        <p>On the server, add one line to <code>backend/.env</code>. The key stays on the server and is never shown here.</p>
        <Code>{'AMDY_API_KEY=<your key from app.amdy.io, it starts with amd_live_>'}</Code>
        <p>Then reload the settings: <code>php artisan config:cache</code> and restart PHP-FPM.</p>
        <Button onClick={() => void status.refetch()} disabled={status.isFetching}>Check again</Button>
      </>
      case 'register': return <>
        <p>AMDY only answers calls from registered addresses. This sends one request to <code>app.amdy.io</code> and expects <strong>HTTP 200</strong>.</p>
        <Button variant="primary" disabled={!step.runnable || busy} onClick={() => run.mutate('register')}>Register this server</Button>
      </>
      case 'connect': return <>
        <p>Opens the detection stream, sends one second of silence and expects a classification back (for example <code>SILENCE-1.00-0.99</code>). Needs step 2.</p>
        <Button variant="primary" disabled={!step.runnable || busy} onClick={() => run.mutate('connect')}>Run detection test</Button>
      </>
      case 'script': return <>
        <p>On the Asterisk server, as root (read the script before running it). It needs Python 3 and Asterisk 13 or later.</p>
        <Code>{'pip3 install --break-system-packages pyst2 websocket-client\nmkdir -p /etc/amdy; (echo "<your AMDY key>" > /etc/amdy/api-key; chmod 600 /etc/amdy/api-key)\ncurl -fsSL --proto \'=https\' --tlsv1.2 -o ' + (step.script_path ?? '/var/lib/asterisk/agi-bin/amdy-amd.py') + ' https://download.amdy.io/amd.py\nchmod 755 ' + (step.script_path ?? '/var/lib/asterisk/agi-bin/amdy-amd.py')}</Code>
        <Button onClick={() => void status.refetch()} disabled={status.isFetching}>Check again</Button>
      </>
      case 'database': return <>
        <p>The AMD switch and the machine disposition need two new database columns. They arrive with a deploy that runs the migrations (<code>custom-dialer-deploy --migrate</code>).</p>
        <Button onClick={() => void status.refetch()} disabled={status.isFetching}>Check again</Button>
      </>
      case 'listener': return <>
        <p>The call listener only hears events its manager user may read. On the call server, add <code>user</code> to the <code>read</code> line of the dialer user, then reload the manager and restart the listener.</p>
        <Code>{'# /etc/asterisk/manager_dialer.conf\nread = system,call,agent,user\n\nasterisk -rx "manager reload"\nsystemctl restart custom-dialer-calls'}</Code>
        <Button onClick={() => void status.refetch()} disabled={status.isFetching}>Check again</Button>
      </>
      case 'dialplan': return <>
        <p>The call server operator adds this hook to the auto-dial context and reloads the dialplan. The application never edits the dialplan. The page reads the file to see whether the hook is there.</p>
        <Code>{dialplan}</Code>
        <Code>{'asterisk -rx "dialplan reload"'}</Code>
        <p>The script sets <code>AMDSTATUS</code> to HUMAN or MACHINE. If AMDY cannot be reached it treats the call as a person, so test with your own phones before relying on it.</p>
        <Button onClick={() => void status.refetch()} disabled={status.isFetching}>Check again</Button>
      </>
    }
  }

  return <div className="amd-page">
    <PageHeader title="AMD" description="Answering machine detection by AMDY.IO. Switch AMD on or off for each campaign, and work through the setup steps in order; each one shows what AMDY or the call server answered." />
    {status.isPending ? <Skeleton /> : status.isError ? <ErrorState message={status.error.message} retry={() => void status.refetch()} /> : <>
      <div className={'amd-summary' + (status.data.ready ? ' ready' : '')} role="status">
        <strong>{status.data.ready ? 'Ready' : done + ' of ' + steps.length + ' steps done'}</strong>
        <span>{status.data.ready ? 'Every step passed. A campaign can now use AMD once its dialplan routes calls through the hook.' : 'Finish the steps below. Nothing changes on live calls until the dialplan hook is added.'}</span>
      </div>
      <section className="amd-campaigns" aria-label="Campaigns">
        <header>
          <h2>Campaigns</h2>
          <span className="amd-badges">
            <Button disabled={switchCampaign.isPending || !campaigns.data?.length} onClick={() => switchCampaign.mutate({ campaign: null, enabled: true })}>Activate all</Button>
            <Button disabled={switchCampaign.isPending || !campaigns.data?.length} onClick={() => switchCampaign.mutate({ campaign: null, enabled: false })}>Deactivate all</Button>
          </span>
        </header>
        {campaigns.isPending ? <Skeleton /> : campaigns.isError ? <ErrorState message={campaigns.error.message} retry={() => void campaigns.refetch()} /> : campaigns.data.length === 0
          ? <p className="amd-message">No campaigns yet.</p>
          : <table className="amd-table amd-table-campaigns">
            <thead><tr><th>Campaign</th><th>AMD (auto-dialed calls)</th><th>Machines today</th></tr></thead>
            <tbody>{campaigns.data.map(campaign => <tr key={campaign.id}>
              <td>{campaign.name}</td>
              <td>
                <select className="status-select" aria-label={'AMD for ' + campaign.name} value={campaign.amd_enabled ? 'active' : 'inactive'} disabled={switchCampaign.isPending}
                  onChange={event => switchCampaign.mutate({ campaign: campaign.id, enabled: event.target.value === 'active' })}>
                  <option value="active">Active</option>
                  <option value="inactive">Inactive</option>
                </select>
              </td>
              <td>{campaign.machines_today}</td>
            </tr>)}</tbody>
          </table>}
      </section>
      <section className="amd-campaigns" aria-label="Recent AMD results">
        <header>
          <h2>Recent AMD results</h2>
          <span className="amd-tools">
            <Button onClick={() => exportResults(results.data ?? [])} disabled={!results.data?.length}><Download size={14} aria-hidden="true" />Export</Button>
            <Button onClick={() => void results.refetch()} disabled={results.isFetching}>Refresh</Button>
          </span>
        </header>
        {results.isPending ? <Skeleton /> : results.isError ? <ErrorState message={results.error.message} retry={() => void results.refetch()} /> : results.data.length === 0
          ? <p className="amd-message">No AMD decisions yet. AMD listens to auto-dialed calls only; manual calls connect at once.</p>
          : <table className="amd-table">
            <thead><tr><th>Time</th><th>Campaign</th><th>Call</th><th>Number</th><th>Result</th></tr></thead>
            <tbody>{paged.rows.map(row => <tr key={row.id}>
              <td>{new Date(row.at).toLocaleString()}</td>
              <td>{row.campaign ?? '-'}</td>
              <td>{row.kind === 'auto' ? 'Auto' : 'Manual'}</td>
              <td>{row.number}</td>
              <td><Status tone={row.status === 'MACHINE' ? 'error' : row.status === 'HUMAN' ? 'good' : 'neutral'}>{row.status === 'MACHINE' ? 'Machine' : row.status === 'HUMAN' ? 'Human' : 'Not sure'}</Status></td>
            </tr>)}</tbody>
          </table>}
        {results.data && results.data.length > 0 && <Pagination {...paged.pager} records="results" />}
      </section>
      <ol className="amd-steps">
        {steps.map(step => <li key={step.step} className={'amd-step' + (step.ok ? ' ok' : step.checked ? ' failed' : '')}>
          <span className="amd-number" aria-hidden="true">{step.ok ? <Check size={16} /> : step.checked ? <X size={16} /> : step.number}</span>
          <div className="amd-body">
            <header>
              <h2>Step {step.number}. {titles[step.step]}</h2>
              <span className="amd-badges">
                {step.http_status != null && step.http_status > 0 && <span className={'amd-http' + (step.http_status === 200 ? ' good' : '')}>HTTP {step.http_status}</span>}
                <Status tone={step.ok ? 'good' : step.checked ? 'error' : 'neutral'}>{step.ok ? 'Passed' : step.checked ? 'Failed' : 'Not checked'}</Status>
              </span>
            </header>
            <p className="amd-message">{step.message}{step.result && <> Result: <code>{step.result}</code></>}{step.checked_at && <small> · checked {new Date(step.checked_at).toLocaleString()}</small>}</p>
            {actions(step)}
          </div>
        </li>)}
      </ol>
    </>}
  </div>
}
