<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

/**
 * The call history page. An administrator sees every agent's calls in the workspace; an agent sees their own calls
 * and the calls other agents transferred to their extension, each marked as such.
 */
final class CallHistoryController
{
    public function __construct(private readonly AgentDialerPolicy $dialer, private readonly SoftphoneExtension $extensions) {}

    public function __invoke(SoftphoneCallRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        if ($actor->isAgent()) {
            $this->dialer->authorize($this->dialer->state($organization, $actor), 'call_history');
        }
        $everyone = ! $actor->isAgent() && ! $actor->isCustomRole() && $actor->hasPermission('agents.read', $organization);
        $calls = SoftphoneCall::query()->where('softphone_calls.organization_id', $organization)
            ->join('users', 'users.id', '=', 'softphone_calls.user_id')->select('softphone_calls.*', 'users.name as agent_name');
        $mine = $this->extensions->resolve($organization, $actor)?->fields['number'] ?? null;
        if (! $everyone) {
            $calls->where(function ($query) use ($actor, $mine): void {
                $query->where('softphone_calls.user_id', $actor->getKey());
                if ($mine !== null) {
                    $query->orWhere('softphone_calls.transferred_to', $mine);
                }
            });
        }
        $page = DateWindow::apply($calls, $request, 'softphone_calls.started_at')->orderByDesc('softphone_calls.id')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, static fn (SoftphoneCall $call): array => [
            ...$call->summary(),
            'agent' => (string) $call->getAttribute('agent_name'),
            'relation' => $call->user_id === $actor->getKey() ? 'own' : ($everyone ? 'agent' : 'transferred_in'),
        ]);
    }
}
