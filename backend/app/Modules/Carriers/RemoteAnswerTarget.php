<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RemoteAnswerTarget
{
    public static function resolve(User $user, int $organization, array $fields): string
    {
        if (!isset($fields['answer_target'])) {
            return $fields['endpoint'] ?? throw ValidationException::withMessages([
                'fields.endpoint' => ['Enter a synthetic endpoint reference or choose a saved destination.'],
            ]);
        }

        [$kind, $id] = explode(':', $fields['answer_target'], 2);
        $permission = match ($kind) {
            'extension' => 'carriers.read',
            'number' => 'inbound.read',
            'transfer' => 'routing.read',
        };
        $target = null;
        if ($user->hasPermission($permission, $organization) && (!$user->currentAccessToken() || $user->tokenCan($permission))) {
            $target = match ($kind) {
                'extension' => DB::table('carrier_assets')->where('organization_id', $organization)
                    ->where('kind', 'endpoint')->whereNull('archived_at')->where('id', $id)->value('code'),
                'number' => DB::table('inbound_destinations')->where('organization_id', $organization)
                    ->where('kind', 'did')->where('status', 'approved')->where('id', $id)->value('code'),
                'transfer' => ConfigurationRecord::where('organization_id', $organization)
                    ->where('kind', 'transfer-destinations')->find($id)?->fields['target'],
            };
        }
        return $target ?? throw ValidationException::withMessages([
            'fields.answer_target' => ['Choose an available destination in this organization.'],
        ]);
    }
}
