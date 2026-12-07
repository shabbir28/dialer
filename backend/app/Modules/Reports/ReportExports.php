<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class ReportExports
{
    public function forUser(User $actor, int $organization, int $perPage, Request $request): LengthAwarePaginator
    {
        DirectoryAccess::scope($actor, $organization);

        return DateWindow::apply(DB::table('report_exports')
            ->where('organization_id', $organization)->where('user_id', $actor->id), $request, 'created_at')
            ->select('id', 'from_date', 'to_date', 'timezone', 'state', 'expires_at')
            ->orderByDesc('id')->paginate($perPage);
    }

    public function describe(object $row): array
    {
        return [
            'id' => $row->id,
            'from' => $row->from_date,
            'to' => $row->to_date,
            'timezone' => $row->timezone,
            'state' => now()->gte($row->expires_at) ? 'expired' : $row->state,
            'expires_at' => CarbonImmutable::parse($row->expires_at)->toISOString(),
        ];
    }

    public function request(User $actor, int $organization, array $window, string $requestId): array
    {
        $from = CarbonImmutable::parse($window['from'], 'UTC');
        if (CarbonImmutable::parse($window['to'], 'UTC')->gte($from->addDays(31))) {
            throw ValidationException::withMessages(['to' => ['Choose at most 31 calendar days.']]);
        }

        $id = DB::transaction(function () use ($actor, $organization, $window, $requestId): int {
            DirectoryAccess::scope($actor, $organization, 'manage', true);
            $existing = DB::table('report_exports')->where('organization_id', $organization)
                ->where('user_id', $actor->id)->where('request_id', $requestId)->first();
            if ($existing) {
                abort_if($existing->from_date !== $window['from'] || $existing->to_date !== $window['to']
                    || $existing->timezone !== $window['timezone'], 409);

                return $existing->id;
            }
            $id = DB::table('report_exports')->insertGetId([
                'organization_id' => $organization, 'user_id' => $actor->id, 'request_id' => $requestId,
                'from_date' => $window['from'], 'to_date' => $window['to'], 'timezone' => $window['timezone'],
                'state' => 'pending', 'expires_at' => now()->addHour(), 'created_at' => now(),
            ]);
            AuditTrail::recordFor($actor->id, 'reports.export.requested', 'organization:'.$organization, $id, $requestId);

            return $id;
        });

        // The committed row can be redelivered if queue delivery fails.
        try {
            BuildReportExport::dispatch($id)->afterCommit();
        } catch (\Throwable) {
            Log::warning('reports.export.delivery_pending', ['export_id' => $id]);
        }

        return $this->describe(DB::table('report_exports')->where('id', $id)->firstOrFail());
    }

    public function download(User $actor, int $organization, int $id, string $requestId): array
    {
        return DB::transaction(function () use ($actor, $organization, $id, $requestId): array {
            DirectoryAccess::scope($actor, $organization, 'manage', true);
            $row = DB::table('report_exports')->where('organization_id', $organization)
                ->where('user_id', $actor->id)->where('id', $id)->firstOrFail();
            abort_if(now()->gte($row->expires_at), 410);
            abort_unless($row->state === 'ready', 409);
            AuditTrail::recordFor($actor->id, 'reports.export.downloaded', 'organization:'.$organization, $id, $requestId);

            return ['filename' => 'daily-report-'.$row->from_date.'-'.$row->to_date.'.csv', 'csv' => $row->aggregate_csv];
        });
    }
}
