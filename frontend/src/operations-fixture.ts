// Deterministic fixture observations. Every call summary is derived from this ledger.
export const fixtureDates = ['2026-12-02', '2026-12-01'] as const
export type FixtureDate = (typeof fixtureDates)[number]
export const fixtureCampaigns = ['Service follow-up', 'Account review', 'Welcome desk']
export const fixtureAgents = [
  'Avery Lane',
  'Rowan Hale',
  'Morgan Reed',
  'Casey Brooks',
  'Eden Silva',
  'Jamie Chen',
]
export interface CallSample {
  id: string
  date: FixtureDate
  time: string
  hour: number
  agent: string
  campaign: string
  answered: boolean
  seconds: number
}
export const calls: CallSample[] = fixtureDates.flatMap((date, day) =>
  [6, 11, 18, 15, 10, 14, 21, 17, 12, 8].flatMap((base, slot) =>
    Array.from({ length: base + (day ? (slot % 3) - 2 : 0) }, (_, i) => {
      const hour = 8 + slot
      const agent = fixtureAgents[(i + slot + day) % fixtureAgents.length]!
      const answered = (slot * 7 + i + day) % 5 !== 0
      return {
        id: `OBS-${day + 1}${String(slot).padStart(2, '0')}${String(i).padStart(2, '0')}`,
        date,
        time: `${String(hour).padStart(2, '0')}:${String(Math.floor((i * 60) / base)).padStart(2, '0')}`,
        hour,
        agent,
        campaign: fixtureCampaigns[(i + 2 * slot) % 3]!,
        answered,
        seconds: answered ? 42 + ((slot * 71 + i * 31 + day * 9) % 248) : 0,
      }
    }),
  ),
)
export function summarizeCalls(date: FixtureDate) {
  const rows = calls.filter((r) => r.date === date)
  const answered = rows.filter((r) => r.answered).length
  return {
    rows,
    answered,
    unanswered: rows.length - answered,
    rate: rows.length ? Math.round((answered * 100) / rows.length) : 0,
    agents: new Set(rows.map((r) => r.agent)).size,
    campaigns: new Set(rows.map((r) => r.campaign)).size,
    hours: Array.from({ length: 10 }, (_, i) => {
      const hour = 8 + i,
        group = rows.filter((r) => r.hour === hour)
      return {
        hour,
        answered: group.filter((r) => r.answered).length,
        unanswered: group.filter((r) => !r.answered).length,
      }
    }),
  }
}
