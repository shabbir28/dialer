<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\CarrierAsset;
use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Resolve and select a phone line only inside an authorized workspace. */
final class SoftphoneExtension
{
    /** The caller holds the workspace write lock for both profile updates. */
    public function switchAssignment(int $organization, User $actor, int $id, ?int $previousId, InventoryProfiles $inventory): void
    {
        $profiles = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles');
        $previous = (clone $profiles)->where('fields->assigned_user_id', $actor->id)->lockForUpdate()->first();
        if ($previous?->id === $id) {
            abort_if($this->resolve($organization, $actor) === null, 409);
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

    public function activeProfiles(int $organization): Builder
    {
        $endpoints = CarrierAsset::where('organization_id', $organization)
            ->where('kind', 'endpoint')->whereNull('archived_at')->select('code');
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->status', 'Active')->whereNotNull('fields->number')
            ->where('fields->number', '<>', '')->whereIn('fields->asset_code', $endpoints);
    }

    public function resolve(int $organization, User $actor): ?ConfigurationRecord
    {
        $query = $this->activeProfiles($organization);
        if ($actor->isSuperAdmin()) {
            $selected = DB::table('organization_memberships')->where('organization_id', $organization)
                ->where('user_id', $actor->id)->value('softphone_profile_id');
            if ($selected !== null) {
                return $query->find($selected);
            }
        } else {
            $query->where('fields->softphone', 'Yes');
        }
        return $query->where('fields->assigned_user_id', $actor->id)->first();
    }

    public function selectWorkspaceLine(int $organization, User $actor, int $id, ?int $previousId): void
    {
        abort_unless($actor->isSuperAdmin(), 403);
        $this->activeProfiles($organization)->findOrFail($id);
        $current = $this->resolve($organization, $actor)?->id;
        abort_if($current !== $id && $current !== $previousId, 409, 'The selected line has changed. Refresh before switching.');
        DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)
            ->update(['softphone_profile_id' => $id]);
    }

    public static function summary(ConfigurationRecord $line): array
    {
        return ['id' => $line->id, 'name' => $line->name, 'number' => $line->fields['number']];
    }

    public static function browserEndpoint(ConfigurationRecord $line, User $actor): string
    {
        $number = $line->fields['number'];
        if ($actor->isSuperAdmin() && (int) ($line->fields['assigned_user_id'] ?? 0) !== $actor->id) {
            // The agent's existing numeric PJSIP endpoint allows only one registered contact.
            return "sa-{$line->organization_id}-{$actor->id}-{$number}";
        }
        return $number;
    }

    /** The DID shown to the customer on this member's calls, when the extension has one (digits only). */
    public function callerId(int $organization, string $number): string
    {
        $value = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->number', $number)->first()?->fields['caller_id'] ?? '';

        return preg_replace('/\D/', '', (string) $value) ?? '';
    }

    /**
     * Every active softphone extension of the organization, for choosing who to transfer a call to.
     *
     * @return list<array{number: string, name: string}>
     */
    public function directory(int $organization): array
    {
        $endpoints = CarrierAsset::where('organization_id', $organization)->where('kind', 'endpoint')->whereNull('archived_at')->select('code');

        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->status', 'Active')->whereNotNull('fields->number')->whereIn('fields->asset_code', $endpoints)
            ->orderBy('name')->limit(500)->get()
            ->map(fn (ConfigurationRecord $row): array => ['number' => (string) $row->fields['number'], 'name' => (string) $row->name])->all();
    }
}
