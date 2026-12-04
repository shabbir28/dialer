<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DailyReport
{
    public const COLUMNS = [
        'day',
        'calls',
        'completed',
        'incomplete',
        'completion_percent',
        'dispositions',
        'evaluations',
    ];

    public function rows(int $org, string $from, string $to, string $zone): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $stop = CarbonImmutable::createFromFormat('!Y-m-d', $to, $zone)->addDay();
        if ($stop <= $start || $stop > $start->addDays(31)) {
            throw ValidationException::withMessages(['to' => ['Choose a range of one to 31 calendar days.']]);
        }
        $rows = [];
        for ($day = $start; $day < $stop; $day = $day->addDay()) {
            $label = $day->toDateString();
            $rows[$label] = [
                'day' => $label,
                'calls' => 0,
                'completed' => 0,
                'incomplete' => 0,
                'completion_percent' => null,
                'dispositions' => 0,
                'evaluations' => 0,
            ];
        }
        $aggregate = function (string $table, string $timestamp) use ($org, $start, $stop, $zone) {
            return DB::table($table)
                ->where('organization_id', $org)
                ->where($timestamp, '>=', $start->utc())
                ->where($timestamp, '<', $stop->utc())
                ->selectRaw("to_char(timezone(?, $timestamp), 'YYYY-MM-DD') as day, count(*) as total", [
                    $zone,
                ])
                ->groupBy('day');
        };
        foreach (
            $aggregate('call_records', 'last_event_at')
                ->selectRaw(
                    "count(*) filter (where state='completed') as completed, count(*) filter (where state='incomplete') as incomplete",
                )
                ->get()
            as $result
        ) {
            $rows[$result->day]['calls'] = (int) $result->total;
            $rows[$result->day]['completed'] = (int) $result->completed;
            $rows[$result->day]['incomplete'] = (int) $result->incomplete;
            $rows[$result->day]['completion_percent'] = round((100 * $result->completed) / $result->total, 2);
        }
        foreach (
            [
                ['call_dispositions', 'recorded_at', 'dispositions'],
                ['qa_evaluations', 'created_at', 'evaluations'],
            ]
            as [$table, $column, $metric]
        ) {
            foreach ($aggregate($table, $column)->get() as $result) {
                $rows[$result->day][$metric] = (int) $result->total;
            }
        }
        return array_values($rows);
    }

    public function csv(array $rows): string
    {
        $file = fopen('php://temp', 'w+');
        try {
            fputcsv($file, self::COLUMNS, escape: '');
            foreach ($rows as $row) {
                fputcsv($file, array_map(fn($key) => $row[$key], self::COLUMNS), escape: '');
            }
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }
}
