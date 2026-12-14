<?php

declare(strict_types=1);

namespace App\Modules\TimeClock;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Clock in and out for the signed-in member only. Managers read everyone's time through the reports. */
final class TimeClockController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function show(TimeClockRequest $request, int $organization): JsonResponse
    {
        $user = $request->user();
        DirectoryAccess::scope($user, $organization, 'useSoftphone');

        return ApiResponse::success($request, $this->state($organization, $user->getKey()));
    }

    public function entries(TimeClockRequest $request, int $organization): JsonResponse
    {
        $user = $request->user();
        DirectoryAccess::scope($user, $organization, 'useSoftphone');
        $page = DB::table('time_clock_entries')->where('organization_id', $organization)->where('user_id', $user->getKey())
            ->orderByDesc('clocked_in_at')->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (object $row): array => self::describe($row));
    }

    public function clockIn(TimeClockRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'useSoftphone', 'timeclock.clocked_in', function () use ($request, $organization): array {
            $user = $request->user()->getKey();
            if (DB::table('time_clock_entries')->where('organization_id', $organization)->where('user_id', $user)->whereNull('clocked_out_at')->exists()) {
                throw new ConflictHttpException('You are already clocked in.');
            }
            $id = DB::table('time_clock_entries')->insertGetId(['organization_id' => $organization, 'user_id' => $user,
                'clocked_in_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

            return ['id' => $id] + $this->state($organization, $user);
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function clockOut(TimeClockRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'useSoftphone', 'timeclock.clocked_out', function () use ($request, $organization): array {
            $user = $request->user()->getKey();
            $open = DB::table('time_clock_entries')->where('organization_id', $organization)->where('user_id', $user)
                ->whereNull('clocked_out_at')->lockForUpdate()->first();
            if ($open === null) {
                throw new ConflictHttpException('You are not clocked in.');
            }
            DB::table('time_clock_entries')->where('id', $open->id)->update(['clocked_out_at' => now(), 'updated_at' => now()]);

            return ['id' => (int) $open->id] + $this->state($organization, $user);
        });

        return ApiResponse::success($request, $data);
    }

    /** @return array{open: ?array<string, mixed>, today_seconds: int} */
    private function state(int $organization, int $user): array
    {
        $open = DB::table('time_clock_entries')->where('organization_id', $organization)->where('user_id', $user)
            ->whereNull('clocked_out_at')->first();
        $todayStart = CarbonImmutable::now('UTC')->startOfDay();
        $seconds = (int) DB::table('time_clock_entries')->where('organization_id', $organization)->where('user_id', $user)
            ->where('clocked_in_at', '>=', $todayStart)
            ->selectRaw('COALESCE(SUM(EXTRACT(EPOCH FROM (COALESCE(clocked_out_at, now()) - clocked_in_at))), 0)::bigint AS seconds')->value('seconds');

        return ['open' => $open === null ? null : self::describe($open), 'today_seconds' => $seconds];
    }

    /** @return array<string, mixed> */
    private static function describe(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'clocked_in_at' => CarbonImmutable::parse($row->clocked_in_at)->utc()->toISOString(),
            'clocked_out_at' => $row->clocked_out_at === null ? null : CarbonImmutable::parse($row->clocked_out_at)->utc()->toISOString(),
        ];
    }
}
