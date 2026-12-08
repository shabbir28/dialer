<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class SoftphoneDispositions
{
    public static function available(int $organization, bool $allowCallbacks): Builder
    {
        $query = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'disposition-codes')
            ->whereNull('fields->campaign_id'); // Standalone calls have no campaign.
        if (! $allowCallbacks) {
            $query->where('fields->category', '!=', 'Callback')
                ->whereRaw("coalesce(fields->>'callback', 'No') <> 'Yes'");
        }
        return $query;
    }

    public static function snapshot(int $organization, bool $allowCallbacks, int $id): array
    {
        $record = self::available($organization, $allowCallbacks)->sharedLock()->find($id);
        if ($record === null) {
            throw ValidationException::withMessages(['disposition_id' => ['This disposition is no longer available for this call. Choose again.']]);
        }
        return ['id' => $record->id, 'code' => $record->fields['code'], 'label' => $record->name];
    }
}
