<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class BuildReportExport implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public int $exportId) {}

    public function handle(DailyReport $report): void
    {
        DB::transaction(function () use ($report): void {
            $job = DB::table('report_exports')->where('id', $this->exportId)->lockForUpdate()->first();
            if (!$job || $job->state !== 'pending') {
                return;
            }
            $actor = User::find($job->user_id);
            $org = Organization::find($job->organization_id);
            $state = 'ready';
            if (now()->gte($job->expires_at)) {
                $state = 'expired';
            } elseif (
                !$actor?->hasPermission('reports.manage', $job->organization_id) ||
                !$org ||
                Gate::forUser($actor)->denies('manage', $org)
            ) {
                $state = 'denied';
            }
            $csv =
                $state === 'ready'
                    ? $report->csv(
                        $report->rows($job->organization_id, $job->from_date, $job->to_date, $job->timezone),
                    )
                    : null;
            DB::table('report_exports')
                ->where('id', $job->id)
                ->update(['state' => $state, 'aggregate_csv' => $csv]);
            AuditTrail::recordFor(
                $job->user_id,
                'reports.export.'.$state,
                'organization:'.$job->organization_id,
                $job->id,
                $job->request_id,
            );
        });
    }
}
