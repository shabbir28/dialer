<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Compliance\DncNumbers;
use App\Modules\Reports\VicidialReports;
use Illuminate\Support\Facades\DB;

/** VICIdial's Real-Time Campaign Summary: for each campaign its dial settings and what is happening on it right now. */
final class CampaignSummary
{
    private const LOGGED_IN_SECONDS = 600;

    public function __construct(private readonly CampaignSettings $settings, private readonly VicidialReports $reports) {}

    /**
     * @param list<int>|null $allowed campaigns the viewer may see; null means all
     * @param 'all'|'auto'|'manual'|'inbound' $mode
     * @return array{as_of:string, campaigns:list<array<string,mixed>>}
     */
    public function read(int $organization, ?array $allowed, string $mode): array
    {
        $now = now()->utc();
        $campaigns = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id')
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed === [] ? [0] : $allowed))->orderBy('name')->limit(100)->get(['id', 'name', 'code']);
        $leads = $this->reports->leadStates($organization);
        $dnc = DncNumbers::all($organization);
        $since = $now->copy()->subSeconds(self::LOGGED_IN_SECONDS)->timestamp;
        $out = [];
        foreach ($campaigns as $campaign) {
            $s = $this->settings->forCampaign($organization, (int) $campaign->id);
            $method = strtoupper($s['dial_method']);
            $kind = $method === 'MANUAL' ? 'manual' : ($method === 'INBOUND_MAN' ? 'inbound' : 'auto');
            if ($mode !== 'all' && $kind !== $mode) {
                continue;
            }
            $ids = DB::table('campaigns')->where('organization_id', $organization)->where(fn ($q) => $q->where('id', $campaign->id)->orWhere('parent_id', $campaign->id))->pluck('id')->all();
            $agents = DB::table('campaign_assignments as a')->join('organization_memberships as m', fn ($j) => $j->on('m.user_id', '=', 'a.user_id')->on('m.organization_id', '=', 'a.organization_id'))
                ->where('a.organization_id', $organization)->whereIn('a.campaign_id', $ids)
                ->whereIn('a.user_id', DB::table('sessions')->where('last_activity', '>', $since)->whereNotNull('user_id')->select('user_id'))
                ->get(['a.user_id', 'm.agent_paused', 'm.agent_call_state', 'm.agent_call_seen_at', 'm.agent_status_at'])->unique('user_id');
            $assigned = DB::table('campaign_assignments')->where('organization_id', $organization)->whereIn('campaign_id', $ids)->pluck('user_id')->unique()->values()->all();
            $today = DB::table('softphone_calls')->where('organization_id', $organization)->whereIn('user_id', $assigned ?: [0])->where('started_at', '>=', $now->copy()->startOfDay())
                ->get(['duration_seconds', 'outcome']);
            $mine = $leads->filter(fn (array $l): bool => in_array($l['campaign_id'], $ids, true));
            $dial = $this->settings->dialStatuses($organization, (int) $campaign->id);
            $dialable = $mine->filter(fn (array $l): bool => in_array($l['status'], $dial, true))->count();
            $answered = $today->filter(fn ($c): bool => (int) $c->duration_seconds > 0)->count();
            $dropped = $today->filter(fn ($c): bool => $c->outcome === 'declined')->count();
            $out[] = [
                'id' => (int) $campaign->id, 'name' => (string) $campaign->name, 'code' => (string) $campaign->code, 'kind' => $kind,
                'settings' => [
                    'dial_level' => $s['auto_dial_level'], 'max_level' => $s['adaptive_maximum_level'], 'dropped_max' => $s['adaptive_dropped_percentage'].'%', 'target_diff' => $s['adaptive_dl_diff_target'],
                    'intensity' => $s['adaptive_intensity'], 'dial_timeout' => $s['dial_timeout'], 'taper_time' => $s['adaptive_latest_server_time'], 'local_time' => $s['local_call_time'],
                    'avail_only' => $s['available_only_ratio_tally'], 'filter' => $s['lead_filter_id'], 'dial_method' => $method, 'hopper_level' => $s['hopper_level'],
                    'statuses' => implode(', ', $dial), 'order' => $s['lead_order'],
                ],
                'dialable_leads' => $dialable, 'leads_in_hopper' => DB::table('dial_hopper')->where('organization_id', $organization)->whereIn('campaign_id', $ids)->count(), 'calls_today' => $today->count(),
                'dropped_answered' => number_format($dropped, 0).' / '.$answered, 'dropped_percent' => $answered + $dropped > 0 ? round(100 * $dropped / ($answered + $dropped), 1) : 0,
                'dnc_numbers' => count($dnc),
                'agents' => [
                    'logged_in' => $agents->count(),
                    'in_calls' => $agents->filter(fn ($a): bool => $a->agent_call_state !== null && $a->agent_call_seen_at !== null && now()->diffInSeconds($a->agent_call_seen_at) <= 45)->count(),
                    'paused' => $agents->filter(fn ($a): bool => (bool) $a->agent_paused)->count(),
                ],
            ];
        }

        return ['as_of' => $now->toISOString(), 'campaigns' => $out];
    }
}
