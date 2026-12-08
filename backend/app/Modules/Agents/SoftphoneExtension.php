<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\CarrierAsset;
use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;

/** The member's active, softphone-enabled extension inside one organization. */
final class SoftphoneExtension
{
    /** The caller holds the workspace write lock for both profile updates. */
    public function switchAssignment(int $organization, User $actor, int $id, ?int $previousId, InventoryProfiles $inventory): void
    {
        $profiles = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles');
        $previous = (clone $profiles)->where('fields->assigned_user_id', $actor->id)->lockForUpdate()->first();
        if ($previous?->id === $id) {
            abort_if($this->resolve($organization, $actor->id) === null, 409);
            return;
        }
        abort_if($previous?->id !== $previousId, 409, 'Your assigned extension changed. Refresh and select it again.');
        $target = $profiles->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless(($target->fields['softphone'] ?? null) === 'Yes' && isset($target->fields['number']), 409,
            'This extension is unavailable for the softphone.');
        if ($previous !== null) {
            $fields = $previous->fields;
            unset($fields['assigned_user_id']);
            $previous->fields = $fields;
            $previous->version++;
            $previous->save();
        }
        $inventory->assignAvailableExtension($organization, $id, $actor);
    }

    public function resolve(int $organization, int $user): ?array
    {
        $endpoints = CarrierAsset::where('organization_id', $organization)
            ->where('kind', 'endpoint')->whereNull('archived_at')->select('code');
        $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->assigned_user_id', $user)->where('fields->softphone', 'Yes')
            ->where('fields->status', 'Active')->whereNotNull('fields->number')
            ->whereIn('fields->asset_code', $endpoints)->first();

        return $profile ? ['name' => $profile->name, 'number' => $profile->fields['number']] : null;
    }
}
