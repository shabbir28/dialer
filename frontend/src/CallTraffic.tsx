import { useId, useState } from 'react'
import { ToggleGroup, ToggleGroupItem } from './components/ui/toggle-group'
import { Pagination, usePaged } from './Pagination'

const shortDate = new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
const formatDay = (day: string) => shortDate.format(new Date(day + 'T00:00:00Z'))

export function CallTraffic({ days }: { days: { day: string; count: number }[] }) {
  const [view, setView] = useState('trend')
  const fillId = useId()
  const [hovered, setHovered] = useState<number | null>(null)
  const table = usePaged(days, 10)
  const total = days.reduce((sum, day) => sum + day.count, 0)
  const maximum = Math.max(1, ...days.map((d) => d.count))
  const targetStep = Math.max(1, maximum / 4)
  const magnitude = 10 ** Math.floor(Math.log10(targetStep))
  const step = ([1, 2, 5, 10].find(value => value * magnitude >= targetStep) ?? 10) * magnitude
  const ceiling = Math.ceil(maximum / step) * step
  const ticks = Array.from({ length: ceiling / step + 1 }, (_, i) => ceiling - i * step)
  const points = days.map(({ day, count }, i) => ({
    day,
    count,
    x: days.length === 1 ? 50 : (i * 100) / (days.length - 1),
    y: 100 - (count * 100) / ceiling,
  }))
  const line = points.map(({ x, y }) => x + ',' + y).join(' ')
  const first = days.at(0),
    last = days.at(-1)
  if (!first || !last) return null
  return (
    <section className="panel traffic-board" aria-labelledby="traffic-heading">
      <header className="board-heading">
        <div>
          <h2 id="traffic-heading">Call traffic</h2>
          <p>
            {formatDay(first.day)} – {formatDay(last.day)} · UTC · Synthetic
          </p>
        </div>
        <ToggleGroup
          type="single"
          value={view}
          onValueChange={(value) => value && setView(value)}
          aria-label="Call traffic display"
        >
          <ToggleGroupItem value="trend">Trend</ToggleGroupItem>
          <ToggleGroupItem value="table">Table</ToggleGroupItem>
        </ToggleGroup>
      </header>
      <div className="traffic-reading">
        <strong>{total.toLocaleString()}</strong>
        <span>calls observed</span>
      </div>
      {view === 'table' ? (
        <>
        <table className="traffic-values">
          <caption className="sr-only">Daily call observations in UTC</caption>
          <thead>
            <tr>
              <th>Date (UTC)</th>
              <th>Observed calls</th>
            </tr>
          </thead>
          <tbody>
            {table.rows.map((d) => (
              <tr key={d.day}>
                <td>{formatDay(d.day)}</td>
                <td>{d.count.toLocaleString()}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <Pagination {...table.pager} records="days" step="days" />
        </>
      ) : (
        <figure
          className={'traffic-figure' + (total === 0 ? ' no-traffic' : '')}
          role="img"
          aria-label={days.map((d) => formatDay(d.day) + ': ' + d.count + ' calls').join('. ')}
        >
          <div className="trace-plot" onPointerLeave={() => setHovered(null)} onPointerMove={event => {
            const bounds = event.currentTarget.getBoundingClientRect()
            const fraction = Math.max(0, Math.min(1, (event.clientX - bounds.left) / bounds.width))
            setHovered(Math.round(fraction * (points.length - 1)))
          }}>
            {ticks.map((tick) => (
              <div className="trace-rule" key={tick} style={{ top: 100 - (tick * 100) / ceiling + '%' }}>
                <span>{tick.toLocaleString()}</span>
              </div>
            ))}
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
              <defs><linearGradient id={fillId} x1="0" y1="0" x2="0" y2="1" gradientUnits="objectBoundingBox">
                <stop offset="0%" stopColor="currentColor" stopOpacity=".38"/>
                <stop offset="100%" stopColor="currentColor" stopOpacity=".035"/>
              </linearGradient></defs>
              <polygon points={'0,100 ' + line + ' 100,100'} style={{fill:'url(#'+fillId+')',fillOpacity:1}} />
              <polyline points={line} vectorEffect="non-scaling-stroke" />
            </svg>
            {points.map(({ day, count, x, y }) => (
              <i
                className="trace-point"
                key={day}
                title={formatDay(day) + ' · ' + count + ' calls'}
                style={{ left: x + '%', top: y + '%' }}
              />
            ))}
            {hovered !== null && points[hovered] && <div className="trace-cursor" style={{left:points[hovered].x+'%'}}>
              <span className={hovered > (points.length - 1) / 2 ? 'align-end' : ''}>
                {formatDay(points[hovered].day)} · {points[hovered].count} calls
              </span>
            </div>}
          </div>
          <div className="trace-dates">
            {days.map((d) => (
              <time key={d.day} dateTime={d.day}>
                {formatDay(d.day)}
              </time>
            ))}
          </div>
          <figcaption className="trace-legend"><i aria-hidden="true" />Daily call observations</figcaption>
        </figure>
      )}
    </section>
  )
}
