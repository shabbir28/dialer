<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/** A member's own softphone rehearsal history. Nothing here contacts a telephony provider. */
final class SoftphoneCallController
{
    public function index(SoftphoneCallRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $page = SoftphoneCall::where('organization_id', $organization)->where('user_id', $request->user()->getKey())
            ->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, static fn (SoftphoneCall $call): array => $call->summary());
    }

    public function store(SoftphoneCallRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $input = $request->validated();
        $input['started_at'] = CarbonImmutable::parse($input['started_at'])->utc();
        // The client reference makes a retried save return the first record.
        $call = SoftphoneCall::firstOrCreate(
            ['organization_id' => $organization, 'user_id' => $request->user()->getKey(), 'client_ref' => $input['client_ref']],
            [...$input, 'extension' => $extensions->resolve($organization, (int) $request->user()->getKey())['number'] ?? null],
        );

        return ApiResponse::success($request, $call->summary(), $call->wasRecentlyCreated ? 201 : 200);
    }
}
