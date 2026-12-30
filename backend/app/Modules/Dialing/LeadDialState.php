<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use Illuminate\Support\Facades\DB;

/**
 * Every lead's dial state, as VICIdial keeps it on its list: a status (NEW until it is called, then NA, B, AA, INCALL, DROP or the
 * agent's disposition code), how often it was called and when it was last called. The auto dialer's VICIdial rules work from it.
 */
final class LeadDialState
{
    /** The last ten digits of a lead's phone number, as the phone index (lead_records_phone10_index) stores them. */
    public const PHONE_SQL = "right(regexp_replace(coalesce(attributes->>'phone_number', ''), '[^0-9]', '', 'g'), 10)";

    /** A call was placed to the lead. */
    public static function placed(int $lead): void
    {
        DB::table('lead_records')->where('id', $lead)->update(['called_count' => DB::raw('called_count + 1'), 'last_called_at' => now()]);
    }

    /**
     * The leads now have this status (an agent's disposition code, NA, B, AA, INCALL, DROP...). With $from, only a lead that still
     * has one of those statuses changes: a later result is never overwritten by an earlier one.
     *
     * @param list<int> $leads
     * @param list<string>|null $from
     */
    public static function set(array $leads, string $status, ?array $from = null): void
    {
        $status = self::code($status);
        $leads = array_values(array_unique(array_filter($leads)));
        if ($status === '' || $leads === []) {
            return;
        }
        DB::table('lead_records')->whereIn('id', $leads)->when($from !== null, fn ($q) => $q->whereIn('dial_status', $from))->update(['dial_status' => $status]);
    }

    /** A status as stored: capitals, letters, digits and _ only, at most 32 characters. */
    public static function code(?string $status): string
    {
        return substr(preg_replace('/[^A-Z0-9_]/', '', strtoupper(trim((string) $status))) ?? '', 0, 32);
    }

    /** The lead the auto dialer called at this number most recently (within $minutes), with one of these outcomes. */
    public static function autoDialed(int $organization, string $number, array $outcomes, int $minutes = 240): ?int
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }
        $lead = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('outcome', $outcomes)
            ->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->where('created_at', '>', now()->subMinutes($minutes))
            ->orderByDesc('id')->value('lead_record_id');

        return $lead === null ? null : (int) $lead;
    }

    /** @return list<int> the workspace's leads with this phone number (last ten digits) */
    public static function byPhone(int $organization, string $number): array
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';
        if (strlen($digits) < 7) {
            return [];
        }

        return DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')
            ->whereRaw(self::PHONE_SQL.' = ?', [substr($digits, -10)])->limit(50)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
