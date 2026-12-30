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
 * Server-side progressive dialer. Lists that are switched on for dialing and attached to a campaign are called one number at
 * a time. An answered call waits in the workspace queue: the queue rings the agent who has waited longest (Active mode), while
 * paused and Manual agents are held out of the queue and see the call in their Queue list instead.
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
    public const RETRY_MINUTES = 60;
    public const MAX_ATTEMPTS = 3;
    /** A number the compliance check refused (calling hours closed, Do Not Call) is looked at again later, but is not counted as a call attempt. */
    private const MAX_REFUSALS = 12;
    private const CANDIDATES = 25;

    private readonly VicidialLeadPicker $picker;

    /** @var array<int, true> list ids that are dialed in random order */
    private array $random = [];

    /** @var array<int, array<string, true>> organization => extensions of agents who are ready for a direct call */
    private array $ready = [];

    public function __construct(
        private readonly CallProvider $provider,
        private readonly OriginateGuard $guard,
        private readonly CampaignSettings $settings,
        ?VicidialLeadPicker $picker = null,
    ) {
        $this->picker = $picker ?? app(VicidialLeadPicker::class);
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
        foreach (array_keys($lists) as $organization) {
            $this->syncQueue($organization);
        }

        return $placed;
    }

    /** @return array<int, array<int, list<int>>> organization => campaign => list ids that are on and attached to the campaign */
    private function activeLists(): array
    {
        $found = [];
        $this->random = [];
        foreach (ConfigurationRecord::where('kind', 'list-preferences')->whereNotNull('fields->campaign_id')->get() as $row) {
            if (($row->fields['active'] ?? true) === false || ! ctype_digit((string) $row->name) || ! is_numeric($row->fields['campaign_id'])) {
                continue;
            }
            $found[(int) $row->organization_id][(int) $row->fields['campaign_id']][] = (int) $row->name;
            if (($row->fields['pick_order'] ?? 'top') === 'random') {
                $this->random[(int) $row->name] = true;
            }
        }

        return $found;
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
        if ($agents === []) {
            return null;
        }
        // The campaign rings as many calls together as its dial level says (level 1 is 10 calls, level 2 is 20, ...), filled in one round.
        // Agents on a call or in wrap-up still count: their next customer is already on the line when they are free, and connects at once.
        // Nobody Active and unpaused means no calls; a customer is never left waiting in a list nobody works from.
        $available = count(array_filter($agents, fn (array $a): bool => $a['available']));
        if ($available === 0) {
            return null;
        }
        $saved = CampaignDialerSettings::forCampaign($organization, $campaign);
        // VICIdial rules On: answered calls wait in the campaign's own queue, which rings that campaign's agents only.
        // Off: they wait in the workspace queue, as before.
        $queue = $saved['vicidial_rules']
            ? CampaignDialerSettings::queueName($organization, CampaignDialerSettings::root($organization, $campaign))
            : 'org'.$organization.'support';
        $target = $saved['hopper_target'];
        if ($saved['vicidial_rules']) {
            // VICIdial: MANUAL (or an Auto Dial Level of 0) dials nothing by itself; otherwise the lines are the agents times the level.
            $dialing = $this->settings->dialing($organization, $campaign);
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
            $target = (int) round($counted * $level);
        }
        // At most the campaign's own calls per round (Call Monitoring) are placed in one round, so a round stays short.
        $free = min($saved['calls_per_round'], $target - $this->ringingAndWaiting($organization, $campaign, $queue));
        // As many customers may wait as there are agents to take them; more calls are held back until they are connected.
        if ($this->waitingInQueue($organization, $queue) >= $available) {
            return null;
        }
        $first = null;
        for ($i = 0; $i < $free; $i++) {
            $lead = $this->placeNext($organization, $campaign, $lists, $saved, $queue);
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
                } catch (Throwable) {
                    Log::warning('auto_dial.queue_pause_failed', ['organization' => $organization]);
                }
            }
        }
    }

    /**
     * The caller ID of an auto-dialed call. With VICIdial rules: Use Custom CID AREACODE takes the campaign's AC-CID number for the
     * customer's area code, otherwise the Campaign CID; without them (or when none is set) the dialer's own caller ID.
     *
     * @param array{method: string, level: float, cid: string}|null $dialing
     * @param array{settings: array<string, string>, tables: array<string, list<array<string, mixed>>>}|null $engine
     */
    private function callerId(string $number, ?array $dialing, ?array $engine): string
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

    /** Calls ringing at customers (all groups of the campaign) plus answered calls still waiting in its queue for an agent. */
    private function ringingAndWaiting(int $organization, int $campaign, string $queue): int
    {
        $group = CampaignDialerSettings::group($organization, CampaignDialerSettings::root($organization, $campaign));
        $ringing = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('campaign_id', $group ?: [0])->where('outcome', 'placed')
            ->whereRaw("created_at > now() - (coalesce(ring_seconds, ?) * interval '1 second')", [self::RING_SECONDS])->count();

        return $ringing + $this->waitingInQueue($organization, $queue);
    }

    private function waitingInQueue(int $organization, string $queue): int
    {
        return DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.direction', 'inbound')->where('c.state', 'active')
            ->where('c.queue_code', $queue)->where('c.started_at', '>', now()->subSeconds(150))
            ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at'))->count();
    }

    /** @param list<int> $lists */
    private function placeNext(int $organization, int $campaign, array $lists, array $saved, string $queue): ?int
    {
        $ring = $saved['dial_timeout'];
        $dialing = $saved['vicidial_rules'] ? $this->settings->dialing($organization, $campaign) : null;
        $engine = $saved['vicidial_rules'] ? $this->settings->campaignEngine($organization, $campaign) : null;
        // An active bot of the campaign takes the answered customer first and hands the call to an agent.
        $bot = VoiceBots::forCampaign($organization, $campaign);
        if ($bot !== null && ! VoiceBots::ready($bot['endpoint'], $this->provider)) {
            // A bot that is On but not let in yet, or without the dialplan on the call server, would drop answered customers: nobody is called.
            if (Cache::add('bot-not-ready-log:'.$campaign, true, 300)) {
                Log::warning('auto_dial.bot_not_ready', ['organization' => $organization, 'campaign' => $campaign]);
            }

            return null;
        }
        $query = DB::table('lead_records as r')->where('r.organization_id', $organization)->whereIn('r.list_id', $lists)->whereNull('r.deleted_at')
            ->whereRaw("(r.attributes->>'phone_number') ~ '^[+]?[0-9][0-9 ().-]*$'")
            ->whereRaw("(select count(*) from auto_dial_attempts a where a.lead_record_id = r.id and a.outcome = 'refused') < ?", [self::MAX_REFUSALS]);
        if (! $saved['vicidial_rules']) {
            // Without VICIdial rules: at most three calls to a lead, an hour apart.
            $query->whereRaw("(select count(*) from auto_dial_attempts a where a.lead_record_id = r.id and a.outcome <> 'refused') < ?", [self::MAX_ATTEMPTS])
                ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('auto_dial_attempts as a')->whereColumn('a.lead_record_id', 'r.id')
                    ->where('a.created_at', '>', now()->subMinutes(self::RETRY_MINUTES)));
        }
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
        // Only the states the campaign dials (its chosen states, within its chosen time zones); a lead without a state is not dialed then.
        if (($states = CampaignDialerSettings::allowedStates($saved)) !== null) {
            if ($states === []) {
                return null;
            }
            $query->whereRaw("upper(r.attributes->>'state') in (".implode(',', array_fill(0, count($states), '?')).')', $states);
        }
        // A list set to random order is dialed in random order; every other list from the top, as uploaded.
        // A random list is entered at a random place and worked from there: sorting a whole list of lakhs of leads at random takes minutes.
        // With VICIdial rules the campaign's own settings choose the leads and their order (Dial Statuses, Lead Recycle, List Order...).
        $randomLists = $saved['vicidial_rules'] ? [] : array_values(array_filter($lists, fn (int $l): bool => isset($this->random[$l])));
        $candidates = $saved['vicidial_rules'] ? $this->picker->candidates($organization, $campaign, $lists, $query, self::CANDIDATES) : collect();
        if ($randomLists !== []) {
            $span = DB::table('lead_records')->where('organization_id', $organization)->whereIn('list_id', $randomLists)->selectRaw('min(id) as low, max(id) as high')->first();
            if ($span !== null && $span->low !== null) {
                $candidates = (clone $query)->where('r.id', '>=', random_int((int) $span->low, (int) $span->high))->orderBy('r.id')->limit(self::CANDIDATES)->get(['r.id', 'r.attributes']);
            }
        }
        if ($candidates->isEmpty() && ! $saved['vicidial_rules']) {
            $candidates = $query->orderBy('r.id')->limit(self::CANDIDATES)->get(['r.id', 'r.attributes']);
        }
        foreach ($candidates as $lead) {
            $number = PhoneNumber::digits((string) (json_decode((string) $lead->attributes, true)['phone_number'] ?? ''));
            $number = strlen($number) === 10 ? '1'.$number : $number;
            $ref = null;
            try {
                $decision = $this->guard->check($organization, $number);
                if (! $decision['eligible']) {
                    $outcome = 'refused';
                } else {
                    $ref = $this->provider->perform($organization, 'auto-dial', ['destination' => $number,
                        'caller_id' => $this->callerId($number, $dialing, $engine), 'ring_seconds' => $ring, 'queue' => $queue]
                        + ($bot === null ? (($saved['amd_enabled'] ?? false) && in_array($saved['amd_calls'] ?? 'auto', ['auto', 'both'], true) ? ['amd' => true] : []) : ['bot_did' => $bot['did'], 'bot_endpoint' => $bot['endpoint']]))['provider_ref'];
                    $outcome = 'placed';
                }
            } catch (ValidationException) {
                // Do Not Call, revoked consent or closed calling hours: the number is not dialed.
                $outcome = 'refused';
            }
            DB::table('auto_dial_attempts')->insert(['organization_id' => $organization, 'campaign_id' => $campaign, 'lead_record_id' => $lead->id,
                'number' => substr($number, 0, 16), 'provider_ref' => $ref, 'outcome' => $outcome, 'ring_seconds' => $ring, 'created_at' => now()]);
            if ($outcome === 'placed') {
                LeadDialState::placed((int) $lead->id);
                Log::info('auto_dial.placed', ['organization' => $organization, 'campaign' => $campaign, 'lead' => (int) $lead->id]);

                return (int) $lead->id;
            }
        }

        return null;
    }
}
