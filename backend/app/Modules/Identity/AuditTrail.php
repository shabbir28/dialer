<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditTrail
{
    /** Only these keys are ever stored, so a caller cannot leak a password, token or secret by mistake. */
    private const DETAIL_KEYS = ['field', 'from', 'to', 'count'];

    /** @param array<string, scalar|null> $details */
    public static function record(Request $request, string $action, string $scope, int|string $resourceId, array $details = []): void
    {
        self::recordFor($request->user()?->getAuthIdentifier(), $action, $scope, $resourceId, ApiResponse::requestId($request), $details);
    }

    /** @param array<string, scalar|null> $details */
    public static function recordFor(?int $actorId, string $action, string $scope, int|string $resourceId, string $requestId, array $details = []): void
    {
        $clean = [];
        foreach (self::DETAIL_KEYS as $key) {
            if (isset($details[$key]) && is_scalar($details[$key])) {
                $clean[$key] = mb_substr((string) $details[$key], 0, 100);
            }
        }
        DB::table('identity_audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action, 'scope' => $scope, 'resource_id' => (string) $resourceId,
            'request_id' => $requestId, 'created_at' => now(),
            'details' => $clean === [] ? null : json_encode($clean, JSON_THROW_ON_ERROR),
        ]);
    }
}
