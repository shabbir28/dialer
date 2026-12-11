<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lead recycle. The softphone's outbound call records are the attempt log: how many times a number was called, how the
 * last call ended and when. A rule for that last result makes the lead wait for the delay and stop after the maximum
 * number of attempts. A result with no rule is not restricted.
 */
final class LeadRecycle
{
    public const STATUSES = ['completed', 'missed', 'declined', 'cancelled', 'busy', 'no_answer',
        'information_provided', 'callback_requested', 'not_interested', 'wrong_number', 'voicemail_left'];

    /** @param string $number digits, 10 or 11 (with leading 1) */
    public function allows(int $organization, string $number, ?CarbonImmutable $now = null): bool
    {
        $national = strlen($number) === 11 && $number[0] === '1' ? substr($number, 1) : $number;
        $calls = DB::table('softphone_calls')->where('organization_id', $organization)->where('direction', 'outbound')
            ->whereRaw("regexp_replace(number, '[^0-9]', '', 'g') in (?, ?)", [$national, '1'.$national])
            ->orderByDesc('started_at')->get(['outcome', 'disposition', 'started_at']);
        if ($calls->isEmpty()) {
            return true;
        }
        $last = $calls->first();
        $rule = DB::table('lead_recycle_rules')->where('organization_id', $organization)->whereNull('archived_at')->where('active', true)
            ->where('status', $last->disposition ?? $last->outcome)->first();
        if ($rule === null) {
            return true;
        }
        if ($calls->count() >= $rule->max_attempts) {
            return false;
        }

        return CarbonImmutable::parse($last->started_at)->addMinutes($rule->delay_minutes)->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }
}
