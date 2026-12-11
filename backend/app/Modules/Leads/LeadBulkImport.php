<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Compliance\ContactEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads many phone numbers (with optional details such as name or email) into a list in one request. Numbers are
 * normalised to digits, repeats inside the batch are dropped, and unless duplicates are asked for, so are numbers the
 * workspace already holds in any list. Suppressed numbers are never loaded. The reference of a lead is derived from
 * its number, so the same number always maps to the same lead.
 */
final class LeadBulkImport
{
    public const MAX_ROWS = 2000;
    public const MAX_FIELDS = 30;
    private const STATES = ['ALABAMA' => 'AL', 'ALASKA' => 'AK', 'ARIZONA' => 'AZ', 'ARKANSAS' => 'AR', 'CALIFORNIA' => 'CA', 'COLORADO' => 'CO', 'CONNECTICUT' => 'CT', 'DELAWARE' => 'DE', 'DISTRICT OF COLUMBIA' => 'DC', 'FLORIDA' => 'FL', 'GEORGIA' => 'GA', 'HAWAII' => 'HI', 'IDAHO' => 'ID', 'ILLINOIS' => 'IL', 'INDIANA' => 'IN', 'IOWA' => 'IA', 'KANSAS' => 'KS', 'KENTUCKY' => 'KY', 'LOUISIANA' => 'LA', 'MAINE' => 'ME', 'MARYLAND' => 'MD', 'MASSACHUSETTS' => 'MA', 'MICHIGAN' => 'MI', 'MINNESOTA' => 'MN', 'MISSISSIPPI' => 'MS', 'MISSOURI' => 'MO', 'MONTANA' => 'MT', 'NEBRASKA' => 'NE', 'NEVADA' => 'NV', 'NEW HAMPSHIRE' => 'NH', 'NEW JERSEY' => 'NJ', 'NEW MEXICO' => 'NM', 'NEW YORK' => 'NY', 'NORTH CAROLINA' => 'NC', 'NORTH DAKOTA' => 'ND', 'OHIO' => 'OH', 'OKLAHOMA' => 'OK', 'OREGON' => 'OR', 'PENNSYLVANIA' => 'PA', 'RHODE ISLAND' => 'RI', 'SOUTH CAROLINA' => 'SC', 'SOUTH DAKOTA' => 'SD', 'TENNESSEE' => 'TN', 'TEXAS' => 'TX', 'UTAH' => 'UT', 'VERMONT' => 'VT', 'VIRGINIA' => 'VA', 'WASHINGTON' => 'WA', 'WEST VIRGINIA' => 'WV', 'WISCONSIN' => 'WI', 'WYOMING' => 'WY'];
    private const RESERVED = ['subject_ref', 'organization_id', 'provenance', 'list_id'];

    /**
     * The Lead Loader options of VICIdial: dupcheck none|list|system (whether a number already loaded is skipped: never, in this list, in any list),
     * phone_code (the country code put in front of a local number), phone_length (the local number's length), usacan_check (a valid North American
     * area code) and state_conversion (full state names become abbreviations).
     *
     * @param list<array<string, mixed>> $rows
     * @param array{dupcheck?: string, phone_code?: ?string, phone_length?: ?int, usacan_check?: string, state_conversion?: bool} $options
     */
    public function run(LeadList $list, array $rows, bool $apply, bool $duplicates, string $provenance, array $options = []): array
    {
        $perList = ($options['dupcheck'] ?? null) === 'list';
        if (($options['dupcheck'] ?? null) === 'none') {
            $duplicates = true;
        } elseif (($options['dupcheck'] ?? null) === 'system') {
            $duplicates = false;
        }
        $declared = $list->fields;
        $keys = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                if ($key !== 'phone_number' && (!is_string($key) || preg_match('/\A[a-z][a-z0-9_]{0,30}\z/', $key) !== 1 || in_array($key, self::RESERVED, true))) {
                    throw ValidationException::withMessages(['rows' => ['Column names use lowercase letters, digits and underscores.']]);
                }
                if ($key !== 'phone_number') {
                    $keys[$key] = true;
                }
            }
        }
        $fields = array_values(array_unique([...$declared, 'phone_number', ...array_keys($keys)]));
        if (count($fields) > self::MAX_FIELDS) {
            throw ValidationException::withMessages(['rows' => ['A list holds at most '.self::MAX_FIELDS.' fields. Map fewer columns.']]);
        }

        $organization = $list->organization_id;
        $candidates = [];
        $invalid = [];
        $seen = 0;
        $repeats = 0;
        foreach ($rows as $index => $row) {
            $digits = self::localised((string) ($row['phone_number'] ?? ''), $row['phone_code'] ?? ($options['phone_code'] ?? null), $options['phone_length'] ?? null);
            if ($digits === null) {
                $invalid[] = ['row' => $index + 1, 'reason' => 'invalid_phone'];
                continue;
            }
            if (($options['usacan_check'] ?? 'none') === 'areacode' && ! self::northAmericanAreaCode($digits)) {
                $invalid[] = ['row' => $index + 1, 'reason' => 'invalid_area_code'];
                continue;
            }
            $attributes = ['phone_number' => $digits];
            foreach ($row as $key => $value) {
                $value = trim((string) $value);
                if ($key === 'state' && ($options['state_conversion'] ?? false)) {
                    $value = self::STATES[strtoupper($value)] ?? $value;
                }
                if ($key !== 'phone_number' && $value !== '') {
                    $attributes[$key] = mb_substr($value, 0, 120);
                }
            }
            if (!$duplicates && isset($candidates[$digits])) {
                $repeats++;
                continue;
            }
            $ref = $perList ? 'sub_'.substr(hash('sha256', $organization.':'.$digits.':'.$list->id), 0, 24)
                : ($duplicates ? 'sub_'.substr(hash('sha256', $organization.':'.$digits.':'.$list->id.':'.$seen), 0, 24)
                : 'sub_'.substr(hash('sha256', $organization.':'.$digits), 0, 24));
            $candidates[$duplicates && ! $perList ? $ref : $digits] = ['ref' => $ref, 'row' => $index + 1, 'attributes' => $attributes];
            $seen++;
        }

        $refs = array_column($candidates, 'ref');
        $suppressed = $this->suppressed($organization, $refs);
        $existing = [];
        foreach (array_chunk($refs, 1000) as $chunk) {
            $query = DB::table('lead_records')->where('organization_id', $organization)->whereIn('subject_ref', $chunk);
            if ($duplicates || $perList) {
                $query->where('list_id', $list->id);
            }
            foreach ($query->pluck('subject_ref') as $ref) {
                $existing[$ref] = true;
            }
        }

        $accepted = 0;
        $skipped = $repeats;
        $insert = [];
        foreach ($candidates as $candidate) {
            if (isset($suppressed[$candidate['ref']])) {
                $invalid[] = ['row' => $candidate['row'], 'reason' => 'suppressed'];
                continue;
            }
            if (isset($existing[$candidate['ref']])) {
                $skipped++;
                continue;
            }
            $accepted++;
            $insert[] = ['organization_id' => $organization, 'list_id' => $list->id, 'subject_ref' => $candidate['ref'],
                'attributes' => json_encode((object) $candidate['attributes'], JSON_THROW_ON_ERROR), 'provenance' => $provenance];
        }

        if ($apply) {
            DB::transaction(function () use ($list, $fields, $declared, $insert): void {
                if ($fields !== $declared) {
                    $list->fields = $fields;
                    $list->save();
                }
                foreach (array_chunk($insert, 500) as $chunk) {
                    DB::table('lead_records')->insert($chunk);
                }
            });
        }

        return ['accepted' => $accepted, 'duplicates' => $skipped, 'quarantined' => array_slice($invalid, 0, 100),
            'quarantined_total' => count($invalid), 'applied' => $apply, 'fields' => $fields];
    }

    /** A local number made into the stored form: the phone code in front, the length checked when one is required. Without options, as normalise(). */
    public static function localised(string $raw, mixed $code, ?int $length): ?string
    {
        if ($length === null && ($code === null || $code === '')) {
            return self::normalise($raw);
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $code = preg_replace('/\D+/', '', (string) ($code ?: '1')) ?: '1';
        if ($length !== null) {
            if (strlen($digits) === $length + strlen($code) && str_starts_with($digits, $code)) {
                $digits = substr($digits, strlen($code));
            }
            if (strlen($digits) !== $length) {
                return null;
            }
            $digits = $code.$digits;
        } elseif (! str_starts_with($digits, $code) || strlen($digits) <= strlen($code) + 6) {
            $digits = $code.$digits;
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /** A North American number whose area code is a real one: 2-9, then 0-8, then anything, and not an N11 service code. */
    public static function northAmericanAreaCode(string $digits): bool
    {
        if (! str_starts_with($digits, '1') || strlen($digits) !== 11) {
            return true;   // the check only judges North American numbers
        }
        $area = substr($digits, 1, 3);

        return preg_match('/^[2-9][0-8][0-9]$/D', $area) === 1 && substr($area, 1) !== '11';
    }

    /** Digits only; a ten digit number is taken as North American. Null when it cannot be a phone number. */
    public static function normalise(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 10) {
            $digits = '1'.$digits;
        }

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? $digits : null;
    }

    /** @param list<string> $refs @return array<string, true> */
    private function suppressed(int $organization, array $refs): array
    {
        $found = [];
        foreach (array_chunk($refs, 1000) as $chunk) {
            foreach (ContactEligibility::activeSuppressions($organization)->whereIn('subject_ref', $chunk)->pluck('subject_ref') as $ref) {
                $found[$ref] = true;
            }
            foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'blacklist')
                ->whereNull('deleted_at')->whereIn(DB::raw("fields->>'subject_ref'"), $chunk)->pluck(DB::raw("fields->>'subject_ref'")) as $ref) {
                $found[$ref] = true;
            }
        }

        return $found;
    }
}
