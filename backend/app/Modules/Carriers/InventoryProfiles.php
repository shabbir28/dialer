<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Identity\User;
use App\Modules\RoutingPolicy\TelephonyPlan;
use App\Modules\Workspace\ConfigurationRecord;
use App\Modules\Workspace\ConfigurationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class InventoryProfiles
{
    /** Called while the inventory controller holds the organization's write lock. */
    public function save(User $actor, CarrierAsset $asset, array $values, int $expectedVersion): void
    {
        $kind = match ($asset->kind) {
            'carrier' => 'sip-profiles',
            'endpoint' => 'extension-profiles',
            default => throw ValidationException::withMessages(['profile'=>['Choose a trunk or extension for this profile.']]),
        };
        $definition = File::json(resource_path('configuration-catalog.json'))[$kind]['fields'];
        $fields = array_values(array_filter($definition,static fn ($field) => $field['key'] !== 'asset_code'));
        Validator::make(['profile'=>$values],ConfigurationRequest::fieldRules($fields,'profile'))->validate();
        $organization = $asset->organization_id;
        $profile = ConfigurationRecord::where('organization_id',$organization)->where('kind',$kind)
            ->where('fields->asset_code',$asset->code)->lockForUpdate()->first();
        abort_unless(($profile?->version ?? 0) === $expectedVersion,409);
        $values['asset_code'] = $asset->code;
        if ($kind === 'extension-profiles') {
            if (($values['assigned_user_id'] ?? null) !== ($profile?->fields['assigned_user_id'] ?? null)) {
                abort_unless($actor->hasPermission('organizations.read',$organization),403);
            }
            self::validateExtension($organization,$values,$profile?->id);
        } else {
            TelephonyPlan::validateProfile($organization,$kind,$values,$profile?->id);
        }

        $profile ??= new ConfigurationRecord();
        $profile->organization_id = $organization;
        $profile->kind = $kind;
        $profile->name = $asset->name;
        $profile->fields = $values;
        $profile->version = $expectedVersion + 1;
        $profile->save();
    }

    /** Assign under the caller's organization write lock and user creation transaction. */
    public function assignAvailableExtension(int $organization, int $id, User $user): void
    {
        $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->whereKey($id)->lockForUpdate()->first();
        $fields = $profile?->fields ?? [];
        $error = ['extension_id' => ['Choose an active, unassigned extension in this workspace.']];
        if (($fields['status'] ?? null) !== 'Active' || isset($fields['assigned_user_id'])) {
            throw ValidationException::withMessages($error);
        }

        $fields['assigned_user_id'] = $user->id;
        try {
            self::validateExtension($organization, $fields, $profile->id);
        } catch (ValidationException) {
            throw ValidationException::withMessages($error);
        }
        $profile->fields = $fields;
        $profile->version++;
        $profile->save();
    }

    public static function validateExtension(int $organization, array $fields, ?int $record): void
    {
        $code = $fields['asset_code'];
        $valid = CarrierAsset::where('organization_id',$organization)->where('code',$code)->where('kind','endpoint')
            ->whereNull('archived_at')->exists();
        $others = ConfigurationRecord::where('organization_id',$organization)->where('kind','extension-profiles')
            ->when($record !== null,fn ($query) => $query->where('id','<>',$record));
        if (!$valid || (clone $others)->where('fields->asset_code',$code)->exists()) {
            throw ValidationException::withMessages(['fields.asset_code'=>['Choose an active extension without another profile.']]);
        }
        if (isset($fields['number']) && (clone $others)->where('fields->number',$fields['number'])->exists()) {
            throw ValidationException::withMessages(['fields.number'=>['This extension number already has a profile.']]);
        }
        if (isset($fields['assigned_user_id'])) {
            $member = DB::table('organization_memberships as m')->join('users as u','u.id','=','m.user_id')
                ->where('m.organization_id',$organization)->where('u.active',true)
                ->where('m.user_id',$fields['assigned_user_id'])->exists();
            if (!$member || $others->where('fields->assigned_user_id',$fields['assigned_user_id'])->exists()) {
                throw ValidationException::withMessages(['fields.assigned_user_id'=>['Choose an active member without another extension assignment.']]);
            }
        }
    }
}
