<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How many leads of each list have been dialed, and when one was last called. A lead counts as dialed when the server dialer
 * put a call through to it (refused numbers are never dialed and do not count) or an agent called its number by hand.
 * The figures are kept for a short time so the lists screen stays fast while the dialer is working through large lists.
 */
final class ListDialStats
{
    public const CACHE_SECONDS = 45;

    /**
     * @param Collection<int, int> $lists
     * @return array<int, array{dialed: int, last_call: string|null}> by list id; a list nobody called has dialed 0
     */
    public function read(int $organization, Collection $lists): array
    {
        $ids = $lists->map(fn ($id): int => (int) $id)->unique()->sort()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Cache::remember('lead-list-dial:'.$organization.':'.md5($ids->implode(',')), self::CACHE_SECONDS, fn (): array => $this->compute($organization, $ids));
    }

    /** @param Collection<int, int> $ids */
    private function compute(int $organization, Collection $ids): array
    {
        $normalize = static fn (string $column): string => "(case when length(regexp_replace($column, '[^0-9]', '', 'g')) = 10 then '1' else '' end || regexp_replace($column, '[^0-9]', '', 'g'))";
        $marks = implode(',', array_fill(0, $ids->count(), '?'));
        $rows = DB::select(
            "with manual as (select {$normalize('c.number')} as n, max(c.started_at) as last_at from softphone_calls c
                 where c.organization_id = ? and c.direction = 'outbound' group by 1),
             auto as (select a.lead_record_id as id, max(a.created_at) as last_at from auto_dial_attempts a
                 where a.organization_id = ? and a.outcome <> 'refused' and a.lead_record_id is not null group by a.lead_record_id)
             select r.list_id, count(*) filter (where auto.id is not null or manual.n is not null) as dialed,
                 max(greatest(auto.last_at, manual.last_at)) as last_call
             from lead_records r
             left join auto on auto.id = r.id
             left join manual on manual.n = {$normalize("(r.attributes->>'phone_number')")}
             where r.organization_id = ? and r.deleted_at is null and r.list_id in ($marks)
             group by r.list_id",
            [$organization, $organization, $organization, ...$ids->all()],
        );
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['dialed' => 0, 'last_call' => null];
        }
        foreach ($rows as $row) {
            $result[(int) $row->list_id] = ['dialed' => (int) $row->dialed,
                'last_call' => $row->last_call === null ? null : \Carbon\CarbonImmutable::parse($row->last_call)->toIso8601String()];
        }

        return $result;
    }
}
