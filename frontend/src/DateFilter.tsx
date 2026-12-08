import { CalendarDays } from 'lucide-react'
import { dayText, optionLabel, presets, type DateChoice, type DatePreset } from './date-range'
import './date-filter.css'

export function DateFilter({ value, onChange, options = presets }: { value: DateChoice; onChange: (next: DateChoice) => void; options?: DatePreset[] }) {
  const today = dayText(new Date())
  return (
    <div className="date-filter">
      <label className="date-filter-select">
        <CalendarDays size={14} aria-hidden="true" />
        <select aria-label="Show records from" value={value.preset}
          onChange={(event) => {
            const preset = event.target.value as DatePreset
            onChange(preset === 'custom' ? { preset, from: value.from || today, to: value.to || today } : { preset, from: '', to: '' })
          }}>
          {options.map((preset) => <option key={preset} value={preset}>{optionLabel(preset, today)}</option>)}
        </select>
      </label>
      {value.preset === 'custom' && (
        <>
          <input type="date" aria-label="Start day" value={value.from} max={value.to || undefined}
            onChange={(event) => onChange({ ...value, from: event.target.value })} />
          <span aria-hidden="true">–</span>
          <input type="date" aria-label="End day" value={value.to} min={value.from || undefined}
            onChange={(event) => onChange({ ...value, to: event.target.value })} />
        </>
      )}
    </div>
  )
}
