<?php

declare(strict_types=1);

namespace App\Modules\CallTimes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * VICIdial's call time check. A call time names the hours calling is allowed (HHMM, 2400 is midnight) as a default window with a
 * window per weekday (a weekday left at 0 and 0 uses the default). Its State Call Time rules replace the window for leads of
 * that state, and an active holiday on the lead's local date replaces it again. Judged in the lead's local time.
 */
final class CallTimeSchedule
{
    public const DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /** Main time zone of each US state or territory (a state with two zones takes the larger one). */
    private const ZONES = [
        'AL' => 'America/Chicago', 'AK' => 'America/Anchorage', 'AZ' => 'America/Phoenix', 'AR' => 'America/Chicago', 'CA' => 'America/Los_Angeles', 'CO' => 'America/Denver',
        'CT' => 'America/New_York', 'DE' => 'America/New_York', 'DC' => 'America/New_York', 'FL' => 'America/New_York', 'GA' => 'America/New_York', 'HI' => 'Pacific/Honolulu',
        'ID' => 'America/Boise', 'IL' => 'America/Chicago', 'IN' => 'America/Indiana/Indianapolis', 'IA' => 'America/Chicago', 'KS' => 'America/Chicago', 'KY' => 'America/New_York',
        'LA' => 'America/Chicago', 'ME' => 'America/New_York', 'MD' => 'America/New_York', 'MA' => 'America/New_York', 'MI' => 'America/Detroit', 'MN' => 'America/Chicago',
        'MS' => 'America/Chicago', 'MO' => 'America/Chicago', 'MT' => 'America/Denver', 'NE' => 'America/Chicago', 'NV' => 'America/Los_Angeles', 'NH' => 'America/New_York',
        'NJ' => 'America/New_York', 'NM' => 'America/Denver', 'NY' => 'America/New_York', 'NC' => 'America/New_York', 'ND' => 'America/Chicago', 'OH' => 'America/New_York',
        'OK' => 'America/Chicago', 'OR' => 'America/Los_Angeles', 'PA' => 'America/New_York', 'RI' => 'America/New_York', 'SC' => 'America/New_York', 'SD' => 'America/Chicago',
        'TN' => 'America/Chicago', 'TX' => 'America/Chicago', 'UT' => 'America/Denver', 'VT' => 'America/New_York', 'VA' => 'America/New_York', 'WA' => 'America/Los_Angeles',
        'WV' => 'America/New_York', 'WI' => 'America/Chicago', 'WY' => 'America/Denver', 'PR' => 'America/Puerto_Rico', 'VI' => 'America/Puerto_Rico', 'GU' => 'Pacific/Guam',
    ];

    /** @var array<string, array<string, object>> */
    private array $times = [];
    /** @var array<int, array<string, object>> */
    private array $holidays = [];

    public static function zone(?string $state, string $fallback): string
    {
        return self::ZONES[strtoupper(trim((string) $state))] ?? $fallback;
    }

    /** Whether calling is allowed now for a lead of this state. A call time that does not exist (or NONE) never restricts. */
    public function open(int $organization, ?string $code, ?string $state, CarbonImmutable $utcNow, string $fallbackZone): bool
    {
        $code = trim((string) $code);
        if ($code === '' || strtoupper($code) === 'NONE') {
            return true;
        }
        $time = $this->load($organization)['call'][$code] ?? null;
        if ($time === null) {
            return true;
        }
        $local = $utcNow->setTimezone(self::zone($state, $fallbackZone));
        $chosen = $time;
        $state = strtoupper(trim((string) $state));
        if ($state !== '') {
            foreach (json_decode((string) $time->state_rules, true) ?: [] as $rule) {
                $candidate = $this->load($organization)['state'][$rule] ?? null;
                if ($candidate !== null && $candidate->state === $state) {
                    $chosen = $candidate;
                    break;
                }
            }
        }
        [$start, $stop] = $this->window($chosen, $local);
        foreach (json_decode((string) $chosen->holiday_rules, true) ?: [] as $rule) {
            $holiday = $this->holidays($organization)[$rule] ?? null;
            if ($holiday !== null && $holiday->status === 'ACTIVE' && $holiday->holiday_date === $local->format('Y-m-d')) {
                [$start, $stop] = [(int) $holiday->start_time, (int) $holiday->stop_time];
            }
        }
        $now = (int) $local->format('Hi');

        return $start < $stop && $now >= $start && $now < $stop;
    }

    /** @return array{0: int, 1: int} */
    public function window(object $time, CarbonImmutable $local): array
    {
        $day = (json_decode((string) $time->days, true) ?: [])[self::DAYS[(int) $local->format('w')]] ?? [];
        $start = (int) ($day['start'] ?? 0);
        $stop = (int) ($day['stop'] ?? 0);

        return $start === 0 && $stop === 0 ? [(int) $time->default_start, (int) $time->default_stop] : [$start, $stop];
    }

    /** @return array{call: array<string, object>, state: array<string, object>} */
    private function load(int $organization): array
    {
        if (! isset($this->times[$organization])) {
            $rows = DB::table('call_times')->where('organization_id', $organization)->get();
            $this->times[$organization] = ['call' => $rows->where('kind', 'call')->keyBy('code')->all(), 'state' => $rows->where('kind', 'state')->keyBy('code')->all()];
        }

        return $this->times[$organization];
    }

    /** @return array<string, object> */
    private function holidays(int $organization): array
    {
        return $this->holidays[$organization] ??= DB::table('call_time_holidays')->where('organization_id', $organization)->get()->keyBy('code')->all();
    }

    /** The zone of the workspace, for leads without a state. */
    public static function organizationZone(int $organization): string
    {
        $zone = DB::table('organization_settings_versions')->where('organization_id', $organization)->orderByDesc('version')->value('timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'UTC';
    }
}
