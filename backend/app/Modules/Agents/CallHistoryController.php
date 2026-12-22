<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Identity\AuditTrail;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The call history page. An administrator sees every agent's calls in the workspace; an agent sees their own calls
 * and the calls other agents transferred to their extension, each marked as such. Recordings are listened to only by
 * administrators and by the agent who took the call.
 */
final class CallHistoryController
{
    public function __construct(
        private readonly AgentDialerPolicy $dialer,
        private readonly SoftphoneExtension $extensions,
        private readonly CallRecordingLookup $recordings,
    ) {}

    public function index(SoftphoneCallRequest $request, int $organization): JsonResponse
    {
        [$calls, $actor, $everyone] = $this->visible($request, $organization);
        $page = DateWindow::apply($calls, $request, 'softphone_calls.started_at')->orderByDesc('softphone_calls.id')
            ->paginate($request->integer('per_page', 25));
        $found = $this->recordings->forCalls($organization, $page->getCollection());

        return ApiResponse::page($request, $page, fn (SoftphoneCall $call): array => $this->entry($call, $actor->getKey(), $everyone, $found[(int) $call->id] ?? null));
    }

    public function show(SoftphoneCallRequest $request, int $organization, int $call): JsonResponse
    {
        [$calls, $actor, $everyone] = $this->visible($request, $organization);
        $row = $calls->where('softphone_calls.id', $call)->firstOrFail();
        $found = $this->recordings->forCalls($organization, collect([$row]));

        return ApiResponse::success($request, $this->entry($row, $actor->getKey(), $everyone, $found[(int) $row->id] ?? null));
    }

    public function recording(SoftphoneCallRequest $request, int $organization, int $call): Response
    {
        [$calls, $actor, $everyone] = $this->visible($request, $organization);
        $row = $calls->where('softphone_calls.id', $call)->firstOrFail();
        abort_unless($everyone || $row->user_id === $actor->getKey(), 403, 'Only an administrator or the agent who took the call can listen to it.');
        $recording = $this->recordings->forCalls($organization, collect([$row]))[(int) $row->id] ?? null;
        $directory = (string) config('dialer.recordings.directory');
        abort_unless($recording !== null && $directory !== '' && preg_match('/^file:(rec-[0-9]+\.[0-9]+\.wav)$/D', $recording->storage_ref, $match) === 1, 404, 'There is no recording for this call.');
        $path = rtrim($directory, '/').'/'.$match[1];
        abort_unless(is_file($path) && is_readable($path), 404, 'The recording file is not available.');
        AuditTrail::record($request, 'call_history.recording.played', 'softphone_call', $row->id);

        return response()->file($path, ['Content-Type' => 'audio/wav', 'Content-Disposition' => 'inline; filename="call-'.$row->id.'.wav"', 'Cache-Control' => 'no-store']);
    }

    /** @return array{0: Builder, 1: \App\Modules\Identity\User, 2: bool} */
    private function visible(SoftphoneCallRequest $request, int $organization): array
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        if ($actor->isAgent()) {
            $this->dialer->authorize($this->dialer->state($organization, $actor), 'call_history');
            // Hide Call Log Info (campaign) or Agent Call Log View Override (user): the agent has no call log.
            abort_if((app(\App\Modules\Campaigns\CampaignSettings::class)->effective($actor, $organization)['settings']['hide_call_log_info'] ?? 'N') === 'Y', 403, 'Your call log is hidden.');
        }
        $everyone = ! $actor->isAgent() && ! $actor->isCustomRole() && $actor->hasPermission('agents.read', $organization);
        $calls = SoftphoneCall::query()->where('softphone_calls.organization_id', $organization)
            ->join('users', 'users.id', '=', 'softphone_calls.user_id')->select('softphone_calls.*', 'users.name as agent_name');
        $qa = $actor->isCustomRole() && strtolower((string) $actor->customPlatformRole?->name) === 'qa' && $actor->hasPermission('calls.read', $organization);
        if ($actor->isTeamLead() || $qa) {
            // A Team Lead or QA sees the calls of the agents in their campaigns: a whole campaign covers its user groups,
            // a user group covers only that group. A Team Lead also sees their own calls.
            $ids = app(\App\Modules\Campaigns\CampaignAccess::class)->ids($actor, $organization) ?? [];
            $calls->where(fn ($query) => $query->when($actor->isTeamLead(), fn ($q) => $q->where('softphone_calls.user_id', $actor->getKey()))
                ->orWhereIn('softphone_calls.user_id', DB::table('campaign_assignments')
                    ->where('organization_id', $organization)->whereIn('campaign_id', $ids === [] ? [0] : $ids)->select('user_id')));
            // QA may also listen to and review those calls.
            $everyone = $everyone || $qa;
        }
        $mine = $this->extensions->resolve($organization, $actor)?->fields['number'] ?? null;
        if (! $everyone) {
            $calls->where(function ($query) use ($actor, $mine): void {
                $query->where('softphone_calls.user_id', $actor->getKey());
                if ($mine !== null) {
                    $query->orWhere('softphone_calls.transferred_to', $mine);
                }
            });
        }

        return [$calls, $actor, $everyone];
    }

    private function entry(SoftphoneCall $call, int|string $actorId, bool $everyone, ?object $recording): array
    {
        $own = $call->user_id === $actorId;

        return [
            ...$call->summary(),
            'agent' => (string) $call->getAttribute('agent_name'),
            'relation' => $own ? 'own' : ($everyone ? 'agent' : 'transferred_in'),
            'recording' => $recording === null ? null : ['label' => $recording->label, 'playable' => $everyone || $own],
        ];
    }
}
