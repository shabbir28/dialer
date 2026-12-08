<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DispositionActivityController
{
    public function __invoke(DispositionActivityRequest $request, int $organization, DispositionActivity $activity): JsonResponse|StreamedResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $export = $request->routeIs('disposition-activity.export');
        $rows = $activity->rows($organization, $request->validated('from'), $request->validated('to'), $request->validated('campaign'),
            !$export && $request->user()->hasPermission('leads.read', $organization));
        if (!$export) {
            return ApiResponse::page($request, $rows->paginate($request->integer('per_page', 25)), DispositionActivity::describe(...));
        }
        return response()->streamDownload(static function () use ($rows): void {
            $file = fopen('php://output', 'wb');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Saved at (UTC)', 'Disposition', 'Campaign', 'Agent name', 'Customer number', 'Extension'], ',', '"', '');
            foreach ($rows->cursor() as $row) {
                $entry = DispositionActivity::describe($row);
                $cells = [$entry['saved_at'], $entry['disposition'], $entry['campaign'],
                    $entry['agent'], $entry['number'], $entry['extension']];
                $safe = array_map(static function ($value): string {
                    $text = (string) $value;
                    return preg_match('/^\s*[=+@-]|^[\t\r\n]/u', $text) ? "'".$text : $text;
                }, $cells);
                fputcsv($file, $safe, ',', '"', '');
            }
            fclose($file);
        }, 'call-dispositions.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
