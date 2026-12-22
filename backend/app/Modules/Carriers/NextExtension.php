<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Workspace\ConfigurationRecord;

/** The next extension number an organization can give to a new user: one above the highest in its inventory, from 1001. */
final class NextExtension
{
    public const FIRST = 1001;

    public function number(int $organization): string
    {
        $highest = self::FIRST - 1;
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get(['fields']) as $row) {
            $number = (string) ($row->fields['number'] ?? '');
            if (preg_match('/\A[0-9]{3,8}\z/', $number) === 1) {
                $highest = max($highest, (int) $number);
            }
        }
        foreach (CarrierAsset::where('organization_id', $organization)->where('kind', 'endpoint')->pluck('code') as $code) {
            if (preg_match('/\A(?:EXT-?)?([0-9]{3,8})\z/', (string) $code, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        return (string) ($highest + 1);
    }
}
