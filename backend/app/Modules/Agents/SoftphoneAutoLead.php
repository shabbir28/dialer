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
    public function next(int $organization, int $after, ?array $campaignIds, ?array $onlySubjects = null): ?object
    {
        if ($onlySubjects !== null) {
            // Due callbacks: only the listed contacts, in id order, never through the hopper.
            return $this->eligible($organization, $campaignIds)->where('id', '>', $after)->whereIn('subject_ref', $onlySubjects ?: [''])->orderBy('id')->first(['id', 'number']);
        }
        $hopper = app(\App\Modules\DialPolicy\Hopper::class);
        $lead = $hopper->enabled($organization) ? $hopper->serve($organization, $after, $campaignIds, $this) : $this->scan($organization, $after, $campaignIds);

        return $lead === null ? null : (object) ['id' => $lead->id, 'number' => $lead->number];
    }

    /** First eligible lead after the cursor, optionally within one list. Recycle rules apply. */
    public function scan(int $organization, int $after, ?array $campaignIds, ?int $list = null): ?object
    {
        $recycle = app(\App\Modules\DialPolicy\LeadRecycle::class);
        // Skip leads that a recycle rule says must wait or have used their attempts.
        for ($tries = 0; $tries < 200; $tries++) {
            $lead = $this->candidate($organization, $after, $campaignIds, null, $list);
            if ($lead === null || $recycle->allows($organization, (string) $lead->number)) {
                return $lead;
            }
            $after = (int) $lead->id;
        }

        return null;
    }

    /** Current checks for one specific lead; null when it is no longer eligible for this member. */
    public function recheck(int $organization, int $lead, ?array $campaignIds): ?object
    {
        $found = $this->candidate($organization, $lead - 1, $campaignIds, $lead);

        return $found !== null && app(\App\Modules\DialPolicy\LeadRecycle::class)->allows($organization, (string) $found->number) ? $found : null;
    }

    private function candidate(int $organization, int $after, ?array $campaignIds, ?int $only = null, ?int $list = null): ?object
    {
        return $this->eligible($organization, $campaignIds)
            ->when($only !== null, fn ($query) => $query->where('id', $only), fn ($query) => $query->where('id', '>', $after))
            ->when($list !== null, fn ($query) => $query->where('list_id', $list))
            ->orderBy('id')->first(['id', 'number', 'list_id']);
    }

    /**
     * Every contact a rehearsal may use right now, with the same consent, suppression, list and number-ownership checks as
     * candidate(). The lead queue orders and filters this pool by the campaign's VICIdial settings.
     *
     * @param list<int>|null $campaignIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    public function pool(int $organization, ?array $campaignIds, int $limit = 5000): \Illuminate\Support\Collection
    {
        return $this->eligible($organization, $campaignIds)->orderBy('id')->limit($limit)->get(['id', 'number', 'subject_ref']);
    }

    private function eligible(int $organization, ?array $campaignIds): \Illuminate\Database\Query\Builder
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
            ->select('r.id', 'r.subject_ref', 'r.list_id')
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
            ->select('id', 'subject_ref', 'list_id', 'rehearsal', 'campaign_visible')
            ->selectRaw("CASE WHEN length(digits) = 10 THEN '1' || digits ELSE digits END AS number");

        // Multiple lists can contain the same phone. If its owner is ambiguous, skip it entirely.
        $numbers = DB::query()->fromSub($normalized, 'phones')->groupBy('number')
            ->havingRaw('count(DISTINCT subject_ref) = 1')
            ->selectRaw('number, min(subject_ref) AS subject_ref, min(list_id) FILTER (WHERE rehearsal AND campaign_visible) AS list_id, min(id) FILTER (WHERE rehearsal AND campaign_visible) AS id');

        $now = now();
        $consent = Consent::query()->selectRaw("revoked_at IS NULL AND expires_at > ? AND evidence_ref <> ''", [$now])
            ->where('organization_id', $organization)->whereColumn('subject_ref', 'candidate.subject_ref')
            ->where('scope', 'outbound')->where('granted_at', '<=', $now)
            ->orderByDesc('granted_at')->orderByDesc('id')->limit(1);
        $blocked = ContactEligibility::activeSuppressions($organization)->select('subject_ref');
        $blacklist = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'blacklist')
            ->whereColumn('fields->subject_ref', 'candidate.subject_ref');

        $phones = array_keys(\App\Modules\Compliance\DncNumbers::blacklisted($organization));   // blacklisted phone numbers

        return DB::query()->fromSub($numbers, 'candidate')->whereNotNull('id')
            ->whereNotIn('subject_ref', $blocked)->whereNotExists($blacklist->toBase())
            ->when($phones !== [], fn ($query) => $query->whereNotIn('number', $phones))
            ->where($consent->toBase(), '=', true);
    }
}
