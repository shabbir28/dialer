<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The live main report: dialer settings, today's call counts, what is happening right now and who is
 * logged in. Everything is read from local records; nothing here writes to the provider.
 */
final class MonitoringRealtime
{
    /** A call is "live" while its last event is this recent. */
    private const FRESH_SECONDS = 120;
    private const CALL_HEARTBEAT_SECONDS = 45;
    /** A member counts as logged in while their session was active this recently. */
    private const LOGGED_IN_SECONDS = 600;
    private const AGENT_LIMIT = 300;
    private const MODE_SECONDS = 60;
    /** The auto dialer lets a customer's phone ring 37 seconds; a call it placed is still ringing for that long plus the time the carrier takes to start it. */
    private const RINGING_SECONDS = 47;

    public function __construct(private readonly ProviderRead $provider) {}

    /** @param list<int>|null $allowed Campaigns the viewer may see; null means all. */
    public function read(int $organization, ?array $allowed, ?int $campaignId, ?int $teamId, bool $hidePaused): array
    {
        $now = now()->utc();
        $campaigns = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed === [] ? [0] : $allowed))
            ->orderBy('name')->limit(200)->get(['id', 'name', 'parent_id', 'provider_key', 'current_version']);
        $selected = $campaignId === null ? null : $campaigns->firstWhere('id', $campaignId);
        abort_if($campaignId !== null && $selected === null, 404);
        $scope = $selected === null ? $campaigns : $campaigns->filter(fn ($c): bool => $c->id === $selected->id || $c->parent_id === $selected->id);
        $scopeIds = $scope->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $options = $this->options($scope);
        $team = $teamId === null ? null : DB::table('organization_teams')->where('organization_id', $organization)->where('id', $teamId)->first(['id', 'name']);
        abort_if($teamId !== null && $team === null, 404);

        $agents = $this->agents($organization, $selected, $scopeIds, $allowed, $team?->id, $hidePaused, $now);
        $agentCounts = array_count_values(array_column($agents, 'status'));
        $calls = $this->calls($organization, $now);
        // The agents' reported phases add the softphone calls the call server has not reported (or not recently) to the live counts.
        // A call already counted from its call record is counted once: the agent's phase only corrects whether it is still ringing.
        foreach ($agents as $agent) {
            if (! in_array($agent['phase'], ['dialing', 'ringing', 'connected'], true)) {
                continue;
            }
            $ringingNow = $agent['phase'] !== 'connected';
            $counted = $agent['call_id'] === null ? null : ($calls['counted'][$agent['call_id']] ?? null);
            if ($counted === null) {
                $calls['live']['active_calls']++;
                $calls['live']['ringing'] += (int) $ringingNow;
            } elseif ($ringingNow && ! in_array($counted, ['ringing', 'waiting'], true)) {
                $calls['live']['ringing']++;
            } elseif (! $ringingNow && in_array($counted, ['ringing', 'waiting'], true)) {
                $calls['live'][$counted]--;
            }
        }
        // Calls the auto dialer placed that are still ringing at the customer: they have no call record until the customer answers.
        $ringingCalls = $this->ringingCalls($organization, $scopeIds, $now);
        $calls['live']['ringing'] += count($ringingCalls);
        $calls['live']['active_calls'] += count($ringingCalls);
        $agents = array_map(function (array $row): array {
            unset($row['phase'], $row['call_id']);
            return $row;
        }, $agents);

        return [
            'as_of' => $now->toISOString(),
            'scope' => ['label' => $selected?->name ?? 'ALL-ACTIVE CAMPAIGNS', 'campaign_id' => $selected?->id, 'team_id' => $team?->id, 'team' => $team?->name],
            'settings' => $this->settings($scope, $options, $this->dialing($organization, $scopeIds), $this->hopper($organization, $scope)),
            'leads' => $this->leads($organization, $scope, $selected !== null || $allowed !== null ? $scopeIds : null),
            'today' => $calls['today'],
            'live' => [
                ...$calls['live'],
                'agents_logged_in' => count($agents), 'agents_in_calls' => $agentCounts['INCALL'] ?? 0,
                'agents_waiting' => $agentCounts['READY'] ?? 0, 'agents_paused' => $agentCounts['PAUSED'] ?? 0,
            ],
            'ringing_calls' => $ringingCalls,
            'trunks' => $this->trunks($options),
            'agents' => $agents,
            'teams' => DB::table('organization_teams')->where('organization_id', $organization)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($t): array => ['id' => (int) $t->id, 'name' => $t->name])->all(),
            'campaigns' => $campaigns->map(fn ($c): array => ['id' => (int) $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id === null ? null : (int) $c->parent_id])->all(),
        ];
    }

    /** @return array<int, array<string, mixed>> Published options per campaign id. */
    private function options($campaigns): array
    {
        $rows = DB::table('campaign_configuration_versions as v')->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->whereIn('v.registry_id', $campaigns->pluck('id')->all() ?: [0])
            ->get(['v.registry_id', 'v.version', 'v.desired_state', 'o.options']);
        $byCampaign = [];
        foreach ($campaigns as $campaign) {
            $row = $rows->first(fn ($r): bool => (int) $r->registry_id === (int) $campaign->id && (int) $r->version === (int) $campaign->current_version);
            $byCampaign[(int) $campaign->id] = $row === null ? ['state' => null, 'values' => []]
                : ['state' => $row->desired_state, 'values' => json_decode($row->options ?? '{}', true, flags: JSON_THROW_ON_ERROR)];
        }
        return $byCampaign;
    }

    /**
     * The numbers the auto dialer is calling right now and the customer has not answered yet, oldest first. Numbers are masked.
     *
     * @param list<int> $scopeIds
     * @return list<array{id: int, campaign: string, number: string, bot: string|null, seconds: int}>
     */
    private function ringingCalls(int $organization, array $scopeIds, Carbon $now): array
    {
        return DB::table('auto_dial_attempts as a')->leftJoin('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('a.outcome', 'placed')->where('a.created_at', '>', $now->copy()->subSeconds(self::RINGING_SECONDS))
            ->whereIn('a.campaign_id', $scopeIds ?: [0])->orderBy('a.id')->limit(100)->get(['a.id', 'a.campaign_id', 'a.number', 'a.created_at', 'c.name as campaign'])
            // The bot that is dialing for the campaign (or group) is named next to the ringing call.
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'campaign' => $row->campaign ?? 'Unknown campaign', 'number' => '••••'.substr((string) $row->number, -4),
                'bot' => $row->campaign_id === null ? null : (\App\Modules\Voice\VoiceBots::forCampaign($organization, (int) $row->campaign_id)['name'] ?? null),
                'seconds' => max(0, (int) Carbon::parse($row->created_at)->diffInSeconds($now, true))])->all();
    }

    /**
     * Whether the server auto dialer is working through a list attached to one of these campaigns.
     *
     * @param list<int> $scopeIds
     */
    private function dialing(int $organization, array $scopeIds): bool
    {
        if (! config('dialer.auto_dial.enabled')) {
            return false;
        }
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'list-preferences')->whereNull('deleted_at')->get(['fields']) as $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            if (($fields['active'] ?? true) !== false && is_numeric($fields['campaign_id'] ?? null) && in_array((int) $fields['campaign_id'], $scopeIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The dial level and the number of calls that ring together (the hopper) of the campaigns in view, from the Dialer Settings screen.
     *
     * @return array{level: int|null, target: int}|null null when none of the campaigns has dialer settings
     */
    private function hopper(int $organization, $scope): ?array
    {
        $saved = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->pluck('dial_level', 'campaign_id');
        $roots = DB::table('campaigns')->whereIn('id', $scope->pluck('id')->all() ?: [0])->whereNull('parent_id')->pluck('id');
        if ($roots->isEmpty()) {
            return null;
        }
        $levels = $roots->map(fn ($id): int => (int) ($saved[$id] ?? 1));

        return ['level' => $levels->unique()->count() === 1 ? $levels->first() : null, 'target' => (int) $levels->sum(fn (int $level): int => \App\Modules\Dialing\CampaignDialerSettings::hopperTarget($level))];
    }

    private function settings($scope, array $options, bool $dialing = false, ?array $hopper = null): array
    {
        $values = fn (string $key): array => array_values(array_unique(array_filter(
            array_map(fn (array $o) => $o['values'][$key] ?? null, $options), fn ($v): bool => $v !== null)));
        $one = fn (string $key) => count($v = $values($key)) === 1 ? $v[0] : null;
        $modes = $values('dial_mode');
        $auto = collect($options)->contains(fn (array $o): bool => $o['state'] === 'active' && ($o['values']['dial_mode'] ?? 'Manual') !== 'Manual'
            && ($o['values']['requested_status'] ?? null) === 'Active');
        $ring = $values('manual_ring');
        $wait = $values('abandon_wait');

        return [
            'dial_level' => $hopper !== null ? $hopper['level'] : ($one('dial_level') === null ? null : (float) $one('dial_level')),
            'hopper_target' => $hopper['target'] ?? null,
            'dial_method' => count($modes) === 0 ? null : (count($modes) === 1 ? strtoupper((string) $modes[0]) : 'MIXED'),
            'auto_dial' => $auto || $dialing, 'dialer' => $dialing ? 'ON' : 'OFF',
            'ring_seconds' => $ring === [] ? null : (int) max($ring), 'max_wait_seconds' => $wait === [] ? null : (int) max($wait),
        ];
    }

    private function leads(int $organization, $scope, ?array $scopeIds): array
    {
        $dialable = 0;
        foreach ($scope->whereNotNull('provider_key') as $campaign) {
            try {
                $dialable += (int) ($this->provider->campaignOperations($organization, 'mock:'.$organization.':'.$campaign->provider_key)['metrics']['dialable'] ?? 0);
            } catch (ProviderUnavailable) {
            }
        }
        $lists = DB::table('lead_lists')->where('organization_id', $organization)->whereNull('deleted_at')
            ->when($scopeIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn(DB::raw("(fields->>'campaign_id')::bigint"), $scopeIds ?: [0])
                ->orWhereNull(DB::raw("fields->>'campaign_id'"))));
        $callbacks = DB::table('requested_callbacks as c')->where('c.organization_id', $organization)->whereNull('c.cancelled_at')
            ->whereIn('c.list_id', (clone $lists)->select('id'));

        return ['dialable' => $dialable, 'callbacks' => $callbacks->count(), 'active_files' => $lists->count()];
    }

    private function calls(int $organization, Carbon $now): array
    {
        $day = $now->copy()->startOfDay();
        $fresh = $now->copy()->subSeconds(self::FRESH_SECONDS);
        $records = DB::table('call_records')->where('organization_id', $organization)->where('started_at', '>=', $day)
            ->limit(5000)->get(['id', 'direction', 'state', 'queue_code', 'started_at', 'last_event_at']);
        $legs = DB::table('call_legs')->whereIn('call_id', $records->pluck('id')->all() ?: [0])
            ->get(['call_id', 'answered_at', 'ended_at'])->groupBy('call_id');
        $today = ['calls' => $records->count(), 'answered' => 0, 'dropped' => 0, 'talk_seconds' => 0];
        $live = ['active_calls' => 0, 'ringing' => 0, 'waiting' => 0, 'connecting' => 0];
        /** @var array<int, string> $counted How each call counted as live is counted: ringing, waiting, connecting or talking. */
        $counted = [];
        foreach ($records as $record) {
            $callLegs = $legs->get($record->id, collect());
            $answered = $callLegs->contains(fn ($leg): bool => $leg->answered_at !== null);
            $today['answered'] += (int) $answered;
            $today['dropped'] += (int) (!$answered && $record->state === 'completed');
            foreach ($callLegs as $leg) {
                if ($leg->answered_at !== null) {
                    $end = $leg->ended_at !== null ? Carbon::parse($leg->ended_at) : $now;
                    $today['talk_seconds'] += max(0, (int) Carbon::parse($leg->answered_at)->diffInSeconds($end));
                }
            }
            if ($record->state !== 'active' || !Carbon::parse($record->last_event_at)->gte($fresh)) {
                continue;
            }
            $live['active_calls']++;
            $justAnswered = $callLegs->contains(fn ($leg): bool => $leg->answered_at !== null && $leg->ended_at === null
                && Carbon::parse($leg->answered_at)->gte($now->copy()->subSeconds(10)));
            $counted[(int) $record->id] = match (true) {
                $justAnswered => 'connecting',
                !$answered => $record->direction === 'inbound' && $record->queue_code ? 'waiting' : 'ringing',
                default => 'talking',
            };
            if ($counted[(int) $record->id] !== 'talking') {
                $live[$counted[(int) $record->id]]++;
            }
        }
        $today['drop_percent'] = $today['calls'] === 0 ? 0.0 : round(100 * $today['dropped'] / $today['calls'], 1);

        return ['today' => $today, 'live' => $live, 'counted' => $counted];
    }

    private function trunks(array $options): array
    {
        $ids = [];
        foreach ($options as $campaign) {
            foreach (['manual_trunk', 'auto_trunk', 'transfer_trunk'] as $key) {
                if (isset($campaign['values'][$key]) && is_int($campaign['values'][$key])) {
                    $ids[$campaign['values'][$key]] = true;
                }
            }
        }
        // Calls are not tied to a trunk in the observations, so the counts stay at zero until the provider reports it.
        return DB::table('carrier_assets')->whereIn('id', array_keys($ids) ?: [0])->whereNull('archived_at')->orderBy('code')->limit(20)->get(['code'])
            ->map(fn ($t): array => ['code' => $t->code, 'active' => 0, 'today' => 0])->all();
    }

    /**
     * An agent who transferred the call and sits in it with the customer and the person transferred to (the transfer was answered,
     * or the agent merged the three). The start is remembered when first seen, so the row can turn green after ten seconds.
     */
    private function threeWaySeconds(int $organization, ?int $callId, Carbon $now): ?int
    {
        if ($callId === null) {
            return null;
        }
        $warm = Cache::get('warm:'.$organization.':'.$callId);
        $joined = false;
        if (is_array($warm) && isset($warm['room'])) {
            $consult = (string) ($warm['consult'] ?? 'PJSIP/'.($warm['extension'] ?? '').'-');
            $joined = ! empty($warm['merged']) || collect((array) Cache::get('confbridge:'.$warm['room'], []))->contains(fn ($channel): bool => str_starts_with((string) $channel, $consult));
        }
        $key = 'three_way_since:'.$organization.':'.$callId;
        if (! $joined) {
            Cache::forget($key);

            return null;
        }
        Cache::add($key, $now->timestamp, 7200);

        return max(0, $now->timestamp - (int) Cache::get($key, $now->timestamp));
    }

    private function agents(int $organization, ?object $selected, array $scopeIds, ?array $allowed, ?int $teamId, bool $hidePaused, Carbon $now): array
    {
        $since = $now->copy()->subSeconds(self::LOGGED_IN_SECONDS)->timestamp;
        $members = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('organization_teams as t', fn ($j) => $j->on('t.id', '=', 'm.team_id')->on('t.organization_id', '=', 'm.organization_id'))
            ->leftJoin('identity_platform_roles as pr', 'pr.id', '=', 'u.platform_role_id')
            // Only people who take calls: agents and custom Softphone roles. Campaign Admin, QA and Operations Admin are managers, never listed here.
            ->where('m.organization_id', $organization)->where('u.active', true)->whereIn('u.platform_role', ['agent', 'custom'])
            ->where(fn ($q) => $q->whereNull('pr.id')->orWhereNotIn('pr.name_key', ['campaign admin', 'qa', 'operations admin']))
            ->whereIn('m.user_id', DB::table('sessions')->where('last_activity', '>', $since)->whereNotNull('user_id')->select('user_id'))
            ->when($teamId !== null, fn ($q) => $q->where('m.team_id', $teamId))
            // A viewer limited to some campaigns only sees agents who work on one of them.
            ->when($allowed !== null, fn ($q) => $q->whereIn('m.user_id', DB::table('campaign_assignments')->where('organization_id', $organization)
                ->whereIn('campaign_id', $allowed ?: [0])->select('user_id')))
            ->when($selected !== null, fn ($q) => $q->whereIn('m.user_id', DB::table('campaign_assignments')->where('organization_id', $organization)
                ->whereIn('campaign_id', array_unique([...$scopeIds, (int) $selected->id]))->select('user_id')))
            ->orderBy('u.name')->limit(self::AGENT_LIMIT)
            ->get(['u.id', 'u.name', 't.name as team', 'm.agent_paused', 'm.agent_pause_code', 'm.agent_status_at', 'm.agent_call_state', 'm.agent_call_state_at', 'm.agent_call_seen_at', 'm.agent_mode', 'm.agent_mode_seen_at']);
        $ids = $members->pluck('id')->all() ?: [0];
        $stations = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->whereIn(DB::raw("(fields->>'assigned_user_id')::bigint"), $ids)->get(['fields'])
            ->mapWithKeys(fn ($r): array => [(int) (json_decode($r->fields, true)['assigned_user_id'] ?? 0) => (string) (json_decode($r->fields, true)['number'] ?? '')]);
        $assigned = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')->leftJoin('campaigns as p', 'p.id', '=', 'c.parent_id')
            ->where('a.organization_id', $organization)->whereNull('c.archived_at')->whereIn('a.user_id', $ids)->orderBy('c.name')
            ->get(['a.user_id', 'c.name', 'p.name as parent'])->groupBy('user_id');
        $today = DB::table('softphone_calls')->where('organization_id', $organization)->where('started_at', '>=', $now->copy()->startOfDay())
            ->whereIn('user_id', $ids)->selectRaw('user_id, count(*) as total')->groupBy('user_id')->pluck('total', 'user_id');
        $lastSeen = DB::table('sessions')->whereIn('user_id', $ids)->selectRaw('user_id, max(last_activity) as seen')->groupBy('user_id')->pluck('seen', 'user_id');

        // The call server decides when an extension rings: a leg to the agent's extension that is open and unanswered means the
        // agent is ringing now (an auto-dialed or inbound call from the queue), whatever the browser reports.
        $ringing = [];
        foreach (DB::table('call_legs')->whereNull('ended_at')->whereNull('answered_at')->where('started_at', '>=', $now->copy()->subSeconds(90))
            ->where('leg_ref', 'like', 'PJSIP/%')->orderBy('started_at')->get(['leg_ref', 'started_at']) as $leg) {
            if (preg_match('/^PJSIP\/([A-Za-z0-9_-]+)-[0-9a-f]{8}$/D', $leg->leg_ref, $m) === 1) {
                $ringing[$m[1]] ??= $leg->started_at;
            }
        }

        // When an agent last became free: the later of the call server's last call end on the extension and the last saved
        // disposition. The Ready and Paused timers never count from before that moment, so any disposition resets them to zero.
        $lastEnded = DB::table('call_legs')->whereNotNull('ended_at')->where('ended_at', '>=', $now->copy()->subDay())->where('leg_ref', 'like', 'PJSIP/%')
            ->selectRaw("substring(leg_ref from '^PJSIP/([A-Za-z0-9_-]+)-[0-9a-f]{8}$') as ext, max(ended_at) as last")->groupBy('ext')->pluck('last', 'ext');
        $lastSaved = DB::table('softphone_calls')->where('organization_id', $organization)->whereIn('user_id', $ids)->where('created_at', '>=', $now->copy()->subDay())
            ->selectRaw('user_id, max(created_at) as last')->groupBy('user_id')->pluck('last', 'user_id');

        // The customer and the bot of the call each agent is on now: the open answered legs of active calls, by the agent's extension.
        $onCall = [];
        foreach (DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')->where('c.organization_id', $organization)->where('c.state', 'active')
            ->whereNull('l.ended_at')->whereNotNull('l.answered_at')->where('l.leg_ref', 'like', 'PJSIP/%')->orderByDesc('c.id')->limit(300)->get(['l.call_id', 'l.leg_ref', 'c.customer_number']) as $leg) {
            if (preg_match('/^PJSIP\/(?:sa-[0-9]+-[0-9]+-)?([0-9]{2,8})-[0-9a-f]{8}$/D', $leg->leg_ref, $m) === 1) {
                $onCall[$m[1]] ??= ['call' => (int) $leg->call_id, 'customer' => $leg->customer_number];
            }
        }
        // The active call each extension has an open leg on, answered or not, so the live counts never count a call twice.
        $openCall = [];
        foreach (DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')->where('c.organization_id', $organization)->where('c.state', 'active')
            ->whereNull('l.ended_at')->where('l.leg_ref', 'like', 'PJSIP/%')->orderByDesc('c.id')->limit(300)->get(['l.call_id', 'l.leg_ref']) as $leg) {
            if (preg_match('/^PJSIP\/(?:sa-[0-9]+-[0-9]+-)?([0-9]{2,8})-[0-9a-f]{8}$/D', $leg->leg_ref, $m) === 1) {
                $openCall[$m[1]] ??= (int) $leg->call_id;
            }
        }
        // Calls marked as dead air: the customer has said nothing since the call connected.
        $deadAir = array_flip(DB::table('call_records')->whereIn('id', array_values($openCall) ?: [0])->whereNotNull('dead_air_at')->pluck('id')->all());
        $handovers = DB::table('bot_handovers')->where('organization_id', $organization)->where('created_at', '>=', $now->copy()->subHours(3))->orderBy('id')->get(['bot_name', 'call_id', 'customer_tail']);
        $botOf = function (array $call) use ($handovers): ?string {
            $tail = substr((string) $call['customer'], -10);
            $match = $handovers->last(fn (object $h): bool => ($h->call_id !== null && (int) $h->call_id === $call['call']) || ($tail !== '' && $h->customer_tail === $tail));

            return $match?->bot_name;
        };
        $rows = [];
        foreach ($members as $member) {
            $since = $member->agent_status_at ?? null;
            $free = collect([$lastEnded[($stations[$member->id] ?? '')] ?? null, $lastSaved[$member->id] ?? null])->filter()->map(fn ($t) => Carbon::parse($t))->max();
            if ($free !== null && ($since === null || $free->gt(Carbon::parse($since)))) {
                $since = $free;
            }
            // The softphone reports its call phase with a heartbeat; a silent browser stops counting as in a call.
            $phase = $member->agent_call_state !== null && $member->agent_call_seen_at !== null
                && Carbon::parse($member->agent_call_seen_at)->gte($now->copy()->subSeconds(self::CALL_HEARTBEAT_SECONDS)) ? $member->agent_call_state : null;
            if ($phase !== null) {
                $since = $member->agent_call_state_at;
            }
            $station = ($stations[$member->id] ?? '') ?: null;
            if ($phase === null && $station !== null && isset($ringing[$station])) {
                $phase = 'ringing';
                $since = $ringing[$station];
            }
            $callId = $station !== null ? ($openCall[$station] ?? null) : null;
            $rows[] = [
                'id' => 'user:'.$member->id, 'station' => ($stations[$member->id] ?? '') ?: null, 'user' => $member->name, 'team' => $member->team,
                'status' => match (true) { $phase === 'wrapup' => 'DISPO', in_array($phase, ['dialing', 'ringing'], true) => 'RINGING', $phase !== null => 'INCALL', default => $member->agent_paused ? 'PAUSED' : 'READY' }, 'phase' => $phase,
                'seconds' => max(0, (int) ($since !== null ? Carbon::parse($since)->diffInSeconds($now) : $now->timestamp - (int) ($lastSeen[$member->id] ?? $now->timestamp))),
                // The campaign is the whole campaign's name; the user group is the group inside it the agent works in.
                'campaign' => ($assigned->get($member->id)?->map(fn (object $a): string => $a->parent ?? $a->name)->first()), 'calls' => (int) ($today[$member->id] ?? 0),
                'customer' => $phase !== null && $phase !== 'wrapup' && $phase !== 'ringing' && $phase !== 'dialing' && $station !== null && isset($onCall[$station]) && $onCall[$station]['customer'] ? '••••'.substr((string) $onCall[$station]['customer'], -4) : null,
                'bot' => $phase !== null && $station !== null && isset($onCall[$station]) ? $botOf($onCall[$station]) : null,
                'in_groups' => $assigned->get($member->id)?->first(fn (object $a): bool => $a->parent !== null)?->name, 'source' => 'session',
                'pause_code' => $phase === null && $member->agent_paused ? $member->agent_pause_code : null,
                'call_id' => $station !== null ? ($openCall[$station] ?? null) : null,
                // Auto dialing only rings agents who are Active; the softphone reports its mode with a heartbeat.
                'mode' => $member->agent_mode === 'active' && $member->agent_mode_seen_at !== null && Carbon::parse($member->agent_mode_seen_at)->gte($now->copy()->subSeconds(self::MODE_SECONDS)) ? 'active' : 'manual',
                'dead_air' => $phase !== null && $phase !== 'wrapup' && $station !== null && isset($openCall[$station], $deadAir[$openCall[$station]]),
                // Seconds the agent has been in a 3-way (the person the agent transferred to has joined), else null.
                'three_way_seconds' => $phase === 'connected' ? $this->threeWaySeconds($organization, $callId, $now) : null,
            ];
        }
        // Agents reported by the provider (fresh observations only) appear beside signed-in members.
        if ($teamId === null && $selected === null && $allowed === null) {
            $fresh = $now->copy()->subSeconds(self::FRESH_SECONDS);
            foreach (DB::table('agent_registrations')->where('organization_id', $organization)->whereNull('deleted_at')
                ->where('observed_at', '>=', $fresh)->whereIn('state', ['available', 'connected', 'paused', 'wrap_up'])->orderBy('name')->limit(self::AGENT_LIMIT)->get() as $agent) {
                $rows[] = ['id' => 'agent:'.$agent->id, 'station' => null, 'user' => $agent->name, 'team' => null,
                    'status' => match ($agent->state) { 'connected' => 'INCALL', 'paused' => 'PAUSED', 'wrap_up' => 'DISPO', default => 'READY' },
                    'seconds' => max(0, (int) Carbon::parse($agent->observed_at)->diffInSeconds($now)),
                    'campaign' => null, 'calls' => 0, 'customer' => null, 'bot' => null, 'in_groups' => null, 'source' => 'provider', 'phase' => null, 'call_id' => null, 'dead_air' => false, 'mode' => 'active'];
            }
        }
        if ($hidePaused) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => $row['status'] !== 'PAUSED'));
        }

        return $rows;
    }
}
