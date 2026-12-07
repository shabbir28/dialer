<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\IdentityInput;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConfigurationReferences
{
    private const PERMISSIONS = [
        'agent-scripts' => 'campaigns.read',
        'audio-library' => 'recordings.read',
        'custom-fields' => 'leads.read',
        'time-conditions' => 'routing.read',
    ];

    public function __invoke(Request $request, int $organization, string $kind): JsonResponse
    {
        $permission = self::PERMISSIONS[$kind] ?? abort(404);
        abort_unless($request->user()->hasPermission($permission, $organization), 403);
        DirectoryAccess::scope($request->user(), $organization);
        [$page, $limit] = IdentityInput::pagination($request);
        $rows = ConfigurationRecord::query()->where('organization_id', $organization)->where('kind', $kind)
            ->orderBy('name')->orderBy('id')->paginate($limit, ['id', 'name', 'fields'], 'page', $page);

        return ApiResponse::page($request, $rows, static function (ConfigurationRecord $record) use ($kind): array {
            $fields = match ($kind) {
                'agent-scripts' => ['wording', 'offered'],
                'custom-fields' => ['key', 'type', 'position', 'required', 'read_only', 'choices', 'default_value'],
                default => [],
            };

            return ['id' => $record->id, 'name' => $record->name,
                'fields' => (object) array_intersect_key($record->fields, array_fill_keys($fields, true))];
        });
    }
}
