<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\CallControl\OriginateGuard;
use App\Modules\Identity\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * VICIdial scheduled callbacks for the softphone: an agent schedules one at wrap-up (for themselves only or for anyone
 * on the campaign), sees the ones due to them, starts one, and finishes or cancels it. The campaign's Scheduled
 * Callbacks, Days Limit, Active Limit, Display Days and User-only Move Minutes, and the agent's own Agent-Only
 * Callbacks, decide what is allowed. Only numbers that have a lead record can be scheduled (consent and suppression
 * are checked first), so a callback never reaches a number the system may not contact.
 */
final class AgentCallbacks
{
    public function __construct(private readonly CampaignSettings $settings, private readonly CampaignAccess $access, private readonly OriginateGuard $guard) {}

    /** @return array{items: list<array<string, mixed>>, due: int, count: int, alert: string, settings: array<string, mixed>} */
    public function list(User $user, int $organization): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        $now = CarbonImmutable::now();
        $rows = $this->visible($user, $organization, $s)->orderBy('c.requested_at')->limit(200)->get();
        $limitDays = (int) $s['callback_display_days'];
        $items = [];
        foreach ($rows as $row) {
            $at = CarbonImmutable::parse($row->requested_at);
            if ($limitDays > 0 && $at->greaterThan($now->addDays($limitDays))) {
                continue;
            }
            $attributes = json_decode((string) $row->attributes, true) ?: [];
            $items[] = ['id' => (int) $row->id, 'number' => (string) ($attributes['phone_number'] ?? ''),
                'name' => trim(($attributes['first_name'] ?? '').' '.($attributes['last_name'] ?? '')) ?: null,
                'scheduled_at' => $at->toIso8601String(), 'comments' => $row->comments, 'user_only' => (bool) $row->user_only,
                'mine' => (int) $row->agent_id === $user->id, 'status' => (string) $row->status, 'due' => $at->lessThanOrEqualTo($now)];
        }
        $due = count(array_filter($items, fn (array $i): bool => $i['due']));
        $count = $s['scheduled_callbacks_count'] === 'LIVE' ? $due : count($items);

        return ['items' => $items, 'due' => $due, 'count' => $count, 'alert' => $s['scheduled_callbacks_alert'], 'settings' => [
            'allowed' => $s['scheduled_callbacks'] !== 'N', 'agent_only_allowed' => $s['agent_only_callbacks_allowed'] === 'Y',
            'my_callback_default' => $s['my_callback_option'] === 'CHECKED', 'days_limit' => (int) $s['callback_days_limit']]];
    }

    /** @return array<string, mixed> the new callback as listed */
    public function schedule(User $user, int $organization, string $number, CarbonImmutable $at, ?string $comments, bool $userOnly): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        if ($s['scheduled_callbacks'] === 'N') {
            throw ValidationException::withMessages(['scheduled_at' => ['Scheduled callbacks are turned off for your campaign.']]);
        }
        if ($userOnly && $s['agent_only_callbacks_allowed'] === 'N') {
            throw ValidationException::withMessages(['user_only' => ['You may not schedule callbacks for yourself only.']]);
        }
        $days = (int) $s['callback_days_limit'];
        if ($days > 0 && $at->greaterThan(CarbonImmutable::now()->addDays($days))) {
            throw ValidationException::withMessages(['scheduled_at' => ['A callback can be scheduled at most '.$days.' day(s) ahead.']]);
        }
        // A suppressed, revoked or expired subject is refused here; a number without a lead record cannot be scheduled.
        $check = $this->guard->check($organization, $number, 'number');
        $lead = $this->guard->lead($organization, $number);
        if ($lead === null || ! $check['subject_known']) {
            throw ValidationException::withMessages(['number' => ['Callbacks need a lead record for this number.']]);
        }
        $campaign = $this->settings->effective($user, $organization)['campaign']['id'] ?? null;
        $limit = (int) $s['callback_active_limit'];

        $id = DB::transaction(function () use ($user, $organization, $lead, $at, $comments, $userOnly, $campaign, $limit): int {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            // One live callback per lead: a new one replaces it.
            DB::table('requested_callbacks')->where('organization_id', $organization)->where('list_id', $lead->list_id)->where('subject_ref', $lead->subject_ref)
                ->whereIn('status', ['ACTIVE', 'LIVE'])->update(['status' => 'CANCELLED', 'cancelled_at' => now()]);
            if ($limit > 0 && DB::table('requested_callbacks')->where('organization_id', $organization)->where('agent_id', $user->id)
                ->whereIn('status', ['ACTIVE', 'LIVE'])->count() >= $limit) {
                throw ValidationException::withMessages(['scheduled_at' => ['You already have '.$limit.' active callbacks. Finish one first.']]);
            }

            return (int) DB::table('requested_callbacks')->insertGetId(['organization_id' => $organization, 'list_id' => $lead->list_id, 'subject_ref' => $lead->subject_ref,
                'requested_at' => $at->utc(), 'timezone' => 'UTC', 'agent_id' => $user->id, 'campaign_id' => $campaign, 'user_only' => $userOnly,
                'comments' => $comments === null || $comments === '' ? null : mb_substr($comments, 0, 255), 'status' => 'ACTIVE']);
        });

        return collect($this->list($user, $organization)['items'])->firstWhere('id', $id) ?? ['id' => $id];
    }

    /** Start (LIVE) when the agent dials it, done when handled, cancelled when withdrawn. */
    public function move(User $user, int $organization, int $id, string $to): void
    {
        $row = $this->visible($user, $organization, $this->settings->orDefaults($user, $organization))->where('c.id', $id)->first();
        abort_if($row === null, 404);
        if ($to === 'CANCELLED' && (int) $row->agent_id !== $user->id) {
            abort(403, 'Only the agent who scheduled a callback can cancel it.');
        }
        DB::table('requested_callbacks')->where('id', $id)->update(array_filter([
            'status' => $to, 'cancelled_at' => $to === 'CANCELLED' ? now() : null, 'completed_at' => $to === 'DONE' ? now() : null,
            'agent_id' => $to === 'LIVE' ? $user->id : null,
        ], fn ($v) => $v !== null));
    }

    /** A saved call ends the live callbacks of that lead for this agent. */
    public function finishFor(User $user, int $organization, string $number): void
    {
        $lead = $this->guard->lead($organization, $number);
        if ($lead === null) {
            return;
        }
        DB::table('requested_callbacks')->where('organization_id', $organization)->where('list_id', $lead->list_id)->where('subject_ref', $lead->subject_ref)
            ->where('agent_id', $user->id)->where('status', 'LIVE')->update(['status' => 'DONE', 'completed_at' => now()]);
    }

    /** The subject references of callbacks that are due to this agent now, for Next-Dial My Callbacks. @return list<string> */
    public function dueSubjects(User $user, int $organization): array
    {
        $s = $this->settings->orDefaults($user, $organization);
        if ($s['next_dial_my_callbacks'] !== 'ENABLED' || $s['scheduled_callbacks'] === 'N') {
            return [];
        }

        return $this->visible($user, $organization, $s)->where('c.requested_at', '<=', now())->where('c.status', 'ACTIVE')->orderBy('c.requested_at')
            ->pluck('c.subject_ref')->map(fn ($r): string => (string) $r)->all();
    }

    /** Mark the callback of a lead LIVE when auto-dial serves it. */
    public function startFor(User $user, int $organization, string $subject): void
    {
        DB::table('requested_callbacks as c')->where('c.organization_id', $organization)->where('c.subject_ref', $subject)->where('c.status', 'ACTIVE')
            ->where('c.requested_at', '<=', now())->update(['status' => 'LIVE', 'agent_id' => $user->id]);
    }

    /** Callbacks this member may see: their own, plus anyone-callbacks of their campaigns, plus overdue user-only ones once moved. */
    private function visible(User $user, int $organization, array $s): \Illuminate\Database\Query\Builder
    {
        $ids = $this->access->ids($user, $organization);
        $move = (int) $s['callback_useronly_move_minutes'];
        $query = DB::table('requested_callbacks as c')->join('lead_records as r', fn ($j) => $j->on('r.list_id', '=', 'c.list_id')->on('r.subject_ref', '=', 'c.subject_ref'))
            ->where('c.organization_id', $organization)->whereIn('c.status', ['ACTIVE', 'LIVE'])->whereNull('c.cancelled_at')
            ->select('c.id', 'c.subject_ref', 'c.requested_at', 'c.comments', 'c.user_only', 'c.agent_id', 'c.status', 'r.attributes');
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
