export const scriptSample = {
  first_name: 'Morgan',
  last_name: 'Ellis',
  company: 'Example Services',
  phone_number: '+1 202 555 0144',
}

export function renderScript(wording: string) {
  return wording.replace(/\{(first_name|last_name|company|phone_number)\}/g,
    (_, field: keyof typeof scriptSample) => scriptSample[field])
}

export const leadOperators = [
  'is any of', 'is none of', 'is exactly', 'is anything but', 'contains any of', 'contains none of', 'starts with',
] as const
export type LeadCondition = { field: string; operator: typeof leadOperators[number]; values: string[] }
export type HoursRule = {
  kind: 'Weekly' | 'Holiday' | 'Custom'
  days?: number[]
  date?: string
  opens?: string
  closes?: string
}
export type SettingValue = string | number | number[] | LeadCondition[] | HoursRule[] | TrunkCondition[]
export type SettingsFields = Record<string, SettingValue>

export function legacyCondition(fields: SettingsFields): LeadCondition[] {
  const { field, operator, value } = fields
  if (!field || !operator || !value) return []
  return [{
    field: String(field),
    operator: operator === 'Contains' ? 'contains any of' : operator === 'Starts with' ? 'starts with' : 'is exactly',
    values: [String(value)],
  }]
}

export function legacyHours(fields: SettingsFields): HoursRule[] {
  if (!fields.days || !fields.opens || !fields.closes) return []
  return [{
    kind: 'Weekly',
    days: fields.days === 'Weekdays' ? [1, 2, 3, 4, 5] : fields.days === 'Weekends' ? [6, 7] : [1, 2, 3, 4, 5, 6, 7],
    opens: String(fields.opens),
    closes: String(fields.closes),
  }]
}

export function openingHours(fields: SettingsFields, instant: Date) {
  const zone = String(fields.zone ?? 'UTC')
  const format = new Intl.DateTimeFormat('en', {
    timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  })
  const parts = Object.fromEntries(format.formatToParts(instant).map(part => [part.type, part.value]))
  const date = parts.year + '-' + parts.month + '-' + parts.day
  const time = parts.hour + ':' + parts.minute
  const dayStart = new Date(date + 'T00:00:00Z')
  const weekday = dayStart.getUTCDay() || 7
  const yesterday = new Date(dayStart.getTime() - 86_400_000).toISOString().slice(0, 10)
  const previousDay = weekday === 1 ? 7 : weekday - 1
  const schedule = (fields.schedule as HoursRule[] | undefined) ?? legacyHours(fields)
  const holiday = schedule.some(rule => rule.kind === 'Holiday' && rule.date === date)
  const customs = schedule.filter(rule => rule.kind === 'Custom' && (rule.date === date
    || (rule.date === yesterday && rule.opens! > rule.closes! && time < rule.closes!)))
  const windows = customs.length ? customs : schedule.filter(rule => rule.kind === 'Weekly')
  const open = !holiday && windows.some(rule => {
    const today = rule.kind === 'Custom' ? rule.date === date : rule.days?.includes(weekday)
    const previous = rule.kind === 'Custom' ? rule.date === yesterday : rule.days?.includes(previousDay)
    const { opens, closes } = rule
    if (!opens || !closes || opens === closes) return false
    if (opens > closes) return (today && time >= opens) || (previous && time < closes)
    return today && time >= opens && time < closes
  })
  const slot = open ? 'open' : 'closed'
  const type = fields[slot + '_type']
  const reference = fields[slot + '_destination']
  const target = type === 'None' ? 'No destination' : [type, reference].filter(Boolean).join(' · ') || 'No destination'
  return { open, target, localTime: date + ' ' + time + ' ' + zone }
}

export function dialPatternPreview(fields: SettingsFields, digits: string) {
  if (fields.status === 'Disabled' || fields.status === 'Inactive') return 'This pattern is disabled.'
  // Compile a small digit alphabet. Arbitrary provider regex is retained in saved drafts.
  const pattern = String(fields.pattern ?? '').replace(/^\^|\$$/g, '')
    .replace(/\\d|\[0-9\]/g, 'X').replace(/\.\+$/, '.')
  if (!/^_?[0-9XZN*#]{1,32}\.?$/.test(pattern)) return 'This expression needs a provider dialplan review.'
  const source = pattern.replace(/^_/, '').replace(/[XZN*.]/g,
    token => ({ X:'[0-9]', Z:'[1-9]', N:'[2-9]', '*':'\\*', '.':'[0-9]+' })[token]!)
  if (!new RegExp('^' + source + '$').test(digits)) return 'No match.'
  if (fields.action === 'Reject') return 'Matched · Reject.'
  const transformed = String(fields.prepend ?? '') + digits.slice(Number(fields.strip ?? 0))
  if (!/^[+0-9*#]{1,64}$/.test(transformed)) return 'Matched, but the digit changes yield no valid destination number.'
  return [String(fields.action ?? 'Route'), transformed, fields.trunk_code ?? fields.extension ?? fields.transfer].filter(Boolean).join(' · ')
}
import type { TrunkCondition } from '../configuration-review/TrunkTools'

