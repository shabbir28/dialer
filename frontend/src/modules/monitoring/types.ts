// Shapes shared by the dashboard and the live monitoring page.
type HangupParty = 'agent' | 'customer' | 'system'
type Call = {
  id: string; direction: string; state: 'Connected' | 'Waiting' | 'Dialing'; queue: string | null; agent: string | null
  campaign: string | null; trunk: string | null; customer_number: string | null; hung_up_by: HangupParty | null
  seconds: number; observed_at: string
}
type RecentCall = {
  id: string; direction: string; queue: string | null; agent: string | null; campaign: string | null
  customer_number: string | null; hung_up_by: HangupParty | null; seconds: number; ended_at: string
}
type Agent = { id: string; name: string; state: string; campaign: string | null; observed_at: string | null }
type Campaign = {
  name: string; attempts: number; answered: number | null; waiting: number; connected: number; dialing: number
  drop_percent: number | null; online: number
}
type Carrier = { name: string; attempts: number; answered: number; pdd_ms: number }
type Sample = { at: string; channels: number; agents: number | null; attempts: number; answered: number; drop_percent: number | null }

/** The summary report the dashboard reads. */
export type LiveReport = {
  source: 'workspace' | 'service-desk' | 'after-hours'; as_of: string; limited: boolean
  attempts: number; answered: number; abandoned: number | null; calls: Call[]; recent_calls: RecentCall[]
  agents: Agent[]; campaigns: Campaign[]; carriers: Carrier[]; samples: Sample[]
}

export interface Snapshot {
  version: 1
  organization_id: number
  source: 'synthetic'
  as_of: string
  events: { event_id: string; version: 1; source: 'agent' | 'call'; resource_id: number; state: string; observed_at: string }[]
  provider: {
    state: 'unknown' | 'fresh' | 'stale' | 'disconnected'
    observed_at: string | null
    infrastructure: { name: string; state: string; observed_at: string; freshness: string }[]
  }
  stream: { app_key: string; port: number; channel: string } | null
}

export type AgentStatus = 'READY' | 'PAUSED' | 'INCALL' | 'RINGING' | 'DISPO'
/** The live main report (GET /monitoring/realtime). */
export type MainReport = {
  as_of: string
  scope: { label: string; campaign_id: number | null; team_id: number | null; team: string | null }
  settings: { dial_level: number | null; hopper_target: number | null; dial_method: string | null; auto_dial: boolean; dialer: 'ON' | 'OFF'; ring_seconds: number | null; max_wait_seconds: number | null }
  leads: { dialable: number; callbacks: number; active_files: number }
  today: { calls: number; answered: number; dropped: number; talk_seconds: number; drop_percent: number }
  live: { active_calls: number; ringing: number; waiting: number; connecting: number; agents_logged_in: number; agents_in_calls: number; agents_waiting: number; agents_paused: number }
  /** Numbers the auto dialer is ringing now (the customer has not answered yet); numbers are masked. */
  ringing_calls: { id: number; campaign: string; number: string; bot: string | null; seconds: number }[]
  trunks: { code: string; active: number; today: number }[]
  agents: {
    id: string; station: string | null; user: string; team: string | null; status: AgentStatus; seconds: number
    campaign: string | null; calls: number; customer: string | null; bot: string | null; in_groups: string | null; source: 'session' | 'provider'; pause_code?: string | null; dead_air?: boolean; three_way_seconds?: number | null; mode?: 'active' | 'manual'
  }[]
  teams: { id: number; name: string }[]
  campaigns: { id: number; name: string; parent_id: number | null }[]
}
