<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** A member's own softphone rehearsal history. Nothing here contacts a telephony provider. */
final class SoftphoneCallController
{
    public function __construct(private readonly AgentDialerPolicy $dialer) {}

    public function index(SoftphoneCallRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        if ($actor->isAgent()) {
            $this->dialer->authorize($this->dialer->state($organization, $actor), 'call_history');
        }
        $calls = SoftphoneCall::where('organization_id', $organization)->where('user_id', $actor->getKey());
        $page = DateWindow::apply($calls, $request, 'started_at')->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, static fn (SoftphoneCall $call): array => $call->summary());
    }

    public function store(SoftphoneCallRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $input['started_at'] = CarbonImmutable::parse($input['started_at'])->utc();
        $call = DB::transaction(function () use ($actor, $organization, $input, $extensions): SoftphoneCall {
            DirectoryAccess::scope($actor, $organization, 'useSoftphone', $actor->isAgent());
            if ($actor->isAgent()) {
                $actions = [$input['direction'] === 'outbound' ? 'manual_dial' : 'inbound_calls'];
                if (isset($input['transferred_to'])) {
                    $actions[] = 'transfer';
                }
                if (in_array($input['outcome'], ['declined', 'cancelled'], true)) {
                    $actions[] = 'hangup';
                }
                if ($input['disposition'] === 'callback_requested') {
                    $actions[] = 'callback_disposition';
                }
                $this->dialer->authorize($this->dialer->state($organization, $actor), ...$actions);
            }

            return SoftphoneCall::firstOrCreate(
                ['organization_id' => $organization, 'user_id' => $actor->getKey(), 'client_ref' => $input['client_ref']],
                [...$input, 'extension' => $extensions->resolve($organization, $actor)?->fields['number'] ?? null],
            );
        }, 3);

        return ApiResponse::success($request, $call->summary(), $call->wasRecentlyCreated ? 201 : 200);
    }
}
