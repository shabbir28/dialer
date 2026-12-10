import { useEffect, useRef, useState } from 'react'
import { NotebookPen } from 'lucide-react'

const LIMIT = 500

function read(key: string) {
  try { return window.localStorage.getItem(key) ?? '' } catch { return '' }
}
function write(key: string, value: string) {
  try { if (value) window.localStorage.setItem(key, value); else window.localStorage.removeItem(key) } catch { /* private mode: notes stay in memory */ }
}

/** Side notes for the current call. Typing is kept on this device automatically and travels with the call into Call History. */
export function SoftphoneNotes({ storageKey, value, onChange, disabled }: {
  storageKey: string; value: string; onChange: (next: string) => void; disabled?: boolean
}) {
  const [state, setState] = useState<'idle' | 'saving' | 'saved'>('idle')
  const restored = useRef('')
  useEffect(() => {
    if (restored.current === storageKey) return
    restored.current = storageKey
    const saved = read(storageKey)
    if (saved && !value) onChange(saved)
  }, [storageKey, value, onChange])
  useEffect(() => {
    if (restored.current !== storageKey) return
    setState(value ? 'saving' : 'idle')
    const timer = window.setTimeout(() => { write(storageKey, value); setState(value ? 'saved' : 'idle') }, 400)
    return () => window.clearTimeout(timer)
  }, [storageKey, value])
  return (
    <aside className="phone-notes" aria-label="Call notes">
      <header>
        <NotebookPen aria-hidden="true" size={18} />
        <h2>Notes</h2>
        <small role="status">{state === 'saving' ? 'Saving…' : state === 'saved' ? 'Saved automatically' : 'Autosaves'}</small>
      </header>
      <textarea aria-label="Call notes" value={value} maxLength={LIMIT} disabled={disabled}
        onChange={(event) => onChange(event.target.value)}
        placeholder="Write while you talk. Notes are saved with this call in Call History. Do not enter real personal data." />
      <footer><span>{value.length}/{LIMIT}</span><span>Goes to Call History when you save the call</span></footer>
    </aside>
  )
}
