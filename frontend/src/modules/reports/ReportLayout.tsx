import { createContext, useContext, type ReactNode } from 'react'
import { ArrowLeft, CalendarDays } from 'lucide-react'
import '../../date-filter.css'
import { Button } from '../../ui'
import { calendarPresets, optionLabel, presetDays, type CalendarPreset } from '../../date-range'

export type ReportPeriod = { from: string; to: string; timezone: string }
export type ReportHeading = { name: string; description: string; goBack: () => void }

export function ReportHeader({ name, description, goBack, children }: ReportHeading & { children?: ReactNode }) {
  return <header className="report-heading">
    <div className="report-heading-title">
      <h1>{name}</h1>
      <p>{description}</p>
    </div>
    <div className="report-actions">
      <Button className="report-back" title="All reports" aria-label="All reports" onClick={goBack}>
        <ArrowLeft size={16} aria-hidden="true" />
      </Button>
      {children}
    </div>
  </header>
}

const periodFormat = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })

export const todayIn = (timezone: string) => {
  try {
    return new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
  } catch {
    return new Date().toISOString().slice(0, 10)
  }
}
export const ChangePeriod = createContext<(range: ReportPeriod) => void>(() => {})

export function PeriodSelect({ range, onCustom }: { range: ReportPeriod; onCustom: () => void }) {
  const change = useContext(ChangePeriod)
  const today = todayIn(range.timezone)
  const current = calendarPresets.find((preset) => {
    const days = presetDays(preset, today)
    return days.from === range.from && days.to === range.to
  })
  return <div className="date-filter">
    <label className="date-filter-select">
      <CalendarDays size={14} aria-hidden="true" />
      <select aria-label="Report period" value={current ?? 'custom'} onChange={event => {
        if (event.target.value === 'custom') onCustom()
        else change({ ...range, ...presetDays(event.target.value as CalendarPreset, today) })
      }}>
        {calendarPresets.map(preset => <option key={preset} value={preset}>{optionLabel(preset, today)}</option>)}
        <option value="custom">Custom range</option>
      </select>
    </label>
  </div>
}

export function ReportRangeControl({ range, onEdit }: { range: ReportPeriod; onEdit: () => void }) {
  const start = new Date(range.from + 'T00:00:00Z')
  const end = new Date(range.to + 'T00:00:00Z')
  const label = periodFormat.formatRange(start, end)
  return <div className="field report-period">
    <span>Date range</span>
    <PeriodSelect range={range} onCustom={onEdit} />
    <Button aria-label="Date range" onClick={onEdit}>
      <CalendarDays size={14} aria-hidden="true" />
      <span>{label} · {range.timezone}</span>
    </Button>
  </div>
}
