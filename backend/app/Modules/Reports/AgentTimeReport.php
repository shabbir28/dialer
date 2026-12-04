<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AgentTimeReport
{
    public function days(int $org, array $window, int $perPage, ?int $agent, bool $periodTotal): LengthAwarePaginator
    {
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $window['from'], $window['timezone']);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $window['to'], $window['timezone'])->addDay();
        if ($end > $from->addDays(31)) {
            throw ValidationException::withMessages(['to' => ['Choose up to 31 calendar days.']]);
        }
        // Local midnight boundaries also handle 23- and 25-hour days. Open intervals have no measured duration.
        $sql = <<<'SQL'
            WITH bounds AS (
                SELECT d::date AS day, d AT TIME ZONE ? AS lo,
                    (d + interval '1 day') AT TIME ZONE ? AS hi
                FROM generate_series(?::date::timestamp, ?::date::timestamp, interval '1 day') d
            ), events AS (
                SELECT a.id, a.name, e.state, e.observed_at AS start_at,
                    lead(e.observed_at) OVER (PARTITION BY a.id ORDER BY e.observed_at, e.event_id) AS end_at
                FROM agent_registrations a JOIN agent_observation_events e ON e.agent_id = a.id
                WHERE a.organization_id = ?
            ), slices AS (
                SELECT id, name, CASE WHEN ?::boolean THEN NULL::date ELSE day END AS report_day, state,
                    greatest(start_at,lo) AS observed_from, least(end_at,hi) AS observed_to,
                    extract(epoch FROM least(end_at, hi) - greatest(start_at, lo)) AS seconds
                FROM events JOIN bounds ON start_at < hi AND end_at > lo
                WHERE end_at > start_at AND state IN ('available','connected','paused','wrap_up')
            )
            SELECT id AS agent_id, name AS agent, report_day AS day,
                to_char(min(observed_from) AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"') AS first_observed,
                to_char(max(observed_to) AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"') AS last_observed,
                round(sum(CASE WHEN state='available' THEN seconds ELSE 0 END))::integer AS wait_seconds,
                round(sum(CASE WHEN state='connected' THEN seconds ELSE 0 END))::integer AS talk_seconds,
                round(sum(CASE WHEN state='paused' THEN seconds ELSE 0 END))::integer AS pause_seconds,
                round(sum(CASE WHEN state='wrap_up' THEN seconds ELSE 0 END))::integer AS wrap_seconds,
                round(sum(seconds))::integer AS observed_seconds
            FROM slices GROUP BY id, name, report_day
            SQL;

        return DB::query()->fromRaw("($sql) AS agent_days", [
            $window['timezone'], $window['timezone'], $window['from'], $window['to'], $org, $periodTotal,
        ])->when($agent,fn ($query)=>$query->where('agent_id',$agent))->orderByDesc('day')->orderBy('agent_id')->paginate($perPage);
    }
}
