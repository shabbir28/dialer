<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditTrail
{
    public static function record(Request $request, string $action, string $scope, int|string $resourceId): void
    {
        self::recordFor($request->user()?->getAuthIdentifier(), $action, $scope, $resourceId, ApiResponse::requestId($request));
    }

    public static function recordFor(?int $actorId, string $action, string $scope, int|string $resourceId, string $requestId): void
    {
        DB::table('identity_audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action, 'scope' => $scope, 'resource_id' => (string) $resourceId,
            'request_id' => $requestId, 'created_at' => now(),
        ]);
    }
}
