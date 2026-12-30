import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

interface CampaignSettings { id: number; dial_level: number; dial_timeout: number; time_zones: string[]; states: string[]; calls_per_round?: number
  vicidial_rules?: boolean; dial_method?: string; auto_dial_level?: string; adaptive_level?: number | null; drop_percent?: number }
interface Settings { campaigns: CampaignSettings[]; options: { dial_levels: { level: number; calls: number }[]; timeout: { min: number; max: number; default: number }; calls_per_round?: { min: number; max: number; default: number; choices: number[] } } }

/**
 * Dial level, dial timeout and calls per round of one whole campaign, changed from Call Monitoring. A choice is saved at once.
 * Only people who manage monitoring see it (a Team Lead does not), and the server limits it to their own campaigns.
 */
export function DialerTune({ campaignId }: { campaignId: string }) {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const allowed = !!session?.permissions.includes('monitoring.manage')
  const url = '/api/v1/organizations/' + orgId + '/dialer-settings'
  const settings = useQuery({ queryKey: ['dialer-settings', orgId], enabled: allowed && !!orgId, retry: false,
    queryFn: ({ signal }) => apiRequest<Settings>(url, { signal }).then((r) => r.data) })
  const save = useMutation({
    mutationFn: (body: { campaign: CampaignSettings; dial_level: number; dial_timeout: number; calls_per_round?: number }) => apiRequest(url + '/' + body.campaign.id, { method: 'PUT',
      body: JSON.stringify({ dial_level: body.dial_level, dial_timeout: body.dial_timeout, time_zones: body.campaign.time_zones, states: body.campaign.states,
        ...(body.calls_per_round === undefined ? {} : { calls_per_round: body.calls_per_round }) }) }),
    onSuccess: async () => { notify('Dialer settings saved'); await cache.invalidateQueries({ queryKey: ['dialer-settings'] }); await cache.invalidateQueries({ queryKey: ['monitoring-main'] }) },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'Could not save the dialer settings'),
  })
  if (!allowed || settings.isError) return null
  const campaign = settings.data?.campaigns.find((c) => String(c.id) === campaignId)
  const options = settings.data?.options
  // Every second from the smallest to the largest allowed timeout.
  const timeouts = options ? Array.from({ length: options.timeout.max - options.timeout.min + 1 }, (_, i) => options.timeout.min + i) : []
  const off = !campaign || !options || save.isPending
  // The saved figure is offered even when it is not one of the usual choices.
  const perRound = options?.calls_per_round
  const rounds = perRound ? [...new Set([...perRound.choices, campaign?.calls_per_round ?? perRound.default])].sort((a, b) => a - b) : []
  return (
    <>
      {campaign?.vicidial_rules
        // VICIdial rules: the campaign screen's Dial Method and Auto Dial Level pace the calls (lines per agent).
        ? <span className="rt-inline" title="Set on the campaign screen (Dial Method and Auto Dial Level)">Dial level
          <b>{campaign.dial_method === 'MANUAL' || campaign.dial_method === 'INBOUND_MAN' || Number(campaign.auto_dial_level ?? 0) <= 0
            ? 'Off (' + (campaign.dial_method ?? 'MANUAL') + ')'
            : campaign.dial_method?.startsWith('ADAPT_')
              ? (campaign.adaptive_level ?? campaign.auto_dial_level ?? '0') + ' per agent (adaptive) · drops ' + (campaign.drop_percent ?? 0) + '%'
              : (campaign.auto_dial_level ?? '0') + ' per agent'}</b></span>
        : <label className="rt-inline">Dial level
          <select aria-label="Dial level" value={campaign?.dial_level ?? ''} disabled={off} title={campaign ? undefined : 'Choose a campaign to change its dial level'}
            onChange={(e) => campaign && save.mutate({ campaign, dial_level: Number(e.target.value), dial_timeout: campaign.dial_timeout })}>
            {!campaign && <option value="">Choose a campaign</option>}
            {options?.dial_levels.map((l) => <option key={l.level} value={l.level}>Level {l.level} · {l.calls} {l.calls === 1 ? 'call' : 'calls'}</option>)}
          </select>
        </label>}
      <label className="rt-inline">Dial timeout
        <select aria-label="Dial timeout" value={campaign?.dial_timeout ?? ''} disabled={off} title={campaign ? 'Unanswered calls end as NA after this many seconds' : 'Choose a campaign to change its dial timeout'}
          onChange={(e) => campaign && save.mutate({ campaign, dial_level: campaign.dial_level, dial_timeout: Number(e.target.value) })}>
          {!campaign && <option value="">Choose a campaign</option>}
          {timeouts.map((t) => <option key={t} value={t}>{t} sec</option>)}
        </select>
      </label>
      {perRound && <label className="rt-inline">Calls per round
        <select aria-label="Calls per round" value={campaign?.calls_per_round ?? ''} disabled={off}
          title={campaign ? 'The most new calls the dialer places for this campaign in one round' : 'Choose a campaign to change its calls per round'}
          onChange={(e) => campaign && save.mutate({ campaign, dial_level: campaign.dial_level, dial_timeout: campaign.dial_timeout, calls_per_round: Number(e.target.value) })}>
          {!campaign && <option value="">Choose a campaign</option>}
          {rounds.map((n) => <option key={n} value={n}>{n} calls</option>)}
        </select>
      </label>}
    </>
  )
}
