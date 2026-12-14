<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\CallTimes\CallTimeSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The Shifts of the Admin screens (start HHMM, length HH:MM, weekdays 0=Sunday..6=Saturday) in the workspace's time zone. A user group that
 * has shifts chosen and Shift Enforcement on lets its agents use the softphone only while one of those shifts is running.
 */
final class ShiftSchedule
{
    /** @param list<string> $codes the group's shifts; none means the group is not tied to a shift */
    public static function open(int $organization, array $codes, ?CarbonImmutable $now = null): bool
    {
        if ($codes === []) {
            return true;
        }
        $local = ($now ?? CarbonImmutable::now())->setTimezone(CallTimeSchedule::organizationZone($organization));
        $rows = DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'shift')->whereIn('code', $codes)->pluck('settings');
        foreach ($rows as $json) {
            $shift = json_decode((string) $json, true) ?: [];
            foreach ([0, 1] as $daysAgo) {   // a shift that started yesterday can still be running after midnight
                if (self::runs($shift, $local->subDays($daysAgo)->dayOfWeek, $local->subDays($daysAgo)->startOfDay(), $local)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, string> $shift */
    private static function runs(array $shift, int $weekday, CarbonImmutable $day, CarbonImmutable $now): bool
    {
        $days = preg_split('/\s+/', trim((string) ($shift['shift_weekdays'] ?? '0 1 2 3 4 5 6'))) ?: [];
        if (! in_array((string) $weekday, $days, true)) {
            return false;
        }
        $start = str_pad(preg_replace('/\D/', '', (string) ($shift['shift_start_time'] ?? '0000')) ?? '', 4, '0', STR_PAD_LEFT);
        $length = explode(':', (string) ($shift['shift_length'] ?? '24:00')) + [1 => '0'];
        $minutes = max(0, (int) $length[0]) * 60 + max(0, (int) $length[1]);
        $from = $day->setTime((int) substr($start, 0, 2), (int) substr($start, 2, 2));

        return $now >= $from && $now < $from->addMinutes($minutes);
    }
}
