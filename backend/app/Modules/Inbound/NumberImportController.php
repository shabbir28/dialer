<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ResourcePreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NumberImportController
{
    public function __construct(private DirectoryAccess $access, private ResourcePreferences $preferences) {}

    public function __invoke(InboundRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'manage');
        $apply = $request->boolean('apply');
        $entries = $this->parse($request->validated('csv'));

        $process = function () use ($organization, $entries, $apply, $actor): array {
            $numbers = [];
            $existing = DB::table('inbound_destinations')->where('organization_id', $organization)
                ->whereIn('code', array_column($entries, 'code'))->pluck('code')->flip();
            $accepted = 0;
            foreach ($entries as $entry) {
                $status = 'duplicate';
                if (!$existing->has($entry['code'])) {
                    $existing->put($entry['code'], true);
                    $status = 'ready';
                    $accepted++;
                    if ($apply) {
                        $id = DB::table('inbound_destinations')->insertGetId([
                            'organization_id'=>$organization, 'code'=>$entry['code'], 'kind'=>'did',
                            'name'=>$entry['description'] ?: $entry['number'],
                        ]);
                        if ($entry['description'] !== '') {
                            $this->preferences->save($actor, $organization, 'did', $id, 0, ['description'=>$entry['description']]);
                        }
                        $status = 'imported';
                    }
                }
                $numbers[] = ['number'=>$entry['number'], 'description'=>$entry['description'], 'status'=>$status];
            }

            return ['accepted'=>$accepted, 'skipped'=>count($numbers)-$accepted, 'applied'=>$apply, 'rows'=>$numbers];
        };

        return ApiResponse::success($request, $apply
            ? $this->access->change($request, $organization, 'manage', 'inbound.numbers.imported', $process)
            : $process());
    }

    private function parse(string $csv): array
    {
        $source = fopen('php://temp', 'w+');
        $records = [];
        try {
            fwrite($source, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
            rewind($source);
            $line = 0;
            while (($row = fgetcsv($source, escape:'')) !== false) {
                $line++;
                $row = array_map(static fn ($value) => trim((string) $value), $row);
                if ($row === [''] || ($line === 1 && in_array(array_map(strtolower(...), $row), [['number'],['number','description']], true))) {
                    continue;
                }
                $number = preg_replace('/[ ().-]/', '', $row[0]);
                $description = $row[1] ?? '';
                if (count($row) > 2 || !preg_match('/^\+?[1-9][0-9]{6,14}$/D', $number)
                    || mb_strlen($description) > 100 || preg_match('/[\x00-\x1F\x7F]/', $description) || count($records) === 250) {
                    throw ValidationException::withMessages(['csv'=>['Check row '.$line.'. Use a 7–15 digit number, optional description and at most 250 rows.']]);
                }
                $digits = ltrim($number, '+');
                $records[] = ['number'=>'+'.$digits, 'description'=>$description, 'code'=>'did_'.$digits];
            }
        } finally {
            fclose($source);
        }
        if ($records === []) {
            throw ValidationException::withMessages(['csv'=>['Add at least one number.']]);
        }
        return $records;
    }
}
