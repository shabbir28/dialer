import { useEffect, useRef } from 'react'
import { apiRequest } from '../../workspace-api'

export type DialMode = 'active' | 'manual' | 'pause'

type NextLead = { mode: 'simulation'; lead: { id: number; number: string } | null }

export function useAutoLead(base: string, extensionId: number | undefined, active: boolean,
  onLead: (number: string) => void, onStop: (message: string) => void) {
  const cursor = useRef(0)
  const handlers = useRef({ onLead, onStop })
  useEffect(() => { handlers.current = { onLead, onStop } }, [onLead, onStop])
  useEffect(() => { cursor.current = 0 }, [base, extensionId])
  useEffect(() => {
    if (!active || !extensionId) return
    const request = new AbortController()
    async function next() {
      try {
        const { data } = await apiRequest<NextLead>(base + '/auto-next?extension_id=' + extensionId + '&after_id=' + cursor.current, { signal: request.signal })
        if (request.signal.aborted) return
        if (data.mode !== 'simulation') throw new Error('Unexpected Auto mode response.')
        if (!data.lead) {
          cursor.current = 0
          handlers.current.onStop('No eligible training leads remain.')
          return
        }
        // The server orders leads by the campaign's rules, so ids no longer only grow; the same lead twice would be a loop.
        if (data.lead.id === cursor.current || !/^[0-9]{7,15}$/.test(data.lead.number)) throw new Error('Invalid rehearsal lead.')
        cursor.current = data.lead.id
        handlers.current.onLead(data.lead.number)
      } catch {
        if (!request.signal.aborted) handlers.current.onStop('Active mode stopped. Check your extension and lead access, then try again.')
      }
    }
    void next()
    return () => request.abort()
  }, [active, base, extensionId])
}

export function AutoDialMode({ mode, disabled, activeDisabled, pauseDisabled, manualHidden = false, onChange }: {
  mode: DialMode; disabled: boolean; activeDisabled: boolean; pauseDisabled: boolean; manualHidden?: boolean; onChange: (mode: DialMode) => void
}) {
  return <div className="phone-line phone-mode">
    <label htmlFor="softphone-mode">Dial mode</label>
    <select id="softphone-mode" aria-describedby="softphone-mode-reason" value={mode} disabled={disabled}
      onChange={event => onChange(event.target.value as DialMode)}>
      <option value="active" disabled={activeDisabled}>Active</option>
      {/* With manual dialing off (campaign or user setting) there is no Manual mode: Active or Pause, as on VICIdial. */}
      {(!manualHidden || mode === 'manual') && <option value="manual" disabled={manualHidden}>Manual</option>}
      <option value="pause" disabled={pauseDisabled}>Pause</option>
    </select>
  </div>
}
