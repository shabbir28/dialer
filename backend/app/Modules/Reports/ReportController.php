<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

final class ReportController
{
    public function __construct(private DailyReport $report, private ReportExports $exports) {}

    public function daily(ReportRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $window = $r->safe()->only(['from', 'to', 'timezone']);
        $all = $this->report->rows($organization, $window['from'], $window['to'], $window['timezone']);
        $per = $r->integer('per_page', 25);
        $page = $r->integer('page', 1);
        return ApiResponse::success($r, [
            'window' => $window,
            'source' => 'local-synthetic',
            'rows' => array_slice($all, ($page - 1) * $per, $per),
            'page' => $page,
            'per_page' => $per,
            'total' => count($all),
        ]);
    }

    public function index(ReportRequest $request, int $organization): JsonResponse
    {
        $page = $this->exports->forUser($request->user(), $organization, $request->integer('per_page', 25), $request);

        return ApiResponse::page($request, $page, $this->exports->describe(...));
    }

    public function agentTime(ReportRequest $request, int $organization, AgentTimeReport $report): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $window = $request->safe()->only(['from', 'to', 'timezone']);
        $page = $report->days($organization, $window, $request->integer('per_page', 25),
            $request->validated('agent_id'), $request->boolean('period_total'));

        return ApiResponse::success($request, [
            'source' => 'local-synthetic', 'window' => $window, 'rows' => $page->items(),
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]);
    }

    public function rehearsal(ReportRequest $request, int $organization, ReportRehearsal $report): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $report->run($request->validated('report'), $request->validated('scenario'),
            $request->validated('group', 'list-trunk')));
    }

    public function operations(ReportRequest $request, int $organization, OperationalReport $report): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization);
        abort_unless($actor->hasPermission('reports.read', $organization)
            && $actor->hasPermission(OperationalReport::PERMISSIONS[$request->validated('report')], $organization), 403);
        return ApiResponse::success($request, $report->read($organization, $request->validated()));
    }

    public function vicidial(ReportRequest $request, int $organization, string $report, VicidialReports $reports): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless(isset(VicidialReports::REPORTS[$report]), 404);
        $allowed = $this->allowedReports($request, $organization);
        abort_unless($allowed === null || in_array($report, $allowed, true), 403);

        return ApiResponse::success($request, $reports->run($request->user(), $organization, $report, $request->validated()));
    }

    /** The reports the member's user group allows (null: all of them). */
    public function vicidialMenu(ReportRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['allowed' => $this->allowedReports($request, $organization)]);
    }

    /** @return list<string>|null */
    private function allowedReports(ReportRequest $request, int $organization): ?array
    {
        $list = \App\Modules\Organizations\GroupVicidial::forMember($organization, $request->user()->id)['lists']['allowed_reports'] ?? [];

        return $list === [] ? null : $list;
    }

    public function store(ReportRequest $request, int $organization): JsonResponse
    {
        $export = $this->exports->request($request->user(), $organization, $request->validated(), ApiResponse::requestId($request));

        return ApiResponse::success($request, $export, 202);
    }

    public function download(ReportRequest $request, int $organization, int $record): JsonResponse
    {
        $file = $this->exports->download($request->user(), $organization, $record, ApiResponse::requestId($request));

        return ApiResponse::success($request, $file);
    }
}
