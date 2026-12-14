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
        // The user group's Agent IP Whitelist applies to the softphone.
        abort_if($ability === 'useSoftphone' && ! $actor->isSuperAdmin() && ! IpAccess::allowed($id, (int) $actor->getKey(), 'agent', (string) request()->ip()), 403, 'Your IP address is not allowed for your user group.');
        // The user group's Shift Enforcement: ALL (and ADMIN_EXEMPT, since an admin is never bound) checks every softphone request, START only when the softphone opens.
        if ($ability === 'useSoftphone' && ! $actor->isSuperAdmin()) {
            $group = GroupVicidial::forMember($id, (int) $actor->getKey());
            $mode = $group['settings']['shift_enforcement'] ?? 'OFF';
            $opening = request()->route()?->getName() === 'softphone.campaign-settings';
            abort_if(($mode === 'ALL' || $mode === 'ADMIN_EXEMPT' || ($mode === 'START' && $opening)) && ! ShiftSchedule::open($id, $group['lists']['shifts'] ?? []),
                403, 'Your user group\'s shift is not running right now.');
        }
        // Force Timeclock Login Y (or ADMIN_EXEMPT, as an admin is never bound): the member must be clocked in to use the softphone.
        if ($ability === 'useSoftphone' && ! $actor->isSuperAdmin() && ! str_starts_with((string) request()->route()?->getName(), 'time-clock.')) {
            $forced = GroupVicidial::forMember($id, (int) $actor->getKey())['settings']['forced_timeclock_login'] ?? 'N';
            abort_if(in_array($forced, ['Y', 'ADMIN_EXEMPT'], true) && ! \Illuminate\Support\Facades\DB::table('time_clock_entries')->where('organization_id', $id)->where('user_id', $actor->getKey())->whereNull('clocked_out_at')->exists(), 403, 'Clock in on the Timeclock page before you start working.');
        }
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
