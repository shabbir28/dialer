<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Monitoring\MonitoringReport;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Inbound calls that are waiting in a queue for an agent, oldest first, as the web phone shows them next to the active call.
 * A person whose "receives queue calls" setting is off sees none.
 */
final class SoftphoneQueueController
{
    private const LIMIT = 50;

    public function __invoke(SoftphoneLiveRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $receives = (bool) $request->user()->receives_queue_calls;
        $calls = [];
        if ($receives) {
            $waiting = DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.direction', 'inbound')
                ->where('c.state', 'active')->whereNotNull('c.queue_code')->whereNotNull('c.started_at')->where('c.started_at', '>=', now()->subHours(2))
                ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at'));
            $total = (clone $waiting)->count();
            foreach ($waiting->orderBy('c.started_at')->orderBy('c.id')->limit(self::LIMIT)->get(['c.id', 'c.queue_code', 'c.customer_number', 'c.started_at']) as $row) {
                $calls[] = ['id' => (int) $row->id, 'queue' => $row->queue_code, 'number' => MonitoringReport::mask($row->customer_number),
                    'waiting_seconds' => max(0, (int) now()->diffInSeconds($row->started_at, false) * -1)];
            }
        }

        return ApiResponse::success($request, ['receives' => $receives, 'total' => $total ?? 0, 'calls' => $calls])->header('Cache-Control', 'no-store');
    }
}
