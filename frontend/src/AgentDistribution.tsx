import { EmptyState } from './ui'

// Same meaning as the status badges in the agent tables: ready is green, paused or busy is amber,
// offline is grey, and anything on a call uses the accent.
const tones: Record<string, string> = {
  available: 'var(--good)', paused: 'var(--warn)', busy: 'var(--warn)', wrap_up: 'var(--warn)',
  offline: 'var(--quiet)', unknown: 'var(--quiet)',
  on_call: 'var(--chart-a)', connected: 'var(--chart-a)',
}

export function AgentDistribution({ states, registered }: {
  states: { state: string; count: number }[] | null
  registered: number | null
}) {
  const total = states?.reduce((sum, row) => sum + row.count, 0) ?? 0
  let end = 0
  const slices = (states ?? []).map(({ state, count }) => {
    const start = end
    end += total ? 100 * count / total : 0
    return (tones[state] ?? 'var(--quiet)') + ' ' + start + '% ' + end + '%'
  })
  return <div className="agent-distribution">
    <div className="agent-ring" style={total ? {background: 'conic-gradient(' + slices.join(', ') + ')'} : undefined}>
      <div><strong>{registered ?? '—'}</strong><span>Registered agents</span></div>
    </div>
    {states?.length ? <dl className="ring-key">{states.map(({state,count}) =>
      <div key={state}><dt><i style={{background:tones[state] ?? 'var(--quiet)'}}/>{state.replaceAll('_',' ')}</dt><dd>{count}</dd></div>
    )}</dl> : <EmptyState title={states === null ? 'Agent state unavailable' : 'No agent state observations'} />}
  </div>
}
