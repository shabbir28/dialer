<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DirectoryAccess
{
    public static function scope(
        User $actor,
        int $id,
        string $ability = "view",
        bool $lock = false,
    ): Organization {
        $scope = Organization::query()
            ->whereKey($id)
            ->whereHas("members", fn($query) => $query->whereKey($actor->getKey()));
        $organization = ($lock ? $scope->lockForUpdate() : $scope)->firstOrFail();
        Gate::forUser($actor)->authorize($ability, $organization);
        return $organization;
    }

    public function change(
        Request $request,
        int $organization,
        string $ability,
        string $action,
        Closure $operation,
    ): array {
        try {
            return DB::transaction(function () use (
                $request,
                $organization,
                $ability,
                $action,
                $operation,
            ): array {
                $scope = self::scope($request->user(), $organization, $ability, true);
                $result = $operation($scope);
                AuditTrail::record(
                    $request,
                    $action,
                    "organization:" . $organization,
                    $result["id"] ?? $organization,
                );
                return $result;
            }, 3);
        } catch (QueryException $error) {
            if (in_array($error->getCode(), ["23503", "23505"], true)) {
                throw new ConflictHttpException();
            }
            throw $error;
        }
    }
}
