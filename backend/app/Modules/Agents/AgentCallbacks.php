<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\CallControl\OriginateGuard;
use App\Modules\Compliance\ContactEligibility;
use App\Modules\Identity\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * VICIdial scheduled callbacks for the softphone: an agent schedules one at wrap-up (for themselves only, USERONLY, or for
 * anyone on the campaign), sees the ones due to them, starts one, and finishes or cancels it. The campaign settings
 * decide what is allowed: Scheduled Callbacks, Days Limit (calendar days), Active Limit (USERONLY callbacks only; the
 * Custom 3 field of the user can override it), Display Days (calendar days), Hours Block (USERONLY callbacks stay hidden
 * for that long), Calltime Block, Count and Alert, User-only Move Minutes, Auto Reschedule (ANYONE callbacks) and Local
 * Timezones; and the agent's own Agent-Only Callbacks and Next-Dial My Callbacks. Only numbers that have a lead record can
 * be scheduled (consent and suppression are checked first), and a callback whose number has since been suppressed is not
 * offered, so a callback never reaches a number the system may not contact.
 */
final class AgentCallbacks
{
    /** Customer time zones the agent can pick when Local Timezones is on, by the container the campaign names. */
    private const ZONES = [
        'CANADA' => ['America/St_Johns', 'America/Halifax', 'America/Toronto', 'America/Winnipeg', 'America/Edmonton', 'America/Vancouver'],
        'AUSTRALIA' => ['Australia/Perth', 'Australia/Adelaide', 'Australia/Darwin', 'Australia/Brisbane', 'Australia/Sydney', 'Australia/Melbourne'],
        'USA' => ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'America/Anchorage', 'Pacific/Honolulu'],
    ];

    public function __construct(private readonly CampaignSettings $settings, private readonly CampaignAccess $access, private readonly OriginateGuard $guard) {}

    /** @return array{items: list<array<string, mixed>>, due: int, count: int, alert: string, settings: array<string, mixed>} */
    public function list(User $user, int $organization): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        $zone = $this->zone($organization);
        $now = CarbonImmutable::now();
        $blocked = ContactEligibility::activeSuppressions($organization)->pluck('subject_ref')->all();
        $displayDays = (int) $s['callback_display_days'];
        $hoursBlock = (int) $s['callback_hours_block'];
        $items = [];
        foreach ($this->visible($user, $organization, $s)->orderBy('c.requested_at')->limit(200)->get() as $row) {
            $at = CarbonImmutable::parse($row->requested_at);
            if (in_array($row->subject_ref, $blocked, true)) {
                continue; // a number suppressed after the callback was set is never offered
            }
            if ($displayDays > 0 && $at->greaterThan($now->setTimezone($zone)->startOfDay()->addDays($displayDays)->subSecond())) {
                continue; // Display Days: only callbacks that trigger within that many calendar days (1 = until midnight today)
            }
            if ($row->user_only && $hoursBlock > 0 && CarbonImmutable::parse($row->set_at)->addHours($hoursBlock)->greaterThan($now)) {
                continue; // Hours Block: a USERONLY callback stays out of the list for that long after it was set
            }
            $attributes = json_decode((string) $row->attributes, true) ?: [];
            $due = $at->lessThanOrEqualTo($now);
            $outside = $s['callback_list_calltime'] === 'ENABLED' && ! $this->withinCallTime($now, $zone, (string) $s['local_call_time']);
            $items[] = ['id' => (int) $row->id, 'number' => (string) ($attributes['phone_number'] ?? ''),
                'name' => trim(($attributes['first_name'] ?? '').' '.($attributes['last_name'] ?? '')) ?: null,
                'scheduled_at' => $at->toIso8601String(), 'timezone' => (string) $row->timezone, 'comments' => $row->comments, 'user_only' => (bool) $row->user_only,
                'mine' => (int) $row->agent_id === $user->id, 'status' => (string) $row->status, 'due' => $due,
                // Force Dial ignores the call time; Calltime Block otherwise keeps the callback from being dialed outside it.
                'can_dial' => ! $outside || ($s['scheduled_callbacks_force_dial'] === 'Y' && $row->user_only)];
        }
        $due = count(array_filter($items, fn (array $i): bool => $i['due']));

        return ['items' => $items, 'due' => $due, 'count' => $s['scheduled_callbacks_count'] === 'LIVE' ? $due : count($items), 'alert' => $s['scheduled_callbacks_alert'], 'settings' => [
            'allowed' => $s['scheduled_callbacks'] !== 'N', 'agent_only_allowed' => $s['agent_only_callbacks_allowed'] === 'Y',
            'my_callback_default' => $s['my_callback_option'] === 'CHECKED', 'days_limit' => (int) $s['callback_days_limit'],
            'force_dial' => $s['scheduled_callbacks_force_dial'] === 'Y', 'show_previous' => $s['show_previous_callback'] === 'ENABLED',
            'timezones' => $this->zones($s['scheduled_callbacks_timezones_container']), 'user_only_open' => $this->userOnlyRoom($user, $organization, $s)]];
    }

    /** @return array<string, mixed> the new callback as listed */
    public function schedule(User $user, int $organization, string $number, CarbonImmutable $at, ?string $comments, bool $userOnly, ?string $timezone = null): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        if ($s['scheduled_callbacks'] === 'N') {
            throw ValidationException::withMessages(['scheduled_at' => ['Scheduled callbacks are turned off for your campaign.']]);
        }
        if ($userOnly && $s['agent_only_callbacks_allowed'] === 'N') {
            throw ValidationException::withMessages(['user_only' => ['You may not schedule callbacks for yourself only.']]);
        }
        $zone = $this->zone($organization);
        $days = (int) $s['callback_days_limit'];
        // Days Limit: only that many calendar days from today are selectable (0 is unlimited).
        if ($days > 0 && $at->greaterThan(CarbonImmutable::now($zone)->startOfDay()->addDays($days + 1)->subSecond())) {
            throw ValidationException::withMessages(['scheduled_at' => ['A callback can be scheduled at most '.$days.' day(s) ahead.']]);
        }
        $zones = $this->zones($s['scheduled_callbacks_timezones_container']);
        if ($timezone !== null && $zones !== [] && ! in_array($timezone, $zones, true)) {
            throw ValidationException::withMessages(['timezone' => ['Choose one of the time zones offered.']]);
        }
        // A suppressed, revoked or expired subject is refused here; a number without a lead record cannot be scheduled.
        $check = $this->guard->check($organization, $number, 'number');
        $lead = $this->guard->lead($organization, $number);
        if ($lead === null || ! $check['subject_known']) {
            throw ValidationException::withMessages(['number' => ['Callbacks need a lead record for this number.']]);
        }
        $campaign = $this->settings->effective($user, $organization)['campaign']['id'] ?? null;

        $id = DB::transaction(function () use ($user, $organization, $lead, $at, $comments, $userOnly, $campaign, $s, $timezone): int {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            // One live callback per lead: a new one replaces it.
            DB::table('requested_callbacks')->where('organization_id', $organization)->where('list_id', $lead->list_id)->where('subject_ref', $lead->subject_ref)
                ->whereIn('status', ['ACTIVE', 'LIVE'])->update(['status' => 'CANCELLED', 'cancelled_at' => now()]);
            // Active Limit: only USERONLY callbacks count, and a full limit only stops "my callback only" (not the callback).
            if ($userOnly && ! $this->userOnlyRoom($user, $organization, $s)) {
                throw ValidationException::withMessages(['user_only' => ['You already have the most callbacks for yourself only. Choose a callback for anyone.']]);
            }

            return (int) DB::table('requested_callbacks')->insertGetId(['organization_id' => $organization, 'list_id' => $lead->list_id, 'subject_ref' => $lead->subject_ref,
                'requested_at' => $at->utc(), 'timezone' => $timezone ?? 'UTC', 'agent_id' => $user->id, 'campaign_id' => $campaign, 'user_only' => $userOnly,
                'comments' => $comments === null || $comments === '' ? null : mb_substr($comments, 0, 255), 'status' => 'ACTIVE', 'set_at' => now()]);
        });

        return collect($this->list($user, $organization)['items'])->firstWhere('id', $id) ?? ['id' => $id];
    }

    /** Start (LIVE) when the agent dials it, done when handled, cancelled when withdrawn. */
    public function move(User $user, int $organization, int $id, string $to): void
    {
        $s = $this->settings->orDefaults($user, $organization);
        $row = $this->visible($user, $organization, $s)->where('c.id', $id)->first();
        abort_if($row === null, 404);
        if ($to === 'CANCELLED' && (int) $row->agent_id !== $user->id) {
            abort(403, 'Only the agent who scheduled a callback can cancel it.');
        }
        if ($to === 'LIVE') {
            $forced = $s['scheduled_callbacks_force_dial'] === 'Y' && $row->user_only;
            abort_if($s['callback_list_calltime'] === 'ENABLED' && ! $forced && ! $this->withinCallTime(CarbonImmutable::now(), $this->zone($organization), (string) $s['local_call_time']),
                409, 'This callback cannot be dialed outside the campaign call time.');
            abort_if(in_array($row->subject_ref, ContactEligibility::activeSuppressions($organization)->pluck('subject_ref')->all(), true), 409, 'This number can no longer be contacted.');
        }
        DB::table('requested_callbacks')->where('id', $id)->update(array_filter([
            'status' => $to, 'cancelled_at' => $to === 'CANCELLED' ? now() : null, 'completed_at' => $to === 'DONE' ? now() : null,
            'agent_id' => $to === 'LIVE' ? $user->id : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * A saved call ends the callback this agent had started on that lead. An ANYONE callback whose call was not a human
     * answer is set again for the next DAY/WEEK/MONTH at the same time when Auto Reschedule asks for it.
     */
    public function finishFor(User $user, int $organization, string $number, bool $humanAnswered = true): void
    {
        $lead = $this->guard->lead($organization, $number);
        if ($lead === null) {
            return;
        }
        $s = $this->settings->orDefaults($user, $organization);
        $live = DB::table('requested_callbacks')->where('organization_id', $organization)->where('list_id', $lead->list_id)->where('subject_ref', $lead->subject_ref)
            ->where('agent_id', $user->id)->where('status', 'LIVE')->get();
        foreach ($live as $callback) {
            $next = ! $humanAnswered && ! $callback->user_only ? $this->nextSlot(CarbonImmutable::parse($callback->requested_at), (string) $s['scheduled_callbacks_auto_reschedule']) : null;
            DB::table('requested_callbacks')->where('id', $callback->id)->update($next === null
                ? ['status' => 'DONE', 'completed_at' => now()]
                : ['status' => 'ACTIVE', 'agent_id' => null, 'requested_at' => $next->utc()]);
        }
    }

    /** The subject references of callbacks that are due to this agent now, for Next-Dial My Callbacks. @return list<string> */
    public function dueSubjects(User $user, int $organization): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        if ($s['next_dial_my_callbacks'] !== 'ENABLED' || $s['scheduled_callbacks'] === 'N') {
            return [];
        }
        if ($s['callback_list_calltime'] === 'ENABLED' && ! $this->withinCallTime(CarbonImmutable::now(), $this->zone($organization), (string) $s['local_call_time'])) {
            return [];
        }
        $blocked = ContactEligibility::activeSuppressions($organization)->pluck('subject_ref')->all();

        return $this->visible($user, $organization, $s)->where('c.requested_at', '<=', now())->where('c.status', 'ACTIVE')->orderBy('c.requested_at')
            ->pluck('c.subject_ref')->map(fn ($r): string => (string) $r)->reject(fn (string $r): bool => in_array($r, $blocked, true))->values()->all();
    }

    /** Mark the callback of a lead LIVE when auto-dial serves it. */
    public function startFor(User $user, int $organization, string $subject): void
    {
        DB::table('requested_callbacks as c')->where('c.organization_id', $organization)->where('c.subject_ref', $subject)->where('c.status', 'ACTIVE')
            ->where('c.requested_at', '<=', now())->update(['status' => 'LIVE', 'agent_id' => $user->id]);
    }

    /** DAY_n, WEEK_n or MONTH_n after the callback's own time; null when Auto Reschedule is off. */
    public function nextSlot(CarbonImmutable $from, string $mode): ?CarbonImmutable
    {
        if (preg_match('/^(DAY|WEEK|MONTH)_([1-9])$/D', $mode, $m) !== 1) {
            return null;
        }
        $n = (int) $m[2];
        $next = match ($m[1]) { 'DAY' => $from->addDays($n), 'WEEK' => $from->addWeeks($n), default => $from->addMonthsNoOverflow($n) };

        return $next->greaterThan(CarbonImmutable::now()) ? $next : CarbonImmutable::now()->addDay();
    }

    /** Whether Active Limit still leaves room for another USERONLY callback (a user's Custom 3 number overrides the limit). */
    private function userOnlyRoom(User $user, int $organization, array $s): bool
    {
        $limit = (int) $s['callback_active_limit'];
        $own = DB::table('users')->where('id', $user->id)->value('vicidial');
        $custom = (string) ((is_string($own) ? (json_decode($own, true) ?: []) : [])['settings']['custom_three'] ?? '');
        if ($s['callback_active_limit_override'] === 'Y' && preg_match('/^\d{1,4}$/D', $custom) === 1) {
            $limit = (int) $custom;
        }

        return $limit <= 0 || DB::table('requested_callbacks')->where('organization_id', $organization)->where('agent_id', $user->id)->where('user_only', true)
            ->whereIn('status', ['ACTIVE', 'LIVE'])->count() < $limit;
    }

    /** @return list<string> */
    private function zones(string $container): array
    {
        $name = strtoupper(trim($container));
        if ($name === '' || $name === '---DISABLED---' || $name === 'DISABLED') {
            return [];
        }

        return self::ZONES[str_contains($name, 'CANADA') ? 'CANADA' : (str_contains($name, 'AUSTRALIA') ? 'AUSTRALIA' : 'USA')];
    }

    private function zone(int $organization): string
    {
        return (string) (DB::table('organization_settings_versions')->where('organization_id', $organization)->orderByDesc('version')->value('timezone') ?: 'UTC');
    }

    /** A VICIdial call time such as 12pm-5pm or 24hours; one this app cannot read allows every hour. */
    private function withinCallTime(CarbonImmutable $now, string $zone, string $callTime): bool
    {
        if (preg_match('/^(\d{1,2})(am|pm)-(\d{1,2})(am|pm)/i', trim($callTime), $m) !== 1) {
            return true;
        }
        $hour = fn (string $h, string $ap): int => ((int) $h % 12) + (strtolower($ap) === 'pm' ? 12 : 0);
        $start = $hour($m[1], $m[2]);
        $end = $hour($m[3], $m[4]) ?: 24;
        $current = (int) $now->setTimezone($zone)->format('G');

        return $start <= $end ? ($current >= $start && $current < $end) : ($current >= $start || $current < $end);
    }

    /** Callbacks this member may see: their own, plus anyone-callbacks of their campaigns, plus overdue user-only ones once moved. */
    private function visible(User $user, int $organization, array $s): \Illuminate\Database\Query\Builder
    {
        $ids = $this->access->ids($user, $organization);
        $move = (int) $s['callback_useronly_move_minutes'];
        $query = DB::table('requested_callbacks as c')->join('lead_records as r', fn ($j) => $j->on('r.list_id', '=', 'c.list_id')->on('r.subject_ref', '=', 'c.subject_ref'))
            ->where('c.organization_id', $organization)->whereIn('c.status', ['ACTIVE', 'LIVE'])->whereNull('c.cancelled_at')
            ->select('c.id', 'c.subject_ref', 'c.requested_at', 'c.comments', 'c.user_only', 'c.agent_id', 'c.status', 'c.timezone', 'c.set_at', 'r.attributes');
        if ($ids !== null) {
            $query->where(fn ($q) => $q->whereNull('c.campaign_id')->orWhereIn('c.campaign_id', $ids ?: [0]));
        }
        // Callbacks made before agents could schedule them (no agent, no campaign) stay on the admin screen only, and a callback
        // another agent has started is theirs.
        $query->where(fn ($q) => $q->whereNotNull('c.agent_id')->orWhereNotNull('c.campaign_id'))
            ->where(fn ($q) => $q->where('c.status', 'ACTIVE')->orWhere('c.agent_id', $user->id));

        return $query->where(function ($q) use ($user, $move): void {
            $q->where('c.agent_id', $user->id)->orWhere(function ($q2) use ($move): void {
                $q2->where('c.user_only', false);
                if ($move > 0) {
                    // An overdue user-only callback moves to anyone after User-only Move Minutes.
                    $q2->orWhere('c.requested_at', '<=', now()->subMinutes($move));
                }
            });
        });
    }
}
