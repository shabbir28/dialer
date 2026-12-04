import type { ReactNode } from 'react'
import { ArrowLeft, CalendarDays } from 'lucide-react'
import { Button } from '../../ui'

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

export function ReportRangeControl({ range, onEdit }: { range: ReportPeriod; onEdit: () => void }) {
  const start = new Date(range.from + 'T00:00:00Z')
  const end = new Date(range.to + 'T00:00:00Z')
  const label = periodFormat.formatRange(start, end)
  return <div className="field report-period">
    <span>Date range</span>
    <Button aria-label="Date range" onClick={onEdit}>
      <CalendarDays size={14} aria-hidden="true" />
      <span>{label} · {range.timezone}</span>
    </Button>
  </div>
}
