<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Workspace\ConfigurationRecord;

/** The disposition the system gives a call that an answering machine picked up: the campaign's "machine" disposition, else "Answering machine". */
final class MachineDisposition
{
    public const FALLBACK = 'Answering machine';

    public static function label(int $organization, ?int $campaign): string
    {
        return self::best($organization, $campaign)?->name ?? self::FALLBACK;
    }

    /** The lead status a machine gives the lead: the machine disposition's code, else VICIdial's AA (Answering Machine Auto). */
    public static function code(int $organization, ?int $campaign): string
    {
        return LeadDialState::code((string) (self::best($organization, $campaign)?->fields['code'] ?? '')) ?: 'AA';
    }

    private static function best(int $organization, ?int $campaign): ?ConfigurationRecord
    {
        $served = $campaign === null ? [] : array_values(array_filter([$campaign, CampaignDialerSettings::root($organization, $campaign)]));
        $rows = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'disposition-codes')->where('fields->machine', 'Yes')->orderBy('id')->get();
        $best = null;
        $bestPosition = PHP_INT_MAX;
        foreach ($rows as $row) {
            $ids = array_map('intval', array_filter([$row->fields['campaign_id'] ?? null, ...($row->fields['campaign_ids'] ?? [])]));
            // A disposition with no campaign serves every campaign; otherwise it must name the call's campaign (or its whole campaign).
            if ($ids !== [] && array_intersect($ids, $served) === []) {
                continue;
            }
            $position = (int) ($row->fields['position'] ?? 999);
            if ($position < $bestPosition) {
                $best = $row;
                $bestPosition = $position;
            }
        }

        return $best;
    }
}
