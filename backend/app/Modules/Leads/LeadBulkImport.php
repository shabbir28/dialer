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
    public const MAX_FIELDS = 12;
    private const RESERVED = ['subject_ref', 'organization_id', 'provenance', 'list_id'];

    /** @param list<array<string, mixed>> $rows */
    public function run(LeadList $list, array $rows, bool $apply, bool $duplicates, string $provenance): array
    {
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
            $digits = self::normalise((string) ($row['phone_number'] ?? ''));
            if ($digits === null) {
                $invalid[] = ['row' => $index + 1, 'reason' => 'invalid_phone'];
                continue;
            }
            $attributes = ['phone_number' => $digits];
            foreach ($row as $key => $value) {
                $value = trim((string) $value);
                if ($key !== 'phone_number' && $value !== '') {
                    $attributes[$key] = mb_substr($value, 0, 120);
                }
            }
            if (!$duplicates && isset($candidates[$digits])) {
                $repeats++;
                continue;
            }
            $ref = $duplicates ? 'sub_'.substr(hash('sha256', $organization.':'.$digits.':'.$list->id.':'.$seen), 0, 24)
                : 'sub_'.substr(hash('sha256', $organization.':'.$digits), 0, 24);
            $candidates[$duplicates ? $ref : $digits] = ['ref' => $ref, 'row' => $index + 1, 'attributes' => $attributes];
            $seen++;
        }

        $refs = array_column($candidates, 'ref');
        $suppressed = $this->suppressed($organization, $refs);
        $existing = [];
        foreach (array_chunk($refs, 1000) as $chunk) {
            $query = DB::table('lead_records')->where('organization_id', $organization)->whereIn('subject_ref', $chunk);
            if ($duplicates) {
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
