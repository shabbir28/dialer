import catalog from '../../../../backend/resources/campaign-vicidial.json'

/** One setting on the VICIdial campaign screen, as listed in backend/resources/campaign-vicidial.json. */
export type ViciField = {
  key: string
  label: string
  type: 'choice' | 'text'
  options?: string[]
  max?: number
  default: string
  bind?: string
  note?: string
}
export type ViciSection = { name: string; fields: ViciField[] }
export type CoreOptions = Record<string, unknown> & { vicidial?: Record<string, string | null> }

export const sections = (catalog as { sections: ViciSection[] }).sections
export const fields = sections.flatMap((section) => section.fields)
export const fieldByKey = new Map(fields.map((field) => [field.key, field]))

const invert = (map: Record<string, string>) => Object.fromEntries(Object.entries(map).map(([k, v]) => [v, k]))
const clampInt = (value: string, max: number) => {
  const n = Number.parseInt(value, 10)
  return Number.isFinite(n) ? Math.min(max, Math.max(0, n)) : undefined
}

const dialMethod: Record<string, string> = {
  MANUAL: 'Manual', RATIO: 'Ratio', ADAPT_HARD_LIMIT: 'Ratio', ADAPT_TAPERED: 'Ratio', ADAPT_AVERAGE: 'Ratio', INBOUND_MAN: 'Inbound',
}
const dialMethodBack: Record<string, string> = { Manual: 'MANUAL', Preview: 'MANUAL', Ratio: 'RATIO', 'Press-1': 'RATIO', Blended: 'INBOUND_MAN', Inbound: 'INBOUND_MAN' }
const leadOrder: Record<string, string> = {
  RANDOM: 'Random', DOWN: 'Oldest first', UP: 'Newest first', 'DOWN PHONE': 'Phone number ascending', 'UP PHONE': 'Phone number descending',
  'DOWN TIMEZONE': 'Earliest timezone first', 'UP TIMEZONE': 'Latest timezone first', 'DOWN COUNT': 'Fewest attempts first', 'UP COUNT': 'Most attempts first',
}
const leadOrderBack: Record<string, string> = { ...invert(leadOrder), 'Priority, then oldest': 'DOWN' }
const recording: Record<string, string> = { NEVER: 'Never', ONDEMAND: 'On demand', ALLCALLS: 'All calls', ALLFORCE: 'All calls' }
const recordingBack: Record<string, string> = { Never: 'NEVER', 'On demand': 'ONDEMAND', 'All calls': 'ALLCALLS', 'From the moment an agent is bridged': 'ALLCALLS' }

/**
 * Settings the dialer already uses live in the campaign's own options, so Live Monitoring, the softphone and the
 * assistant keep working. Each binding converts a VICIdial value to that option and back.
 */
const bindings: Record<string, { toCore: (value: string) => unknown; fromCore: (core: unknown) => string | undefined }> = {
  campaign_description: { toCore: (v) => v.slice(0, 240), fromCore: (c) => (typeof c === 'string' ? c : undefined) },
  active: { toCore: (v) => (v === 'Y' ? 'Active' : 'Paused'), fromCore: (c) => (c === undefined ? undefined : c === 'Active' ? 'Y' : 'N') },
  dial_method: { toCore: (v) => dialMethod[v], fromCore: (c) => dialMethodBack[String(c)] },
  auto_dial_level: { toCore: (v) => { const n = Number(v); return Number.isFinite(n) ? Math.min(100, Math.max(0, n)) : undefined }, fromCore: (c) => (typeof c === 'number' ? String(c) : undefined) },
  hopper_level: { toCore: (v) => clampInt(v, 100000), fromCore: (c) => (typeof c === 'number' ? String(c) : undefined) },
  lead_order: { toCore: (v) => leadOrder[v], fromCore: (c) => leadOrderBack[String(c)] },
  dial_timeout: { toCore: (v) => clampInt(v, 180), fromCore: (c) => (typeof c === 'number' ? String(c) : undefined) },
  campaign_recording: { toCore: (v) => recording[v], fromCore: (c) => recordingBack[String(c)] },
  campaign_cid: { toCore: (v) => v.slice(0, 64), fromCore: (c) => (typeof c === 'string' ? c : undefined) },
}

/** The value shown for each setting: the saved VICIdial value, unless the dialer option it drives was changed elsewhere. */
export function readSettings(options: CoreOptions | undefined): Record<string, string> {
  const saved = options?.vicidial ?? {}
  const values: Record<string, string> = {}
  for (const field of fields) {
    // The server stores an empty text as null.
    const raw = saved[field.key]
    const own = raw === null ? '' : raw
    const bind = field.bind && bindings[field.key]
    if (bind) {
      const core = options?.[field.bind as string]
      const same = own !== undefined && JSON.stringify(bind.toCore(own)) === JSON.stringify(core)
      values[field.key] = same ? own : core !== undefined ? (bind.fromCore(core) ?? own ?? field.default) : (own ?? field.default)
    } else {
      values[field.key] = own ?? field.default
    }
  }
  return values
}

/** The options to save: every VICIdial value, plus the dialer options the bound settings drive. */
export function writeSettings(options: CoreOptions | undefined, values: Record<string, string>): CoreOptions {
  const next: CoreOptions = { ...(options ?? {}) }
  const vicidial: Record<string, string> = {}
  for (const field of fields) {
    const value = String(values[field.key] ?? field.default)
    vicidial[field.key] = field.type === 'text' ? value.slice(0, field.max ?? 255) : value
    const bind = field.bind && bindings[field.key]
    if (bind) {
      const core = bind.toCore(value)
      if (core !== undefined && core !== '') next[field.bind as string] = core
      else if (field.type === 'text' && value === '') delete next[field.bind as string]
    }
  }
  next.vicidial = vicidial
  return next
}

/** A campaign's settings for a new campaign: the VICIdial defaults. */
export const defaultSettings = (): Record<string, string> => Object.fromEntries(fields.map((field) => [field.key, field.default]))
