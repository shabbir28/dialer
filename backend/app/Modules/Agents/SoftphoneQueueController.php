<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Monitoring\MonitoringReport;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Inbound calls that are waiting in a queue for an agent, oldest first, as the web phone shows them next to the active call.
 * A person whose "receives queue calls" setting is off sees none.
 */
final class SoftphoneQueueController
{
    private const LIMIT = 50;

    public function __invoke(SoftphoneLiveRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        // Super admins never receive queue calls.
        $receives = (bool) $request->user()->receives_queue_calls && ! $request->user()->isSuperAdmin();
        $calls = [];
        if ($receives) {
            $waiting = DB::table('call_records as c')->where('c.organization_id', $organization)->where(fn ($q) => $this->stillWaiting($q, $organization))
                ->where('c.state', 'active')->whereNotNull('c.started_at')
                // A call waiting in a queue, or one from outside that is still ringing an extension directly.
                ->where(fn ($w) => $w->where(fn ($q) => $q->whereNotNull('c.queue_code')->where('c.started_at', '>=', now()->subHours(2)))->orWhere(fn ($q) => $q->whereNull('c.queue_code')->where('c.started_at', '>=', now()->subMinutes(3))->whereExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as o')->whereColumn('o.call_id', 'c.id')->whereNull('o.ended_at'))))
                ->where(fn ($queue) => $this->ownQueues($queue, $organization, (int) $request->user()->id, true));
            $total = (clone $waiting)->count();
            foreach ($waiting->orderBy('c.started_at')->orderBy('c.id')->limit(self::LIMIT)->get(['c.id', 'c.queue_code', 'c.customer_number', 'c.started_at']) as $row) {
                $calls[] = ['id' => (int) $row->id, 'queue' => $row->queue_code, 'number' => MonitoringReport::mask($row->customer_number),
                    'waiting_seconds' => max(0, (int) now()->diffInSeconds($row->started_at, false) * -1)];
            }
        }

        return ApiResponse::success($request, ['receives' => $receives, 'total' => $total ?? 0, 'calls' => $calls])->header('Cache-Control', 'no-store');
    }

    /**
     * A call still waiting for an agent: an inbound call no agent answered, or a call an agent sent to an in-group (LOCAL CLOSER,
     * whatever its direction) whose agent has left it and that no in-group agent has taken yet.
     */
    private function stillWaiting(\Illuminate\Database\Query\Builder $query, int $organization): void
    {
        $query->where(fn ($plain) => $plain->where('c.direction', 'inbound')
            ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at')))
            ->orWhere(fn ($inGroup) => $inGroup->whereRaw('c.queue_code ~ ?', ['^org'.$organization.'i[0-9]+$'])
                ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at')->whereNull('l.ended_at')
                    ->whereRaw("l.leg_ref !~ '^PJSIP/(connectivo|trk-)'")));
    }

    /**
     * The queues this agent may see and answer: the workspace queue, calls still ringing an extension, and the queue of every
     * campaign the agent is assigned to (a campaign's number reaches that campaign's agents only).
     */
    private function ownQueues(\Illuminate\Database\Query\Builder $queue, int $organization, int $user, bool $listing = false): void
    {
        $assigned = DB::table('campaign_assignments')->where('organization_id', $organization)->where('user_id', $user)->pluck('campaign_id')->all();
        $ids = $assigned === [] ? [] : array_values(array_unique(array_merge($assigned, DB::table('campaigns')->where('organization_id', $organization)->whereIn('id', $assigned)->whereNotNull('parent_id')->pluck('parent_id')->all())));
        // A call that is ringing one extension directly belongs to that extension only: no other agent sees it or can take it.
        $own = \App\Modules\Workspace\ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->assigned_user_id', $user)->where('fields->status', 'Active')->first();
        $number = (string) ($own?->fields['number'] ?? '');
        $queue->where(fn ($direct) => $direct->whereNull('c.queue_code')->when($number === '', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($number !== '', fn ($q) => $q->whereExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as dl')->whereColumn('dl.call_id', 'c.id')->whereNull('dl.ended_at')->where('dl.leg_ref', 'like', 'PJSIP/'.$number.'-%'))));
        if ($listing) {
            // The list shows every queue except the queues of campaigns this agent is not assigned to (their numbers' queues and
            // their auto dialer queues).
            $queue->orWhere(fn ($other) => $other->where('c.queue_code', 'not like', 'org'.$organization.'c%')->where('c.queue_code', 'not like', 'org'.$organization.'a%')
                ->whereRaw('c.queue_code !~ ?', ['^org'.$organization.'i[0-9]']));
        } else {
            $queue->orWhereIn('c.queue_code', ['org'.$organization.'support', 'org'.$organization.'in']);
        }
        if ($ids !== []) {
            $queue->orWhereIn('c.queue_code', array_map(fn ($id): string => 'org'.$organization.'c'.$id, $ids));
        }
        // The in-groups that list this agent.
        $groups = \App\Modules\Inbound\InGroupQueues::memberOf($organization, $user);
        if ($groups !== []) {
            $queue->orWhereIn('c.queue_code', $groups);
        }
        // The auto dialer queues of this agent's own campaigns.
        $own = \App\Modules\Dialing\CampaignDialerSettings::queuesOf($organization, $user);
        if ($own !== []) {
            $queue->orWhereIn('c.queue_code', $own);
        }
    }

    /**
     * The signed-in agent takes one waiting call from the Queue list: the customer is moved out of the queue and rings the
     * agent's own extension. Only a call that is still waiting in this workspace's queue can be taken, and only by an agent
     * who receives queue calls, has an extension and is not already on a call.
     */
    public function take(SoftphoneLiveRequest $request, int $organization, int $call, CallProvider $provider, SoftphoneExtension $extensions, SoftphoneCallLookup $lookup): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        abort_unless($request->user()->receives_queue_calls && ! $request->user()->isSuperAdmin(), 403, 'Queue calls are switched off for you.');
        $line = $extensions->resolve($organization, $request->user());
        abort_if($line === null, 422, 'No active softphone extension is assigned to you.');
        // Busy means an answered call that is still going. A leg that is only ringing (the queue is ringing this extension for the very call being taken) is not.
        $endpoint = SoftphoneExtension::browserEndpoint($line, $request->user());
        $busy = DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')->where('c.organization_id', $organization)->where('c.state', 'active')
            ->where('c.last_event_at', '>', now()->subMinutes(15))->where('l.leg_ref', 'like', 'PJSIP/'.$endpoint.'-%')
            ->whereNull('l.ended_at')->whereNotNull('l.answered_at')->exists();
        abort_if($busy, 409, 'Finish your current call first.');
        $waiting = DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.id', $call)->where(fn ($q) => $this->stillWaiting($q, $organization))->where('c.state', 'active')
            ->where(fn ($queue) => $this->ownQueues($queue, $organization, (int) $request->user()->id))->exists();
        abort_unless($waiting, 409, 'That call is no longer waiting.');
        $channel = DB::table('call_legs')->where('call_id', $call)->whereNull('ended_at')->pluck('leg_ref')
            ->first(fn (string $leg): bool => preg_match('/^PJSIP\/([A-Za-z0-9_-]+)-[0-9a-f]{8}$/D', $leg, $m) === 1 && ! ctype_digit($m[1]) && ! str_starts_with($m[1], 'sa-'));
        abort_if($channel === null, 409, 'That call is no longer waiting.');
        // Agents who become free together all reach for the oldest call: only the first one gets it, the others take the next.
        $claim = 'softphone-queue-take:'.$call;
        abort_unless(\Illuminate\Support\Facades\Cache::add($claim, (int) $request->user()->id, 20) || (string) \Illuminate\Support\Facades\Cache::get($claim) === (string) $request->user()->id, 409, 'That call is no longer waiting.');
        try {
            $outcome = $provider->supports('transfer')
                ? $provider->perform($organization, 'transfer', ['channel' => $channel, 'extension' => (string) $line->fields['number']])
                : ['mode' => 'simulation', 'dispatched' => false, 'provider_ref' => 'simulation'];
        } catch (\RuntimeException) {
            \Illuminate\Support\Facades\Cache::forget($claim);
            abort(409, 'The call server did not accept the request.');
        }
        \App\Modules\Identity\AuditTrail::record($request, 'softphone.queue.taken', 'organization:'.$organization, (string) $call);

        return ApiResponse::success($request, ['call_id' => $call, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched']]);
    }

    /**
     * The signed-in agent hangs up a customer who is still waiting in the queue (the Hang up button of the Queue list).
     * Only a call that is still waiting in this workspace's queue, or still ringing an extension, can be dropped, and only by
     * an agent who receives queue calls.
     */
    public function hangup(SoftphoneLiveRequest $request, int $organization, int $call, CallProvider $provider): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        abort_unless($request->user()->receives_queue_calls && ! $request->user()->isSuperAdmin(), 403, 'Queue calls are switched off for you.');
        $waiting = DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.id', $call)->where(fn ($q) => $this->stillWaiting($q, $organization))->where('c.state', 'active')
            ->where(fn ($queue) => $this->ownQueues($queue, $organization, (int) $request->user()->id))->exists();
        abort_unless($waiting, 409, 'That call is no longer waiting.');
        $channel = DB::table('call_legs')->where('call_id', $call)->whereNull('ended_at')->pluck('leg_ref')
            ->first(fn (string $leg): bool => preg_match('/^PJSIP\/([A-Za-z0-9_-]+)-[0-9a-f]{8}$/D', $leg, $m) === 1 && ! ctype_digit($m[1]) && ! str_starts_with($m[1], 'sa-'));
        abort_if($channel === null, 409, 'That call is no longer waiting.');
        try {
            $outcome = $provider->supports('queue-hangup')
                ? $provider->perform($organization, 'queue-hangup', ['channel' => $channel])
                : ['mode' => 'simulation', 'dispatched' => false, 'provider_ref' => 'simulation'];
        } catch (\RuntimeException) {
            abort(409, 'The call server did not accept the request.');
        }
        \App\Modules\Identity\AuditTrail::record($request, 'softphone.queue.hung_up', 'organization:'.$organization, (string) $call);

        return ApiResponse::success($request, ['call_id' => $call, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched']]);
    }
}
