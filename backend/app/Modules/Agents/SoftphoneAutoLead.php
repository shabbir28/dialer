<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Compliance\Consent;
use App\Modules\Compliance\ContactEligibility;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/** Select one contact for a browser rehearsal; never authorizes or dispatches a provider call. */
final class SoftphoneAutoLead
{
    /** @param list<int>|null $campaignIds Null grants organization-wide campaign access. */
    public function next(int $organization, int $after, ?array $campaignIds): ?object
    {
        $recycle = app(\App\Modules\DialPolicy\LeadRecycle::class);
        // Skip leads that a recycle rule says must wait or have used their attempts.
        for ($tries = 0; $tries < 200; $tries++) {
            $lead = $this->candidate($organization, $after, $campaignIds);
            if ($lead === null || $recycle->allows($organization, (string) $lead->number)) {
                return $lead;
            }
            $after = (int) $lead->id;
        }

        return null;
    }

    private function candidate(int $organization, int $after, ?array $campaignIds): ?object
    {
        $preferences = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')
            ->select('name', 'fields');
        $records = DB::table('lead_records as r')
            ->join('lead_lists as l', function ($join): void {
                $join->on('l.id', 'r.list_id')->on('l.organization_id', 'r.organization_id');
            })
            ->leftJoinSub($preferences, 'prefs', fn ($join) => $join->whereRaw('prefs.name = l.id::text'))
            ->where('r.organization_id', $organization)
            ->whereRaw("(r.attributes->>'phone_number') ~ '^[+]?[0-9][0-9 ().-]*$'")
            ->select('r.id', 'r.subject_ref')
            ->selectRaw("regexp_replace(r.attributes->>'phone_number', '[^0-9]', '', 'g') AS digits")
            ->selectRaw("r.deleted_at IS NULL AND l.deleted_at IS NULL AND r.provenance = 'lab'
                AND coalesce(prefs.fields->>'active', 'true') = 'true' AS rehearsal");

        if ($campaignIds === null) {
            $records->selectRaw('true AS campaign_visible');
        } else {
            $records->selectRaw("((prefs.fields->>'campaign_id') IS NULL OR jsonb_exists(CAST(? AS jsonb), prefs.fields->>'campaign_id')) AS campaign_visible",
                [json_encode(array_map('strval', $campaignIds), JSON_THROW_ON_ERROR)]);
        }
        $normalized = DB::query()->fromSub($records, 'records')
            ->whereRaw('length(digits) BETWEEN 7 AND 15')
            ->select('id', 'subject_ref', 'rehearsal', 'campaign_visible')
            ->selectRaw("CASE WHEN length(digits) = 10 THEN '1' || digits ELSE digits END AS number");

        // Multiple lists can contain the same phone. If its owner is ambiguous, skip it entirely.
        $numbers = DB::query()->fromSub($normalized, 'phones')->groupBy('number')
            ->havingRaw('count(DISTINCT subject_ref) = 1')
            ->selectRaw('number, min(subject_ref) AS subject_ref, min(id) FILTER (WHERE rehearsal AND campaign_visible) AS id');

        $now = now();
        $consent = Consent::query()->selectRaw("revoked_at IS NULL AND expires_at > ? AND evidence_ref <> ''", [$now])
            ->where('organization_id', $organization)->whereColumn('subject_ref', 'candidate.subject_ref')
            ->where('scope', 'outbound')->where('granted_at', '<=', $now)
            ->orderByDesc('granted_at')->orderByDesc('id')->limit(1);
        $blocked = ContactEligibility::activeSuppressions($organization)->select('subject_ref');
        $blacklist = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'blacklist')
            ->whereColumn('fields->subject_ref', 'candidate.subject_ref');

        return DB::query()->fromSub($numbers, 'candidate')->where('id', '>', $after)
            ->whereNotIn('subject_ref', $blocked)->whereNotExists($blacklist->toBase())
            ->where($consent->toBase(), '=', true)->orderBy('id')->first(['id', 'number']);
    }
}
