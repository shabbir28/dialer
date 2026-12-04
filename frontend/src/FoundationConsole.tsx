import { useEffect, useRef, useState } from 'react'
import { readFoundation, scenarios, type ScenarioId } from './foundation'
import { loadLocalProbes, type LocalSnapshot, type ProbeResult } from './local-api'
import { Activity, Cable, Database, RadioTower, RefreshCw, Server } from 'lucide-react'
import { Button, PageHeader, Status } from './ui'

type ConsoleState = {
  mode: 'fixture' | 'local'
  scenario: ScenarioId
  probes: LocalSnapshot | null
  checkedAt: Date | null
}

function sample(scenario: ScenarioId): ConsoleState {
  return { mode: 'fixture', scenario, probes: readFoundation(scenario), checkedAt: new Date() }
}

function summarize({ mode, scenario, probes }: ConsoleState): [string, string] {
  if (!probes) return ['Checking local API', 'Waiting for liveness and readiness responses.']
  const { health, readiness } = probes
  if ('problem' in health || 'problem' in readiness) {
    return ['Probe check incomplete', 'Check the local Laravel server and refresh the probes.']
  }
  if (health.status !== 200 || readiness.status === 500) {
    return ['Local API error', 'Inspect the probe responses and their request IDs.']
  }
  if (readiness.status === 200) {
    return [
      'Environment ready',
      mode === 'fixture'
        ? 'PostgreSQL and Redis are up in this fixture.'
        : 'The local API reports PostgreSQL and Redis are available.',
    ]
  }
  const dependency = scenario === 'postgresql-unavailable' ? 'PostgreSQL' : 'Redis'
  return [
    'Environment unavailable',
    mode === 'fixture'
      ? `This fixture simulates a ${dependency} outage. Liveness stays healthy.`
      : 'The local API is responding. At least one required dependency is unavailable.',
  ]
}

function ProbeRow({ name, path, response }: { name: string; path: string; response?: ProbeResult }) {
  const reply = response && 'body' in response ? response : undefined
  const problem = response && 'problem' in response ? response : undefined
  const status = response?.status
  const id = reply?.body.meta.request_id ?? problem?.requestId
  let label = 'Checking…'
  if (reply) label = status === 200 ? '200 OK' : status === 503 ? '503 Unavailable' : '500 Internal error'
  if (problem) label = status ? `HTTP ${status} · Invalid response` : 'No response'
  return (
    <article className="probe-row" aria-label={`${name} response`}>
      <div className="probe-title">
        <h3>
          {name === 'Liveness' ? <Server /> : <Database />}
          {name}
        </h3>
        <Status tone={reply?.status === 200 ? 'good' : problem || reply ? 'warn' : 'neutral'}>{label}</Status>
      </div>
      <p className="endpoint">
        <span>GET</span> <code>{path}</code>
      </p>
      {problem && <p className="probe-problem">{problem.problem}</p>}
      {id && (
        <div className="request-id">
          <span>Request ID</span>
          <code>{id}</code>
        </div>
      )}
      {reply && (
        <details className="response-body">
          <summary>Response body</summary>
          <pre aria-label={`${name} JSON response`}>{JSON.stringify(reply.body, null, 2)}</pre>
        </details>
      )}
    </article>
  )
}

export default function FoundationConsole() {
  const [snapshot, setSnapshot] = useState(() => sample('ready'))
  const activeRequest = useRef<AbortController | null>(null)
  useEffect(() => () => activeRequest.current?.abort(), [])
  const [title, detail] = summarize(snapshot)
  useEffect(() => {
    window.dispatchEvent(
      new CustomEvent('workspace:probe', { detail: { mode: snapshot.mode, label: title } }),
    )
  }, [snapshot.mode, title])
  const fixture = snapshot.mode === 'fixture'
  const ready =
    snapshot.probes?.health.status === 200 &&
    snapshot.probes?.readiness.status === 200 &&
    'body' in snapshot.probes.health &&
    'body' in snapshot.probes.readiness

  function replay(scenario: ScenarioId) {
    activeRequest.current?.abort()
    setSnapshot(sample(scenario))
  }

  async function checkLocal() {
    activeRequest.current?.abort()
    const controller = new AbortController()
    activeRequest.current = controller
    setSnapshot({ mode: 'local', scenario: snapshot.scenario, probes: null, checkedAt: null })
    const probes = await loadLocalProbes(controller.signal)
    if (!controller.signal.aborted) {
      setSnapshot({ mode: 'local', scenario: snapshot.scenario, probes, checkedAt: new Date() })
    }
  }

  return (
    <div className="foundation-view">
      <PageHeader
        title="Foundation console"
        description={
          fixture
            ? 'Inspect liveness and readiness with synthetic responses.'
            : 'Inspect liveness and readiness from the local Laravel API.'
        }
      >
        <Button onClick={() => (fixture ? replay(snapshot.scenario) : void checkLocal())}>
          <RefreshCw />
          Refresh probes
        </Button>
      </PageHeader>
      <section
        className={`health-strip ${ready ? 'is-ready' : 'is-unavailable'}`}
        aria-label="Environment health"
      >
        <div className="health-emblem" aria-hidden="true">
          <RadioTower />
        </div>
        <div className="summary-message" role="status" aria-live="polite" aria-atomic="true">
          <h2>{title}</h2>
          <p>{detail}</p>
        </div>
        <div className="last-refreshed">
          <span>Last refresh · local time</span>
          {snapshot.checkedAt ? (
            <time dateTime={snapshot.checkedAt.toISOString()}>
              {snapshot.checkedAt.toLocaleTimeString(undefined, {
                hour12: false,
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
              })}
            </time>
          ) : (
            <span>In progress</span>
          )}
        </div>
      </section>

      <div className="console-grid">
        <section className="panel scenario-panel" aria-labelledby="source-heading">
          <div className="section-title">
            <Cable />
            <h2 id="source-heading">Probe source</h2>
          </div>
          <fieldset aria-labelledby="source-heading">
            <label className="scenario-option">
              <input
                type="radio"
                name="source"
                checked={fixture}
                onChange={() => replay(snapshot.scenario)}
              />
              <span>Local fixtures</span>
            </label>
            <label className="scenario-option">
              <input type="radio" name="source" checked={!fixture} onChange={() => void checkLocal()} />
              <span>Local Laravel API</span>
            </label>
          </fieldset>
          {fixture ? (
            <>
              <h3 id="scenario-heading">Readiness scenario</h3>
              <fieldset aria-labelledby="scenario-heading">
                {scenarios.map((option) => (
                  <label className="scenario-option" key={option.id}>
                    <input
                      type="radio"
                      name="scenario"
                      value={option.id}
                      checked={snapshot.scenario === option.id}
                      onChange={() => replay(option.id)}
                    />
                    <span>{option.label}</span>
                  </label>
                ))}
              </fieldset>
              <p className="scenario-note">
                Each scenario replays a local fixture with a fixed request ID for each probe.
              </p>
            </>
          ) : (
            <p className="scenario-note">
              Laravel endpoint
              <br />
              <code>127.0.0.1:8000</code>
            </p>
          )}
        </section>

        <section className="panel probe-panel" aria-labelledby="probe-heading">
          <div className="probe-heading">
            <div className="section-title">
              <Activity />
              <h2 id="probe-heading">Probe responses</h2>
            </div>
            <span className="api-version">API v1</span>
          </div>
          <ProbeRow name="Liveness" path="/api/v1/health" response={snapshot.probes?.health} />
          <ProbeRow name="Readiness" path="/api/v1/ready" response={snapshot.probes?.readiness} />
        </section>
      </div>
    </div>
  )
}
