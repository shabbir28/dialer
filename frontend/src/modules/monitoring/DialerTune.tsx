import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'

interface CampaignSettings { id: number; dial_level: number; dial_timeout: number; time_zones: string[]; states: string[] }
interface Settings { campaigns: CampaignSettings[]; options: { dial_levels: { level: number; calls: number }[]; timeout: { min: number; max: number; default: number } } }

/**
 * Dial level and dial timeout of one whole campaign, changed from Call Monitoring. A choice is saved at once.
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
    mutationFn: (body: { campaign: CampaignSettings; dial_level: number; dial_timeout: number }) => apiRequest(url + '/' + body.campaign.id, { method: 'PUT',
      body: JSON.stringify({ dial_level: body.dial_level, dial_timeout: body.dial_timeout, time_zones: body.campaign.time_zones, states: body.campaign.states }) }),
    onSuccess: async () => { notify('Dialer settings saved'); await cache.invalidateQueries({ queryKey: ['dialer-settings'] }); await cache.invalidateQueries({ queryKey: ['monitoring-main'] }) },
    onError: (cause) => notify(cause instanceof Error ? cause.message : 'Could not save the dialer settings'),
  })
  if (!allowed || settings.isError) return null
  const campaign = settings.data?.campaigns.find((c) => String(c.id) === campaignId)
  const options = settings.data?.options
  const timeouts = options ? Array.from(new Set([...Array.from({ length: Math.floor((options.timeout.max - options.timeout.min) / 5) + 1 }, (_, i) => options.timeout.min + i * 5), options.timeout.default, ...(campaign ? [campaign.dial_timeout] : [])])).sort((a, b) => a - b) : []
  const off = !campaign || !options || save.isPending
  return (
    <>
      <label className="rt-inline">Dial level
        <select aria-label="Dial level" value={campaign?.dial_level ?? ''} disabled={off} title={campaign ? undefined : 'Choose a campaign to change its dial level'}
          onChange={(e) => campaign && save.mutate({ campaign, dial_level: Number(e.target.value), dial_timeout: campaign.dial_timeout })}>
          {!campaign && <option value="">Choose a campaign</option>}
          {options?.dial_levels.map((l) => <option key={l.level} value={l.level}>Level {l.level} · {l.calls} {l.calls === 1 ? 'call' : 'calls'}</option>)}
        </select>
      </label>
      <label className="rt-inline">Dial timeout
        <select aria-label="Dial timeout" value={campaign?.dial_timeout ?? ''} disabled={off} title={campaign ? 'Unanswered calls end as NA after this many seconds' : 'Choose a campaign to change its dial timeout'}
          onChange={(e) => campaign && save.mutate({ campaign, dial_level: campaign.dial_level, dial_timeout: Number(e.target.value) })}>
          {!campaign && <option value="">Choose a campaign</option>}
          {timeouts.map((t) => <option key={t} value={t}>{t} sec</option>)}
        </select>
      </label>
    </>
  )
}
