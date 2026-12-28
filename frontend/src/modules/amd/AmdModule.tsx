import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, X } from 'lucide-react'
import { Button, ErrorState, PageHeader, Skeleton, Status } from '../../ui'
import { useWorkspace } from '../../workspace-context'
import { apiRequest } from '../../workspace-api'
import './amd.css'

interface Step {
  step: 'key' | 'register' | 'connect' | 'script' | 'dialplan'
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

const titles: Record<Step['step'], string> = {
  key: 'Put the AMDY API key on the server',
  register: 'Register this server with AMDY',
  connect: 'Test the detection stream',
  script: 'Install the detection script',
  dialplan: 'Add the hook to the dialplan',
}
const dialplan = `; in [dialer-auto], between MixMonitor and Queue (the full file is infrastructure/asterisk/extensions_dialer.conf)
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
  const confirm = useMutation({
    mutationFn: (confirmed: boolean) => apiRequest<AmdStatus>(url + '/dialplan', { method: 'PUT', body: JSON.stringify({ confirmed }) }).then(reply => reply.data),
    onSuccess: refresh,
    onError: error => notify(error instanceof Error ? error.message : 'Could not save'),
  })
  const busy = run.isPending || confirm.isPending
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
      case 'dialplan': return <>
        <p>The call server operator adds this hook to the auto-dial context and adds <code>user</code> to the <code>read</code> line of the dialer manager user (then reloads the dialplan and the call listener). The application does not edit the dialplan. After that, switch AMD on for a campaign in Dialer Settings, and confirm here.</p>
        <Code>{dialplan}</Code>
        <p>The script sets <code>AMDSTATUS</code> to HUMAN or MACHINE. If AMDY cannot be reached it treats the call as a person, so test with your own phones before any campaign uses it.</p>
        {step.ok
          ? <Button onClick={() => confirm.mutate(false)} disabled={busy}>Undo confirmation</Button>
          : <Button variant="primary" onClick={() => confirm.mutate(true)} disabled={busy}>I added it</Button>}
      </>
    }
  }

  return <div className="amd-page">
    <PageHeader title="AMD" description="Answering machine detection by AMDY.IO. Work through the five steps in order; each one shows what AMDY answered." />
    {status.isPending ? <Skeleton /> : status.isError ? <ErrorState message={status.error.message} retry={() => void status.refetch()} /> : <>
      <div className={'amd-summary' + (status.data.ready ? ' ready' : '')} role="status">
        <strong>{status.data.ready ? 'Ready' : done + ' of ' + steps.length + ' steps done'}</strong>
        <span>{status.data.ready ? 'Every step passed. A campaign can now use AMD once its dialplan routes calls through the hook.' : 'Finish the steps below. Nothing changes on live calls until the dialplan hook is added.'}</span>
      </div>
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
