<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What the auto dialer will call next, for the Hopper screen: the lead lists switched on for each whole campaign, how many
 * leads each still has, the campaign's hopper (how many leads it holds, its level, and the next leads in it, numbers masked),
 * and the plain reasons nothing is being dialed.
 */
final class HopperQueue
{
    private const NEXT = 15;

    public function __construct(private readonly AutoDialer $dialer, private readonly \App\Modules\Campaigns\CampaignSettings $settings) {}

    /**
     * @param list<int> $roots whole campaigns in view
     * @return list<array<string, mixed>>
     */
    public function forCampaigns(int $organization, array $roots): array
    {
        $prefs = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'list-preferences')->whereNull('deleted_at')
            ->get(['name', 'fields'])->map(fn (object $r): array => ['list' => (int) $r->name, 'fields' => json_decode((string) $r->fields, true) ?: []])
            ->filter(fn (array $p): bool => is_numeric($p['fields']['campaign_id'] ?? null) && $p['list'] > 0)->values();
        $names = DB::table('lead_lists')->where('organization_id', $organization)->whereNull('deleted_at')->pluck('name', 'id');
        $out = [];
        foreach (DB::table('campaigns')->where('organization_id', $organization)->whereIn('id', $roots ?: [0])->orderBy('name')->get(['id', 'name']) as $campaign) {
            $group = CampaignDialerSettings::group($organization, (int) $campaign->id);
            $mine = $prefs->filter(fn (array $p): bool => in_array((int) $p['fields']['campaign_id'], $group, true) && $names->has($p['list']));
            $lists = $mine->map(fn (array $p): array => [
                'id' => $p['list'], 'name' => (string) $names[$p['list']], 'active' => ($p['fields']['active'] ?? true) !== false,
                'order' => ($p['fields']['pick_order'] ?? 'top') === 'random' ? 'random' : 'top',
            ] + $this->counts($organization, $p['list']))->values()->all();
            $active = array_values(array_filter($lists, fn (array $l): bool => $l['active']));
            $agents = $this->dialer->agents($organization, (int) $campaign->id);
            $inActive = count(array_filter($agents, fn (array $a): bool => $a['available']));
            $dialing = $this->settings->dialing($organization, (int) $campaign->id);
            $on = $this->settings->active($organization, (int) $campaign->id);
            $dials = $on && ! in_array($dialing['method'], ['MANUAL', 'INBOUND_MAN'], true) && $dialing['level'] > 0;
            $level = DialHopper::level($this->settings->hopperLevel($organization, (int) $campaign->id), $this->settings->forCampaign($organization, (int) $campaign->id),
                count($agents), $dialing['level'], CampaignDialerSettings::forCampaign($organization, (int) $campaign->id)['dial_timeout']);
            $out[] = ['campaign_id' => (int) $campaign->id, 'campaign' => $campaign->name, 'lists' => $lists,
                'agents_active' => $inActive, 'agents_signed_in' => count($agents),
                'lines' => $dials ? (int) round($inActive * $dialing['level'], 0, PHP_ROUND_HALF_EVEN) : 0,
                'hopper_level' => $level, 'in_hopper' => DB::table('dial_hopper')->where('organization_id', $organization)->whereIn('campaign_id', $group)->count(),
                'next' => $this->next($organization, $group),
                'blockers' => [...($on ? [] : ['The campaign is not active (Active is N on the campaign screen): nothing is dialed. Set Active to Y to dial its lists.']),
                    ...$this->blockers($lists, $active, $inActive, count($agents), $dialing)]];
        }

        return $out;
    }

    /** @return array{leads: int, left: int} all leads of the list and those never called yet (cached briefly: lists hold lakhs of leads) */
    private function counts(int $organization, int $list): array
    {
        return Cache::remember('hopper:counts:'.$organization.':'.$list, 20, function () use ($organization, $list): array {
            $total = (int) DB::table('lead_records')->where('organization_id', $organization)->where('list_id', $list)->whereNull('deleted_at')->count();
            $called = (int) DB::table('auto_dial_attempts as a')->join('lead_records as r', 'r.id', '=', 'a.lead_record_id')->where('r.list_id', $list)
                ->whereNull('r.deleted_at')->whereIn('a.outcome', ['placed', 'answered', 'no_answer', 'machine'])->distinct()->count('a.lead_record_id');

            return ['leads' => $total, 'left' => max(0, $total - $called)];
        });
    }

    /**
     * The next leads in the campaign's hopper, in the order the dialer takes them.
     *
     * @param list<int> $group the campaign and its groups
     */
    private function next(int $organization, array $group): array
    {
        $ids = DB::table('dial_hopper')->where('organization_id', $organization)->whereIn('campaign_id', $group)->orderBy('id')->limit(self::NEXT)->pluck('lead_record_id')->all();
        $rows = DB::table('lead_records')->whereIn('id', $ids ?: [0])->get(['id', 'list_id', 'attributes'])->keyBy('id');

        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values()->map(function (object $row): array {
            $attributes = json_decode((string) $row->attributes, true) ?: [];

            return ['number' => '••••'.substr(preg_replace('/\D/', '', (string) ($attributes['phone_number'] ?? '')) ?? '', -4), 'state' => $attributes['state'] ?? null, 'list' => (int) $row->list_id];
        })->all();
    }

    /**
     * @param list<array<string, mixed>> $lists @param list<array<string, mixed>> $active @param array{method: string, level: float} $dialing
     * @return list<string>
     */
    private function blockers(array $lists, array $active, int $inActive, int $signedIn, array $dialing): array
    {
        $why = [];
        if (! config('dialer.auto_dial.enabled')) {
            $why[] = 'Auto dialing is switched off on the server.';
        }
        if (in_array($dialing['method'], ['MANUAL', 'INBOUND_MAN'], true)) {
            $why[] = 'The campaign\'s Dial Method is '.$dialing['method'].': nothing is dialed by itself. Set RATIO or an ADAPT method on the campaign screen.';
        } elseif ($dialing['level'] <= 0) {
            $why[] = 'The campaign\'s Auto Dial Level is 0: nothing is dialed by itself. Set a level (1.5, 2...) on the campaign screen.';
        }
        if ($lists === []) {
            $why[] = 'No lead list is attached to this campaign. Attach a list and switch it on in the lead lists.';
        } elseif ($active === []) {
            $why[] = 'Every lead list of this campaign is switched off. Switch one on to fill the hopper.';
        } else {
            foreach ($active as $list) {
                if ($list['leads'] === 0) {
                    $why[] = 'The list "'.$list['name'].'" is on but has no leads. Load leads into it, or switch on a list that has leads.';
                } elseif ($list['left'] === 0) {
                    $why[] = 'Every lead of the list "'.$list['name'].'" has been called already.';
                }
            }
        }
        if ($active !== [] && $inActive === 0) {
            $why[] = $signedIn === 0
                ? 'No agent of this campaign is signed in. Calls start when an agent signs in and switches to Active.'
                : 'No agent of this campaign is in Active mode (or all are paused). The dialer only calls when an agent is Active, so leads wait here.';
        }
        if (! config('dialer.auto_dial.any_number')) {
            $why[] = 'The server only allows its lab numbers to be dialed.';
        }

        return $why;
    }
}
