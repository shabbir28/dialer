<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Workspace\ConfigurationRecord;

/**
 * A Super Admin's written attestation that the people on a lead list agreed to be called (the evidence reference says where
 * that agreement is kept). It stands in for the per-person consent record of the compliance check; Do Not Call, suppression,
 * revocation and calling hours still apply to every number.
 */
final class ListConsent
{
    public const KIND = 'list-consent';

    public static function record(int $organization, int $list): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', self::KIND)->where('name', (string) $list)->first();
    }

    public static function attested(int $organization, int $list): bool
    {
        return (self::record($organization, $list)?->fields['attested'] ?? false) === true;
    }

    /** @return array{attested: bool, evidence: ?string, attested_at: ?string} */
    public static function summary(?ConfigurationRecord $record): array
    {
        $fields = $record?->fields ?? [];
        $on = ($fields['attested'] ?? false) === true;

        return ['attested' => $on, 'evidence' => $on ? ($fields['evidence'] ?? null) : null, 'attested_at' => $on ? ($fields['attested_at'] ?? null) : null];
    }
}
