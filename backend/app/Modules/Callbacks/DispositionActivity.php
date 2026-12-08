<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DispositionActivity
{
    public function rows(int $organization, string $from, string $to, ?string $campaign): Builder
    {
        // Older wrap-ups stored the disposition ID and label before the campaign ID was snapshotted.
        $campaignId = "CASE WHEN jsonb_exists(s.disposition_snapshot, 'campaign_id')
            THEN (s.disposition_snapshot->>'campaign_id')::bigint ELSE (r.fields->>'campaign_id')::bigint END";
        $softphone = DB::table('softphone_calls as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('configuration_records as r', fn ($j) => $j->on('r.organization_id', '=', 's.organization_id')
                ->where('r.kind', 'disposition-codes')->whereRaw("r.id = (s.disposition_snapshot->>'id')::bigint"))
            ->leftJoin('campaigns as c', fn ($j) => $j->on('c.organization_id', '=', 's.organization_id')
                ->whereRaw("c.id = ($campaignId)"))
            ->where('s.organization_id', $organization)->where('s.created_at', '>=', $from)->where('s.created_at', '<', $to)
            ->where(fn ($q) => $q->whereNotNull('s.disposition_snapshot')->orWhereNotNull('s.disposition'))
            ->selectRaw("'Softphone' as source, s.id, s.id as call_id, s.created_at as saved_at,
                coalesce(s.disposition_snapshot->>'label', initcap(replace(s.disposition, '_', ' '))) as disposition,
                c.name as campaign, u.name as agent, s.number, s.extension");
        if ($campaign !== null) {
            if ($campaign === 'global') {
                $softphone->whereRaw("($campaignId) IS NULL");
            } else {
                $softphone->where('c.id', (int) $campaign);
            }
        }
        // The call register records its category and call ID without a campaign or an operator.
        if ($campaign === null || $campaign === 'global') {
            $registered = DB::table('call_dispositions as d')->join('disposition_categories as c', fn ($j) =>
                $j->on('c.id', '=', 'd.category_id')->on('c.organization_id', '=', 'd.organization_id'))
                ->where('d.organization_id', $organization)->where('d.recorded_at', '>=', $from)->where('d.recorded_at', '<', $to)
                ->selectRaw("'Call record' as source, d.id, d.call_id, d.recorded_at as saved_at, c.name as disposition,
                    null::text as campaign, null::text as agent, null::text as number, null::text as extension");
            $softphone->unionAll($registered);
        }
        return DB::query()->fromSub($softphone, 'activity')->orderByDesc('saved_at')->orderBy('source')->orderByDesc('id');
    }

    public static function describe(object $row): array
    {
        return [
            'source' => $row->source, 'id' => (int) $row->id, 'call_id' => (int) $row->call_id,
            'saved_at' => CarbonImmutable::parse($row->saved_at)->utc()->toIso8601String(),
            'disposition' => $row->disposition, 'campaign' => $row->campaign, 'agent' => $row->agent,
            'number' => $row->number, 'extension' => $row->extension,
        ];
    }
}
