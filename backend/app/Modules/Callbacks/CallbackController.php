<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CallbackController
{
    public function __construct(private DirectoryAccess $access, private CallbackRegister $register) {}

    public function callbacks(CallbackRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DateWindow::apply(DB::table('requested_callbacks')
            ->where('organization_id', $organization), $request, 'requested_at')
            ->orderBy('requested_at')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 25));
        return ApiResponse::page($request, $page, fn($r) => $this->register->describe($organization, $r));
    }

    public function requestCallback(CallbackRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change(
            $request,
            $organization,
            'manage',
            'callbacks.requested',
            function () use ($request, $organization) {
                $lead = $this->register->lead($organization, $request->integer('lead_id'));
                $record = [
                    'organization_id' => $organization,
                    'list_id' => $lead->list_id,
                    'subject_ref' => $lead->subject_ref,
                    'requested_at' => CarbonImmutable::parse($request->validated('requested_at'))->utc(),
                    'timezone' => $request->validated('timezone'),
                    'cancelled_at' => null,
                ];
                $id = DB::table('requested_callbacks')->insertGetId($record);
                return $this->register->describe($organization, (object) ($record + ['id' => $id]));
            },
        );
        return ApiResponse::success($request, $data, 201);
    }

    public function cancel(CallbackRequest $request, int $organization, int $callback): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change($request, $organization, 'manage', 'callbacks.cancelled', function () use (
                $organization,
                $callback,
            ) {
                $row = DB::table('requested_callbacks')
                    ->where('organization_id', $organization)
                    ->where('id', $callback);
                $row->firstOrFail();
                (clone $row)->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
                return $this->register->describe($organization, $row->firstOrFail());
            }),
        );
    }

    public function categories(CallbackRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::page(
            $request,
            DB::table('disposition_categories')
                ->where('organization_id', $organization)
                ->select('id', 'name', 'effect')
                ->orderBy('id')
                ->paginate($request->integer('per_page', 25)),
        );
    }

    public function newCategory(CallbackRequest $request, int $organization): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change(
                $request,
                $organization,
                'manage',
                'dispositions.category.created',
                function () use ($request, $organization) {
                    $row = $request->validated();
                    $id = DB::table('disposition_categories')->insertGetId(
                        $row + ['organization_id' => $organization],
                    );
                    return ['id' => $id] + $row;
                },
            ),
            201,
        );
    }

    public function outcomes(CallbackRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::page(
            $request,
            DateWindow::apply($this->register
                ->outcomes($organization), $request, 'd.recorded_at')
            ->orderByDesc('d.id')
                ->paginate($request->integer('per_page', 25)),
        );
    }

    public function record(CallbackRequest $request, int $organization): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change(
                $request,
                $organization,
                'manage',
                'dispositions.recorded',
                fn() => $this->register->record($organization, $request->validated()),
            ),
            201,
        );
    }
}
