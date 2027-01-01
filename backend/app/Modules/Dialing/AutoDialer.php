<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Campaigns\CampaignSettings;
use App\Modules\CallControl\OriginateGuard;
use App\Modules\CallControl\PhoneNumber;
use App\Modules\Provider\AsteriskCallProvider;
use App\Modules\Provider\CallProvider;
use App\Modules\Voice\VoiceBots;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Server-side dialer that works as VICIdial's: the lists switched on for a campaign are dialed by the campaign screen's settings.
 * Dial Method and Auto Dial Level set the lines (agents times the level; ADAPT methods adjust the level, MANUAL dials nothing),
 * Dial Statuses, Lead Recycle, call limits, Lead Filter, Local Call Time and List Order choose the leads (VicidialLeadPicker), which
 * wait in the campaign's hopper up to its hopper level (DialHopper) until they are dialed; the Campaign CID or AC-CID number is the
 * caller ID. An answered call waits in the campaign's own queue, which rings that campaign's agent who has waited longest (Active
 * mode); paused and Manual agents are held out of it.
 *
 * Every number passes the same fail-closed check as a manual call (Do Not Call list, consent, calling hours). Unless
 * DIALER_AUTO_DIAL_ANY is true, only the lab numbers in DIALER_LAB_DESTINATIONS are ever dialed.
 */
final class AutoDialer
{
    private const ONLINE_SECONDS = 600;
    private const MODE_SECONDS = 60;
    private const CALL_SECONDS = 45;
    /** How long the customer's phone may ring before the dialer gives up (carriers can take 30 s or more to ring through). */
    private const RING_SECONDS = 37;
    /** An answered call counts as in progress for at most this long (VICIdial clears a LIVE call after 6000 seconds). */
    private const LIVE_MINUTES = 100;
    /** A number the compliance check refused (calling hours closed, Do Not Call) is looked at again later, but is not counted as a call attempt. */
    private const MAX_REFUSALS = 12;
    private const CANDIDATES = 25;

    private readonly DialHopper $hopper;
    private readonly SafeHarborAudio $audio;

    /** @var array<int, list<object>> in-groups whose pauses are sent after the organization's auto dialer pauses (see syncInGroups) */
    private array $pendingInGroups = [];

    /** @var array<int, array<string, true>> organization => extensions of agents who are ready for a direct call */
    private array $ready = [];

    public function __construct(
        private readonly CallProvider $provider,
        private readonly OriginateGuard $guard,
        private readonly CampaignSettings $settings,
        ?DialHopper $hopper = null,
        ?SafeHarborAudio $audio = null,
    ) {
        $this->hopper = $hopper ?? app(DialHopper::class);
        $this->audio = $audio ?? app(SafeHarborAudio::class);
    }

    /** @return list<array{organization: int, campaign: int, lead: int}> the calls placed in this round */
    public function tick(): array
    {
        if (! config('dialer.auto_dial.enabled') || config('dialer.call_provider') !== 'asterisk') {
            return [];
        }
        $placed = [];
        $this->ready = [];
        $this->closeRungOut();
        // The campaigns' own queues follow who is assigned to which campaign: rewritten at most once a minute (only when they changed).
        if (Cache::add('autodial:routing-sync', true, 60)) {
            app(\App\Modules\Agents\ExtensionRouting::class)->sync();
        }
        $lists = $this->activeLists();
        $byOrganization = $lists;
        // A campaign none of whose lists is switched on keeps no leads in its hopper (VICIdial removes the leads of inactive lists).
        $working = array_merge(...array_map(fn (array $campaigns): array => array_keys($campaigns), array_values($lists)) ?: [[]]);
        DB::table('dial_hopper')->whereNotIn('campaign_id', $working ?: [0])->delete();
        foreach ($lists as $organization => $campaigns) {
            foreach ($campaigns as $campaign => $lists) {
                try {
                    $lead = $this->serve($organization, $campaign, $lists);
                    if ($lead !== null) {
                        $placed[] = ['organization' => $organization, 'campaign' => $campaign, 'lead' => $lead];
                    }
                } catch (Throwable $failure) {
                    Log::warning('auto_dial.failed', ['organization' => $organization, 'campaign' => $campaign, 'reason' => class_basename($failure)]);
                }
            }
        }
        $this->syncInGroups(array_keys($byOrganization));
        foreach ($byOrganization as $organization => $campaigns) {
            $this->syncQueue($organization);
            if (isset($this->pendingInGroups[$organization])) {
                $this->pauseInGroups($organization, $this->pendingInGroups[$organization], app(\App\Modules\Agents\SoftphoneExtension::class));
                unset($this->pendingInGroups[$organization]);
            }
            $roots = array_unique(array_map(fn (int $campaign): int => CampaignDialerSettings::root($organization, $campaign), array_keys($campaigns)));
            foreach ($roots as $root) {
                try {
                    $this->rankAgents($organization, $root);
                } catch (Throwable $failure) {
                    Log::warning('auto_dial.rank_failed', ['organization' => $organization, 'campaign' => $root, 'reason' => class_basename($failure)]);
                }
            }
        }

        return $placed;
    }

    /** @return array<int, array<int, list<int>>> organization => campaign => list ids that are on and attached to the campaign */
    private function activeLists(): array
    {
        $found = [];
        foreach (ConfigurationRecord::where('kind', 'list-preferences')->whereNotNull('fields->campaign_id')->get() as $row) {
            if (($row->fields['active'] ?? true) === false || ! ctype_digit((string) $row->name) || ! is_numeric($row->fields['campaign_id'])) {
                continue;
            }
            $found[(int) $row->organization_id][(int) $row->fields['campaign_id']][] = (int) $row->name;
        }
        // As on VICIdial a campaign set to Active N dials nothing, nor do its user groups: their lists are left out (and so their hopper empties).
        foreach ($found as $organization => $campaigns) {
            foreach (array_keys($campaigns) as $campaign) {
                if (! $this->campaignActive($organization, $campaign)) {
                    unset($found[$organization][$campaign]);
                }
            }
        }

        return array_filter($found);
    }

    /** A campaign is active when it and, for a user group, its campaign are both Active. */
    private function campaignActive(int $organization, int $campaign): bool
    {
        $root = CampaignDialerSettings::root($organization, $campaign);

        return $this->settings->active($organization, $campaign) && ($root === $campaign || $this->settings->active($organization, $root));
    }

    /** @param list<int> $lists */
    private function serve(int $organization, int $campaign, array $lists): ?int
    {
        $settings = $this->settings->forCampaign($organization, $campaign);
        $method = strtoupper($settings['dial_method']);
        // A list switched on for dialing is dialed whatever the campaign's pacing is; only an inbound-only campaign never dials out.
        if ($method === 'INBOUND_MAN'
            || ! DB::table('campaigns')->where('organization_id', $organization)->where('id', $campaign)->whereNull('archived_at')->exists()) {
            return null;
        }
        $agents = $this->agents($organization, $campaign);
        foreach ($agents as $agent) {
            if ($agent['ready'] && $agent['extension'] !== null) {
                $this->ready[$organization][$agent['extension']] = true;
            }
        }
        $saved = CampaignDialerSettings::forCampaign($organization, $campaign);
        $dialing = $this->settings->dialing($organization, $campaign);
        // As VICIdial's hopper script does every minute, the campaign's hopper is topped up to its level (whoever is signed in).
        $leads = $this->leads($organization, $lists);
        if ($leads !== null) {
            $level = DialHopper::level($this->settings->hopperLevel($organization, $campaign), $settings, count($agents), $dialing['level'], $saved['dial_timeout']);
            $this->hopper->fill($organization, $campaign, $lists, $leads, $level, strtoupper($settings['auto_trim_hopper']) === 'Y',
                array_filter($agents, fn (array $a): bool => $a['available']) !== []);
        }
        if ($agents === []) {
            return null;
        }
        // Nobody Active and unpaused means no calls; a customer is never left waiting in a list nobody works from.
        $available = count(array_filter($agents, fn (array $a): bool => $a['available']));
        if ($available === 0) {
            return null;
        }
        // As in VICIdial: answered calls wait in the campaign's own queue, which rings that campaign's agents only.
        $queue = CampaignDialerSettings::queueName($organization, CampaignDialerSettings::root($organization, $campaign));
        // MANUAL (or an Auto Dial Level of 0) dials nothing by itself; otherwise the lines are the agents times the level.
        if (in_array($dialing['method'], ['MANUAL', 'INBOUND_MAN'], true) || $dialing['level'] <= 0) {
            return null;
        }
        // Available Only Tally Y counts only the agents waiting for a call; N also those on a call (their next customer is lined up).
        $ready = count(array_filter($agents, fn (array $a): bool => $a['ready']));
        $counted = $settings['available_only_ratio_tally'] === 'Y' ? $ready : $available;
        $level = $dialing['level'];
        if (str_starts_with($dialing['method'], 'ADAPT_')) {
            // Predictive: the level adapts to waiting agents, waiting customers and the day's drop rate.
            $level = app(AdaptiveDialLevel::class)->level($organization, CampaignDialerSettings::root($organization, $campaign), $settings, $dialing['method'],
                $level, $ready, $this->waitingInQueue($organization, $queue));
        }
        // VICIdial: goal = level x agents, rounded as its sprintf("%.0f") does (a half goes to the even number: 4.5 is 4), and the
        // calls to make are the goal less the campaign's calls already in progress.
        $target = (int) round($counted * $level, 0, PHP_ROUND_HALF_EVEN);
        // At most the campaign's own calls per round (Call Monitoring) are placed in one round, so a round stays short.
        $free = min($saved['calls_per_round'], $target - $this->inProgress($organization, $campaign));
        $first = null;
        $drop = $free > 0 ? $this->dropPlan($organization, $settings, $queue) + $this->amdPlan($organization, $settings, $queue) : [];
        for ($i = 0; $i < $free; $i++) {
            $lead = $this->placeNext($organization, $campaign, $lists, $saved, $queue, $drop);
            if ($lead === null) {
                break;
            }
            $first ??= $lead;
        }

        return $first;
    }

    /** @return list<array{user: int, extension: string|null, ready: bool, available: bool}> the campaign's agents who are signed in */
    public function agents(int $organization, int $campaign): array
    {
        $ids = DB::table('campaigns')->where('organization_id', $organization)->where(fn ($q) => $q->where('id', $campaign)->orWhere('parent_id', $campaign))->pluck('id')->all();
        $since = now()->subSeconds(self::ONLINE_SECONDS)->timestamp;
        $members = DB::table('campaign_assignments as a')
            ->join('organization_memberships as m', fn ($j) => $j->on('m.user_id', '=', 'a.user_id')->on('m.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organization)->whereIn('a.campaign_id', $ids)
            ->whereNotIn('a.user_id', DB::table('users')->where('platform_role', 'admin')->select('id'))
            // Validators never take auto-dialed customers; they only receive calls that agents transfer to them.
            ->whereNotIn('a.user_id', \App\Modules\Agents\Validators::ids($organization) ?: [0])
            ->whereIn('a.user_id', DB::table('sessions')->where('last_activity', '>', $since)->whereNotNull('user_id')->select('user_id'))
            ->get(['a.user_id', 'm.agent_paused', 'm.agent_call_state', 'm.agent_call_seen_at', 'm.agent_mode', 'm.agent_mode_seen_at'])->unique('user_id');
        $extensions = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->status', 'Active')
            ->get()->mapWithKeys(fn ($r): array => [(int) ($r->fields['assigned_user_id'] ?? 0) => (string) ($r->fields['number'] ?? '')]);
        $out = [];
        foreach ($members as $m) {
            $extension = $extensions[(int) $m->user_id] ?? null;
            $inCall = $m->agent_call_state !== null && $m->agent_call_seen_at !== null && now()->diffInSeconds($m->agent_call_seen_at, true) <= self::CALL_SECONDS;
            $active = $m->agent_mode === 'active' && $m->agent_mode_seen_at !== null && now()->diffInSeconds($m->agent_mode_seen_at, true) <= self::MODE_SECONDS;
            $out[] = ['user' => (int) $m->user_id, 'extension' => $extension !== '' ? $extension : null, 'ready' => $extension !== null && ! $m->agent_paused && ! $inCall && $active,
                'available' => $extension !== null && ! $m->agent_paused && $active];
        }

        return $out;
    }

    /**
     * Only agents who are Active, free and signed in stay in the queue, so only they can be rung. Every other member of the
     * workspace queue (paused, Manual, on a call, signed out, or not in a dialing campaign) is paused there. Of the ready
     * agents the queue rings the one who has waited longest (strategy leastrecent).
     */
    private function syncQueue(int $organization): void
    {
        if (! $this->provider instanceof AsteriskCallProvider) {
            return;
        }
        $superAdmins = DB::table('users')->whereIn('platform_role', ['admin', 'team_lead'])->pluck('id')->flip();
        $numbers = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->status', 'Active')
            ->where('fields->softphone', 'Yes')->get()->reject(fn ($r): bool => isset($superAdmins[(int) ($r->fields['assigned_user_id'] ?? 0)]))->map(fn ($r): string => (string) ($r->fields['number'] ?? ''))->filter(fn (string $n): bool => $n !== '')->unique();
        foreach ($numbers as $number) {
            $paused = ! isset($this->ready[$organization][$number]);
            $key = 'autodial:pause:'.$organization.':'.$number;
            if (Cache::get($key) !== $paused) {
                try {
                    $this->provider->pauseMember($organization, $number, $paused);
                    Cache::put($key, $paused, 60);
                    // That pause reached every queue, in-groups too: they are set again (see syncInGroups).
                    Cache::put('autodial:pause-at:'.$organization.':'.$number, microtime(true), 3600);
                } catch (Throwable) {
                    Log::warning('auto_dial.queue_pause_failed', ['organization' => $organization]);
                }
            }
        }
    }

    /**
     * In-groups (LOCAL CLOSER transfers): in each in-group's queue only its agents who are signed in and not paused can be rung (one on
     * a call is skipped by the queue itself). The workspace-wide pause of the auto dialer (syncQueue) reaches these queues as well, so
     * right after it each in-group state is sent again; otherwise a state is sent when it changes and once a minute.
     *
     * @param list<int> $dialing the organizations whose auto dialer pauses were just sent (syncQueue runs after this for them)
     */
    private function syncInGroups(array $dialing): void
    {
        if (! $this->provider instanceof AsteriskCallProvider) {
            return;
        }
        $extensions = app(\App\Modules\Agents\SoftphoneExtension::class);
        foreach (collect(\App\Modules\Inbound\InGroupQueues::active())->groupBy('organization_id') as $organization => $groups) {
            $organization = (int) $organization;
            // Only organizations whose auto dialer is not sending its own pauses this round keep the order: theirs go after syncQueue.
            if (in_array($organization, $dialing, true)) {
                $this->pendingInGroups[$organization] = $groups->all();
                continue;
            }
            $this->pauseInGroups($organization, $groups->all(), $extensions);
        }
    }

    /** @param list<object> $groups */
    private function pauseInGroups(int $organization, array $groups, \App\Modules\Agents\SoftphoneExtension $extensions): void
    {
        try {
            $this->pauseInGroupsOf($organization, $groups, $extensions);
        } catch (Throwable $failure) {
            Log::warning('auto_dial.ingroup_sync_failed', ['organization' => $organization, 'reason' => class_basename($failure)]);
        }
    }

    /** @param list<object> $groups */
    private function pauseInGroupsOf(int $organization, array $groups, \App\Modules\Agents\SoftphoneExtension $extensions): void
    {
        $numbers = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->status', 'Active')
            ->where('fields->softphone', 'Yes')->get()->mapWithKeys(fn ($r): array => [(int) ($r->fields['assigned_user_id'] ?? 0) => (string) ($r->fields['number'] ?? '')])
            ->filter(fn (string $n): bool => $n !== '')->all();
        foreach ($groups as $group) {
            $queue = \App\Modules\Inbound\InGroupQueues::name($organization, (int) $group->id);
            $mine = array_values(array_unique(array_filter(array_map(fn (int $user): ?string => $numbers[$user] ?? null, \App\Modules\Inbound\InGroupQueues::agents((int) $group->id)))));
            foreach ($mine === [] ? [] : $extensions->presence($organization, $mine) as $number => $status) {
                $paused = ! in_array($status, ['available', 'on_call'], true);
                $key = 'autodial:ingroup-pause:'.$queue.':'.$number;
                $state = ($paused ? 'paused' : 'ready').'|'.(string) Cache::get('autodial:pause-at:'.$organization.':'.$number, '0');
                if (Cache::get($key) === $state) {
                    continue;
                }
                try {
                    $this->provider->pauseInQueue($organization, $queue, (string) $number, $paused);
                    Cache::put($key, $state, 60);
                } catch (Throwable) {
                    Log::warning('auto_dial.ingroup_pause_failed', ['organization' => $organization]);
                }
            }
        }
    }

    /**
     * Next Agent Call: each signed-in agent's penalty in the campaign's queue (see NextAgentCall). A penalty is sent when it changed,
     * and again every 15 seconds, since reloading the queues (when who works where changes) puts back the file's penalties.
     */
    private function rankAgents(int $organization, int $root): void
    {
        if (! $this->provider instanceof AsteriskCallProvider) {
            return;
        }
        $next = app(NextAgentCall::class);
        $method = $next->method($organization, $root);
        $queue = CampaignDialerSettings::queueName($organization, $root);
        // A grade-weighted random order is drawn again every 5 seconds, not on every round.
        if ($method === 'campaign_grade_random' && ! Cache::add('autodial:grade-draw:'.$queue, true, 5)) {
            return;
        }
        $members = [];
        foreach ($this->agents($organization, $root) as $agent) {
            if ($agent['extension'] !== null) {
                $members[$agent['extension']] = $agent['user'];
            }
        }
        foreach ($next->penalties($organization, $root, $method, $members) as $extension => $penalty) {
            $key = 'autodial:penalty:'.$queue.':'.$extension;
            if (Cache::get($key) !== $penalty) {
                $this->provider->memberPenalty($organization, $queue, (string) $extension, $penalty);
                Cache::put($key, $penalty, 15);
            }
        }
    }

    /**
     * The call's drop and machine settings for one lead: the machine settings only when AMD listens to the call, and a machine message
     * only while the lead's Voicemail Message Daily Limit is not reached (past it the machine is hung up on).
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function forLead(array $plan, int $lead, bool $amd): array
    {
        $limit = (int) ($plan['amd_daily_limit'] ?? 0);
        unset($plan['amd_daily_limit']);
        if (! $amd) {
            return array_diff_key($plan, array_flip(['amd_action', 'amd_unknown', 'amd_audio', 'amd_queue', 'amd_wfs']));
        }
        if ($limit > 0 && DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->where('amd_message_at', '>=', now()->startOfDay())->count() >= $limit) {
            foreach (['amd_action', 'amd_unknown'] as $key) {
                if (($plan[$key] ?? null) === 'MESSAGE') {
                    $plan[$key] = 'HANGUP';
                }
            }
        }

        return $plan;
    }

    /**
     * The caller ID of an auto-dialed call. With VICIdial rules: Use Custom CID AREACODE takes the campaign's AC-CID number for the
     * customer's area code, otherwise the Campaign CID; without them (or when none is set) the dialer's own caller ID.
     *
     * @param array{method: string, level: float, cid: string}|null $dialing
     * @param array{settings: array<string, string>, tables: array<string, list<array<string, mixed>>>}|null $engine
     */
    private function callerId(string $number, ?array $dialing, ?array $engine, string $listCid = ''): string
    {
        $default = (string) config('dialer.auto_dial.caller_id');
        if ($dialing === null || $engine === null) {
            return $default;
        }
        if (strtoupper((string) ($engine['settings']['use_custom_cid'] ?? 'N')) === 'AREACODE') {
            $national = strlen($number) === 11 && $number[0] === '1' ? substr($number, 1) : $number;
            $best = [];
            $bestLength = 0;
            foreach ($engine['tables']['ac_cid'] ?? [] as $row) {
                $area = preg_replace('/\D/', '', (string) ($row['areacode'] ?? '')) ?? '';
                $cid = preg_replace('/\D/', '', (string) ($row['outbound_cid'] ?? '')) ?? '';
                if (($row['active'] ?? 'Y') !== 'Y' || $area === '' || $cid === '' || ! str_starts_with($national, $area) || strlen($area) < $bestLength) {
                    continue;
                }
                if (strlen($area) > $bestLength) {
                    [$best, $bestLength] = [[], strlen($area)];
                }
                $best[] = $cid;
            }
            if ($best !== []) {
                // Several numbers for one area code take turns at random, as VICIdial rotates them.
                return $best[array_rand($best)];
            }
        }
        // The lead's list may carry its own Campaign CID Override.
        if (strlen($listCid) >= 7) {
            return $listCid;
        }

        return strlen($dialing['cid']) >= 7 ? $dialing['cid'] : $default;
    }

    /** Calls that were placed and have not rung out yet. They are marked as not answered once their ring time is over. */
    private function closeRungOut(): void
    {
        $rungOut = DB::table('auto_dial_attempts')->where('outcome', 'placed')
            ->whereRaw("created_at < now() - (coalesce(ring_seconds, ?) * interval '1 second')", [self::RING_SECONDS])->pluck('lead_record_id', 'id');
        if ($rungOut->isEmpty()) {
            return;
        }
        DB::table('auto_dial_attempts')->whereIn('id', $rungOut->keys()->all())->where('outcome', 'placed')->update(['outcome' => 'no_answer']);
        // VICIdial's NA (No Answer AutoDial).
        LeadDialState::set($rungOut->values()->map(fn ($id): int => (int) $id)->all(), 'NA');
    }

    /**
     * The whole campaign's calls in progress, as VICIdial counts its SENT, RINGING, LIVE, XFER and CLOSER calls: those still ringing at
     * the customer, and those answered whose customer has not hung up yet (waiting in the queue, with an agent or with the bot). An
     * answered call is no longer counted after LIVE_MINUTES, as VICIdial clears its live calls, so a missed hang-up never blocks a line.
     */
    private function inProgress(int $organization, int $campaign): int
    {
        $group = CampaignDialerSettings::group($organization, CampaignDialerSettings::root($organization, $campaign));

        return DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('campaign_id', $group ?: [0])
            ->where(fn ($q) => $q->where(fn ($ringing) => $ringing->where('outcome', 'placed')
                ->whereRaw("created_at > now() - (coalesce(ring_seconds, ?) * interval '1 second')", [self::RING_SECONDS]))
                ->orWhere(fn ($live) => $live->where('outcome', 'answered')->whereNull('ended_at')->where('created_at', '>', now()->subMinutes(self::LIVE_MINUTES))))
            ->count();
    }

    private function waitingInQueue(int $organization, string $queue): int
    {
        return DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.direction', 'inbound')->where('c.state', 'active')
            ->where('c.queue_code', $queue)->where('c.started_at', '>', now()->subSeconds(150))
            ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at'))->count();
    }

    /**
     * The leads of the campaign's lists that may be dialed at all: a number that looks like one, not refused too often, and only the
     * lab numbers unless DIALER_AUTO_DIAL_ANY is true. Null when no number may be dialed.
     *
     * @param list<int> $lists
     */
    private function leads(int $organization, array $lists): ?\Illuminate\Database\Query\Builder
    {
        $query = DB::table('lead_records as r')->where('r.organization_id', $organization)->whereIn('r.list_id', $lists)->whereNull('r.deleted_at')
            ->whereRaw("(r.attributes->>'phone_number') ~ '^[+]?[0-9][0-9 ().-]*$'")
            ->whereRaw("(select count(*) from auto_dial_attempts a where a.lead_record_id = r.id and a.outcome = 'refused') < ?", [self::MAX_REFUSALS]);
        if (! config('dialer.auto_dial.any_number')) {
            $allowed = [];
            foreach (config('dialer.lab_destinations', []) as $lab) {
                $digits = PhoneNumber::digits((string) $lab);
                $allowed[] = $digits;
                $allowed[] = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
            }
            if ($allowed === []) {
                return null;
            }
            $query->whereRaw("regexp_replace(r.attributes->>'phone_number', '[^0-9]', '', 'g') in (".implode(',', array_fill(0, count($allowed), '?')).')', $allowed);
        }

        return $query;
    }

    /**
     * VICIdial's Drop Call Seconds and Drop Action: how long an answered customer waits in the queue for an agent, and what happens
     * when nobody took them by then. HANGUP ends the call; AUDIO (and MESSAGE) plays the Safe Harbor Audio first; IN_GROUP sends the
     * customer to the queue of the campaign chosen as Drop Transfer Group. VOICEMAIL and CALLMENU are not offered yet and hang up, as
     * does AUDIO without a file the call server can play, or IN_GROUP without another campaign.
     *
     * @param array<string, string> $settings the campaign's VICIdial settings (with the screen's defaults)
     * @return array{drop_seconds: int, drop_action: string, drop_audio?: string, drop_queue?: string}
     */
    private function dropPlan(int $organization, array $settings, string $queue): array
    {
        $seconds = trim((string) ($settings['drop_call_seconds'] ?? ''));
        $plan = ['drop_seconds' => ctype_digit($seconds) ? max(1, min(99, (int) $seconds)) : 30, 'drop_action' => 'HANGUP'];
        $action = strtoupper((string) ($settings['drop_action'] ?? 'HANGUP'));
        if (in_array($action, ['AUDIO', 'MESSAGE'], true)) {
            $path = $this->audio->path($organization, trim((string) ($settings['safe_harbor_audio'] ?? '')));
            if ($path !== null) {
                $plan = ['drop_action' => 'AUDIO', 'drop_audio' => $path] + $plan;
            }
        } elseif ($action === 'IN_GROUP') {
            $target = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
                ->where('code', trim((string) ($settings['drop_inbound_group'] ?? '')))->first(['id', 'parent_id']);
            $other = $target === null ? null : CampaignDialerSettings::queueName($organization, (int) ($target->parent_id ?? $target->id));
            if ($other !== null && $other !== $queue) {
                $plan = ['drop_action' => 'IN_GROUP', 'drop_queue' => $other] + $plan;
            }
        }

        return $plan;
    }

    /**
     * The campaign's answering machine settings: what happens when AMD hears a machine (amd_action) and when it cannot tell
     * (amd_unknown, VICIdial's CPD Unknown Action; none sends the call to an agent).
     *
     *   AMD send to Action N             HANGUP (the machine gets its disposition, as before)
     *   Y and CPD AMD Action DISABLED    MESSAGE: the Answering Machine Message, as VICIdial's AMD send to vm exten
     *   DISPO / CALLMENU                 HANGUP (call menus are not available yet)
     *   MESSAGE                          the Answering Machine Message, after WaitForSilence when it is set, then hang up
     *   INGROUP                          the queue of the campaign chosen as AMD Inbound Group
     *
     * A MESSAGE without a file the call server can play, or an INGROUP without another campaign, hangs up.
     *
     * @param array<string, string> $settings
     * @return array<string, int|string>
     */
    private function amdPlan(int $organization, array $settings, string $queue): array
    {
        $resolve = function (string $action) use ($organization, $settings, $queue): array {
            if ($action === 'MESSAGE') {
                $path = $this->audio->path($organization, trim((string) ($settings['am_message_exten'] ?? '')), SafeHarborAudio::MACHINE);

                return $path === null ? ['HANGUP', []] : ['MESSAGE', ['amd_audio' => $path]];
            }
            if ($action === 'INGROUP') {
                $target = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
                    ->where('code', trim((string) ($settings['amd_inbound_group'] ?? '')))->first(['id', 'parent_id']);
                $other = $target === null ? null : CampaignDialerSettings::queueName($organization, (int) ($target->parent_id ?? $target->id));

                return $other !== null && $other !== $queue ? ['INGROUP', ['amd_queue' => $other]] : ['HANGUP', []];
            }

            return ['HANGUP', []];
        };
        $machine = strtoupper((string) ($settings['amd_send_to_vmx'] ?? 'N')) !== 'Y' ? 'HANGUP'
            : match (strtoupper((string) ($settings['cpd_amd_action'] ?? 'DISABLED'))) { 'DISABLED', 'MESSAGE' => 'MESSAGE', 'INGROUP' => 'INGROUP', default => 'HANGUP' };
        [$action, $extra] = $resolve($machine);
        $plan = ['amd_action' => $action] + $extra;
        $unknown = strtoupper((string) ($settings['cpd_unknown_action'] ?? 'DISABLED'));
        if ($unknown !== 'DISABLED') {
            [$action, $extra] = $resolve(match ($unknown) { 'MESSAGE' => 'MESSAGE', 'INGROUP' => 'INGROUP', default => 'HANGUP' });
            $plan += ['amd_unknown' => $action] + $extra;
        }
        if (in_array('MESSAGE', [$plan['amd_action'], $plan['amd_unknown'] ?? ''], true)) {
            // WaitForSilence(silence ms, times, at most seconds): three numbers, so it never waits without end.
            if (preg_match('/^\s*(\d{1,5})\s*(?:,\s*(\d{1,2})\s*)?(?:,\s*(\d{1,3})\s*)?$/D', (string) ($settings['waitforsilence_options'] ?? ''), $m) === 1) {
                $plan['amd_wfs'] = max(100, min(10000, (int) $m[1])).'^'.max(1, min(10, (int) ($m[2] ?? 1) ?: 1)).'^'.max(1, min(60, (int) ($m[3] ?? 30) ?: 30));
            }
            $limit = trim((string) ($settings['vmm_daily_limit'] ?? '0'));
            $plan['amd_daily_limit'] = ctype_digit($limit) ? (int) $limit : 0;
        }

        return $plan;
    }

    /**
     * @param list<int> $lists
     * @param array<string, mixed> $drop what happens to an answered customer nobody takes (see dropPlan) and to a machine (see amdPlan)
     */
    private function placeNext(int $organization, int $campaign, array $lists, array $saved, string $queue, array $drop = []): ?int
    {
        $ring = $saved['dial_timeout'];
        $dialing = $this->settings->dialing($organization, $campaign);
        $engine = $this->settings->campaignEngine($organization, $campaign);
        // An active bot of the campaign takes the answered customer first and hands the call to an agent.
        $bot = VoiceBots::forCampaign($organization, $campaign);
        if ($bot !== null && ! VoiceBots::ready($bot['endpoint'], $this->provider)) {
            // A bot that is On but not let in yet, or without the dialplan on the call server, would drop answered customers: nobody is called.
            if (Cache::add('bot-not-ready-log:'.$campaign, true, 300)) {
                Log::warning('auto_dial.bot_not_ready', ['organization' => $organization, 'campaign' => $campaign]);
            }

            return null;
        }
        $query = $this->leads($organization, $lists);
        if ($query === null) {
            return null;
        }
        // The next leads come from the campaign's hopper, in the order they were loaded (each is checked again first).
        $candidates = $this->hopper->next($organization, $campaign, $lists, $query, self::CANDIDATES);
        // Each list's Campaign CID Override (Modify list), used for its leads' calls.
        $listCids = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-vicidial')->whereIn('name', array_map('strval', $lists))->get(['name', 'fields'])
            ->mapWithKeys(fn ($r): array => [(int) $r->name => preg_replace('/\D/', '', (string) ($r->fields['campaign_cid_override'] ?? '')) ?? ''])->all();
        foreach ($candidates as $lead) {
            $number = PhoneNumber::digits((string) (json_decode((string) $lead->attributes, true)['phone_number'] ?? ''));
            $number = strlen($number) === 10 ? '1'.$number : $number;
            $ref = null;
            try {
                $decision = $this->guard->check($organization, $number);
                if (! $decision['eligible']) {
                    $outcome = 'refused';
                } else {
                    $amd = ($saved['amd_enabled'] ?? false) && in_array($saved['amd_calls'] ?? 'auto', ['auto', 'both'], true);
                    $ref = $this->provider->perform($organization, 'auto-dial', ['destination' => $number,
                        'caller_id' => $this->callerId($number, $dialing, $engine, $listCids[(int) ($lead->list_id ?? 0)] ?? ''), 'ring_seconds' => $ring, 'queue' => $queue] + $this->forLead($drop, (int) $lead->id, $bot === null && $amd)
                        + ($bot === null ? ($amd ? ['amd' => true] : []) : ['bot_did' => $bot['did'], 'bot_endpoint' => $bot['endpoint']]))['provider_ref'];
                    $outcome = 'placed';
                }
            } catch (ValidationException) {
                // Do Not Call, revoked consent or closed calling hours: the number is not dialed.
                $outcome = 'refused';
            }
            DB::table('auto_dial_attempts')->insert(['organization_id' => $organization, 'campaign_id' => $campaign, 'lead_record_id' => $lead->id,
                'number' => substr($number, 0, 16), 'provider_ref' => $ref, 'outcome' => $outcome, 'ring_seconds' => $ring, 'created_at' => now(),
                'bot_id' => $outcome === 'placed' && $bot !== null ? $bot['id'] : null]);
            // Dialed or refused, the lead leaves the hopper (VICIdial deletes the hopper row once the call is placed).
            $this->hopper->remove($organization, $campaign, [(int) $lead->id]);
            if ($outcome === 'placed') {
                LeadDialState::placed((int) $lead->id);
                Log::info('auto_dial.placed', ['organization' => $organization, 'campaign' => $campaign, 'lead' => (int) $lead->id]);

                return (int) $lead->id;
            }
        }

        return null;
    }
}
