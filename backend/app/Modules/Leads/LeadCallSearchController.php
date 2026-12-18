<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Agents\CallRecordingLookup;
use App\Modules\Agents\SoftphoneCall;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Calls that dialed or answered a phone number, whether or not the number is a lead. A call that is still going on
 * is flagged. Observed calls need calls.read; softphone calls are limited to the actor's own unless agents.read.
 */
final class LeadCallSearchController
{
    private const LIMIT = 50;

    public function __construct(private readonly CallRecordingLookup $recordings) {}

    public function __invoke(LeadCallSearchRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $digits = preg_replace('/\D/', '', (string) $request->validated('phone_number'));
        $user = $request->user();
        $calls = [];

        $softphone = DB::table('softphone_calls as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.organization_id', $organization)
            ->whereRaw("strpos(regexp_replace(s.number, '[^0-9]', '', 'g'), ?) > 0", [$digits]);
        if (!$user->hasPermission('agents.read', $organization)) {
            $softphone->where('s.user_id', $user->id);
        }
        $ids = $softphone->orderByDesc('s.started_at')->limit(self::LIMIT)->pluck('s.id')->all();
        $models = SoftphoneCall::query()->whereIn('softphone_calls.id', $ids)->join('users', 'users.id', '=', 'softphone_calls.user_id')
            ->select('softphone_calls.*', 'users.name as agent_name')->orderByDesc('softphone_calls.started_at')->get();
        $found = $this->recordings->forCalls($organization, $models);
        $everyone = !$user->isAgent() && !$user->isCustomRole() && $user->hasPermission('agents.read', $organization);
        foreach ($models as $row) {
            $recording = $found[(int) $row->id] ?? null;
            $calls[] = ['source' => 'softphone', 'id' => (int) $row->id, 'live' => false, 'direction' => $row->direction, 'number' => $row->number,
                'agent' => (string) $row->getAttribute('agent_name'), 'outcome' => $row->outcome, 'disposition' => $row->disposition,
                'disposition_label' => $row->summary()['disposition_label'], 'duration_seconds' => (int) $row->duration_seconds,
                'started_at' => $row->started_at->utc()->format('Y-m-d\TH:i:s\Z'),
                'recording' => $recording === null ? null : ['label' => $recording->label, 'playable' => $everyone || $row->user_id === $user->getKey()]];
        }

        if ($user->hasPermission('calls.read', $organization)) {
            $observed = DB::table('call_records as c')->where('c.organization_id', $organization)->whereNotNull('c.customer_number')
                ->whereRaw("strpos(regexp_replace(c.customer_number, '[^0-9]', '', 'g'), ?) > 0", [$digits]);
            foreach ($observed->orderByRaw('COALESCE(c.started_at, c.last_event_at) DESC')->limit(self::LIMIT)->get(['c.id', 'c.direction', 'c.customer_number',
                'c.state', 'c.started_at', 'c.ended_at', 'c.last_event_at', 'c.has_gaps']) as $row) {
                $calls[] = ['source' => 'observed', 'id' => (int) $row->id, 'live' => $row->state === 'active', 'direction' => $row->direction,
                    'number' => $row->customer_number, 'agent' => null, 'outcome' => $row->state, 'disposition' => null, 'disposition_label' => null, 'recording' => null,
                    'duration_seconds' => $row->started_at && $row->ended_at && !$row->has_gaps
                        ? max(0, (int) (strtotime((string) $row->ended_at) - strtotime((string) $row->started_at))) : null,
                    'started_at' => $row->started_at ?? $row->last_event_at];
            }
        }

        usort($calls, static fn (array $a, array $b): int => [$b['live'], (string) $b['started_at']] <=> [$a['live'], (string) $a['started_at']]);

        return ApiResponse::success($request, ['calls' => array_slice($calls, 0, self::LIMIT), 'live' => count(array_filter($calls, static fn (array $c): bool => $c['live']))]);
    }
}
