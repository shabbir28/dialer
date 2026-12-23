<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\CallControl\PhoneNumber;
use Illuminate\Support\Facades\DB;

/** The internal DNC list (VICIdial's SYSTEM_INTERNAL): a number on it is never dialed. Numbers are kept as digits, ten digit numbers with the leading 1. */
final class DncNumbers
{
    /** A usable phone number as digits, or null. */
    public static function normalize(string $value): ?string
    {
        $digits = PhoneNumber::digits(trim($value));

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1 ? $digits : null;
    }

    /** @return array<string, true> every DNC number of the organization, keyed by digits */
    public static function all(int $organization): array
    {
        return array_fill_keys(DB::table('dnc_numbers')->where('organization_id', $organization)->whereNull('campaign_id')->pluck('phone')->all(), true);
    }

    /**
     * The campaign DNC lists a campaign uses: its own when Use Campaign DNC List is Y, plus the list of the campaign named in Other Campaign DNC
     * (by its code).
     *
     * @param array<string, string> $settings the campaign's VICIdial settings
     * @return array<string, true>
     */
    public static function forCampaign(int $organization, int $campaign, array $settings): array
    {
        $ids = [];
        if (in_array(($settings['use_campaign_dnc'] ?? 'N'), ['Y', 'AREACODE'], true)) {
            $ids[] = $campaign;
        }
        $other = trim((string) ($settings['use_other_campaign_dnc'] ?? ''));
        if ($other !== '') {
            $ids = [...$ids, ...DB::table('campaigns')->where('organization_id', $organization)->where('code', $other)->pluck('id')->map(fn ($id): int => (int) $id)->all()];
        }

        return $ids === [] ? [] : array_fill_keys(DB::table('dnc_numbers')->where('organization_id', $organization)->whereIn('campaign_id', $ids)->pluck('phone')->all(), true);
    }

    /** @return array<string, true> the phone numbers on the organization's blacklist (entries kept as digits), keyed by digits */
    public static function blacklisted(int $organization): array
    {
        return array_fill_keys(DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'blacklist')->whereNull('deleted_at')
            ->whereRaw("fields->>'subject_ref' ~ '^[0-9]{7,15}$'")->selectRaw("fields->>'subject_ref' AS phone")->pluck('phone')->all(), true);
    }

    /** True when the number is on the internal DNC list or the blacklist. */
    public static function contains(int $organization, string $number): bool
    {
        $digits = self::normalize($number);

        return $digits !== null && (DB::table('dnc_numbers')->where('organization_id', $organization)->where('phone', $digits)->exists()
            || isset(self::blacklisted($organization)[$digits]));
    }
}
