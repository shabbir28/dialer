<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use Carbon\CarbonImmutable;

/**
 * Explains why a call on a trunk did not reach the other party, from what the call server reported for its legs: the dial
 * result, the hangup cause (Q.850), whether the far end ever said it was ringing, which side asked to hang up and how fast
 * the trunk answered. The side says where to look: the carrier, our call server, the customer, the number or the agent.
 */
final class CallFailure
{
    /** An answer this soon after the call left is the carrier's own equipment (an announcement or intercept), not a person. */
    public const EARLY_ANSWER_SECONDS = 3;

    /** Q.850 cause => [short text, the SIP response it usually comes from]. */
    private const CAUSES = [
        1 => ['Unallocated number', 404], 3 => ['No route to destination', 404], 16 => ['Normal clearing', null], 17 => ['User busy', 486],
        18 => ['No user responding', 408], 19 => ['No answer from user', 480], 20 => ['Subscriber absent', 480], 21 => ['Call rejected', 403],
        22 => ['Number changed', 410], 27 => ['Destination out of order', 502], 28 => ['Invalid number format', 484], 31 => ['Normal, unspecified', 480],
        34 => ['No circuit available', 503], 38 => ['Network out of order', 503], 41 => ['Temporary failure', 503], 42 => ['Switching equipment congestion', 503],
        44 => ['Requested channel not available', 503], 47 => ['Resource unavailable', 503], 58 => ['Bearer capability not available', 503],
        65 => ['Bearer capability not implemented', 488], 88 => ['Incompatible destination', 488], 102 => ['Recovery on timer expiry', 504],
        111 => ['Protocol error', 500], 127 => ['Interworking, unspecified', 500],
    ];

    private const NETWORK = [34, 38, 41, 42, 44, 47, 58, 102, 111, 127];

    /**
     * @param object $trunk the trunk leg (dial_status, hangup_cause, hangup_cause_text, started_at, answered_at, ended_at, ringing_at, progress_at, hangup_requested_at)
     * @param object|null $agent the agent's leg on the same call, if any
     * @return array{result: string, side: string, reason: string, cause: ?string, ringing: ?bool, seconds: int}|null null when the call connected normally
     */
    public static function explain(object $trunk, ?object $agent, string $direction, ?string $number): ?array
    {
        $start = self::time($trunk->started_at);
        $answered = self::time($trunk->answered_at);
        $end = self::time($trunk->ended_at) ?? $start;
        $seconds = $start && $end ? max(0, (int) $start->diffInSeconds($end, true)) : 0;
        $status = strtoupper((string) ($trunk->dial_status ?? ''));
        $cause = $trunk->hangup_cause === null ? null : (int) $trunk->hangup_cause;
        $tracked = $status !== '' || $cause !== null || $trunk->ringing_at !== null || $trunk->progress_at !== null || $trunk->hangup_requested_at !== null;
        $ringing = $tracked ? ($trunk->ringing_at !== null || $trunk->progress_at !== null) : null;
        $make = fn (string $result, string $side, string $reason) => ['result' => $result, 'side' => $side, 'reason' => $reason, 'cause' => self::cause($cause, $trunk->hangup_cause_text ?? null), 'ringing' => $ringing, 'seconds' => $seconds];

        if ($direction === 'inbound') {
            if ($agent !== null && $agent->answered_at !== null) {
                return null;
            }
            return $make('not answered', 'agent', 'No agent answered this incoming call; the caller hung up after '.$seconds.' s.');
        }

        // Answered: a person takes a few seconds to pick up. An answer within EARLY_ANSWER_SECONDS is the carrier's own equipment.
        if ($answered !== null) {
            $delay = $start ? (int) $start->diffInSeconds($answered, true) : null;
            if ($delay !== null && $delay <= self::EARLY_ANSWER_SECONDS && $start && $end && $answered->diffInSeconds($end, true) < 60) {
                return $make('answered by carrier', 'carrier', 'The carrier answered '.$delay.' s after the call left us, too fast for a person: an announcement or intercept on the carrier side answered, not the customer.');
            }
            return null;
        }

        $digits = preg_replace('/\D/', '', (string) $number) ?? '';
        if ($digits !== '' && (strlen($digits) < 10 || (strlen($digits) === 11 && $digits[0] !== '1'))) {
            return $make('invalid number', 'number', 'The dialed number has '.strlen($digits).' digits: it is not a complete phone number, so the carrier refused it.');
        }
        if (! $tracked) {
            return $make('not connected', 'unknown', 'This call was made before the reasons were recorded; place a new call to see why it does not connect.');
        }
        if ($status === 'CHANUNAVAIL' || $status === 'INVALIDARGS') {
            return $make('not sent', 'server', 'Our call server could not send the call to this trunk (the trunk is unavailable or its address is wrong). Check the trunk settings and that the carrier SBC is reachable from our server.');
        }
        if ($status === 'CONGESTION' || in_array($cause, self::NETWORK, true)) {
            return $make('carrier failure', 'carrier', 'The carrier refused the call with a network error (no circuit, network out of order or temporary failure). Ask the carrier to check its route.');
        }
        if ($cause === 1 || $cause === 22) {
            return $make('number not in service', 'number', 'The carrier reports that this number does not exist or has changed.');
        }
        if ($cause === 28) {
            return $make('invalid number', 'number', 'The carrier reports the number format is invalid. Check the number and the dial prefix.');
        }
        if ($cause === 3) {
            return $make('no route', 'carrier', 'The carrier has no route to this destination. Ask the carrier to open the route for this country or area code.');
        }
        if ($cause === 21) {
            return $make('rejected', 'carrier', 'The carrier rejected the call. This is often the caller ID not being allowed on the trunk, or the destination refusing it.');
        }
        if ($status === 'BUSY' || $cause === 17) {
            return $make('busy', 'customer', "The customer's line was busy.");
        }
        if ($cause === 27) {
            return $make('unreachable', 'customer', "The customer's phone is switched off or out of coverage.");
        }

        $agentFirst = $agent !== null && $agent->hangup_requested_at !== null
            && ($trunk->hangup_requested_at === null || self::time($agent->hangup_requested_at) <= self::time($trunk->hangup_requested_at));
        if ($status === 'CANCEL' || $agentFirst) {
            return $ringing
                ? $make('cancelled', 'agent', 'The agent ended the call after '.$seconds.' s while the customer\'s phone was ringing.')
                : $make('no ringing', 'carrier', 'The carrier sent no ringing for '.$seconds.' s, then the agent ended the call. The call most likely never reached the customer.');
        }
        if ($status === 'NOANSWER' || in_array($cause, [18, 19, 20, 31], true)) {
            return $ringing
                ? $make('no answer', 'customer', "The customer's phone rang for ".$seconds.' s and nobody answered.')
                : $make('no ringing', 'carrier', 'The carrier never reported ringing and the call ended after '.$seconds.' s: it did not reach the customer.');
        }
        if ($trunk->hangup_requested_at !== null) {
            return $make('ended by carrier', 'carrier', 'The carrier ended the call after '.$seconds.' s without answering.');
        }

        return $make('not connected', 'unknown', 'The call did not connect'.($cause !== null ? ' (cause '.$cause.')' : '').'.');
    }

    /** "Q.850 17 · User busy · SIP 486", from the cause and the text the call server gave with it. */
    public static function cause(?int $cause, ?string $text): ?string
    {
        if ($cause === null || $cause === 0) {
            return null;
        }
        [$name, $sip] = self::CAUSES[$cause] ?? [$text ?: 'Cause '.$cause, null];

        return 'Q.850 '.$cause.' · '.$name.($sip !== null ? ' · SIP '.$sip : '');
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse((string) $value);
    }
}
