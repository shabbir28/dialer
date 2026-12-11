<?php

declare(strict_types=1);

namespace App\Modules\StateCallTimes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Whether a lead's state allows a call right now. A state with no active rule is not restricted. */
final class StateCallWindow
{
    /** @return array{allowed: bool, state: ?string} */
    public function check(int $organization, ?string $state, ?CarbonImmutable $at = null): array
    {
        $code = $state === null ? '' : strtoupper(trim($state));
        if ($code === '') {
            return ['allowed' => true, 'state' => null];
        }
        $rule = DB::table('state_call_times')->where('organization_id', $organization)->whereNull('archived_at')->where('active', true)
            ->whereRaw('upper(state) = ?', [$code])->first();
        if ($rule === null) {
            return ['allowed' => true, 'state' => $code];
        }
        try {
            $local = ($at ?? CarbonImmutable::now())->setTimezone($rule->zone);
        } catch (\Throwable) {
            return ['allowed' => false, 'state' => $code]; // a broken zone fails closed
        }
        $minutes = $local->hour * 60 + $local->minute;
        $open = in_array($local->dayOfWeekIso, array_map('intval', json_decode($rule->days, true) ?: []), true)
            && $minutes >= self::minutes($rule->opens) && $minutes < self::minutes($rule->closes);

        return ['allowed' => $open, 'state' => $code];
    }

    private static function minutes(string $hhmm): int
    {
        return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
    }
}
