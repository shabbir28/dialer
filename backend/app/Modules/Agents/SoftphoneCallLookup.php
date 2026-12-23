<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Finds the signed-in member's current call among the calls the call server has reported. */
final class SoftphoneCallLookup
{
    /** Recent calls only: older legs are leftovers that were never reported as finished. */
    private const WINDOW_MINUTES = 15;

    /** The latest call that has a leg on this browser endpoint, with the name of that agent leg. */
    public function mine(int $organization, string $endpoint, ?string $since = null): ?object
    {
        return DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')
            ->where('c.organization_id', $organization)->where('c.last_event_at', '>', now()->subMinutes(self::WINDOW_MINUTES))
            ->when($since !== null, fn ($query) => $query->where('c.started_at', '>=', Carbon::parse($since)))
            ->where('l.leg_ref', 'like', 'PJSIP/'.$endpoint.'-%')->orderByDesc('c.id')
            ->first(['c.id', 'c.state', 'c.direction', 'c.customer_number', 'l.ended_at as leg_ended', 'l.leg_ref as agent_channel']);
    }

    /** The call, only while it is active and the member's leg has not ended. */
    public function active(int $organization, string $endpoint): ?object
    {
        $call = $this->mine($organization, $endpoint);

        return $call !== null && $call->state === 'active' && $call->leg_ended === null ? $call : null;
    }

    /**
     * The carrier-side channel of a call: the customer. An outbound call's customer is the answered carrier leg. On an inbound call the
     * carrier leg is the customer from the moment the call arrives, even when the trunk never reports it as answered, so an open one counts.
     */
    public function customerChannel(int $call): ?string
    {
        $carrier = fn (string $leg): bool => preg_match('/^PJSIP\/([A-Za-z0-9_-]+)-[0-9a-f]{8}$/D', $leg, $m) === 1 && ! ctype_digit($m[1]) && ! str_starts_with($m[1], 'sa-');
        $answered = DB::table('call_legs')->where('call_id', $call)->whereNull('ended_at')->whereNotNull('answered_at')->pluck('leg_ref')->first($carrier);
        if ($answered !== null || ! DB::table('call_records')->where('id', $call)->where('direction', 'inbound')->exists()) {
            return $answered;
        }

        return DB::table('call_legs')->where('call_id', $call)->whereNull('ended_at')->orderBy('started_at')->pluck('leg_ref')->first($carrier);
    }
}
