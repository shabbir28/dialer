<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Agents\SoftphoneAutoLead;
use Illuminate\Support\Facades\DB;

/**
 * The hopper: an ordered snapshot of the leads Active mode will offer next. It is built from the same eligibility
 * checks as live selection (consent, suppression, blacklist, recycle rules) and ordered by the list mix, but every
 * offer re-checks the lead for the member asking, so a snapshot can never make an ineligible lead dialable.
 */
final class Hopper
{
    public function settings(int $organization): array
    {
        $row = DB::table('hopper_settings')->where('organization_id', $organization)->first();

        return ['enabled' => (bool) ($row->enabled ?? false), 'size' => (int) ($row->size ?? 100), 'filled_at' => $row->filled_at ?? null];
    }

    public function enabled(int $organization): bool
    {
        return $this->settings($organization)['enabled'];
    }

    /** Rebuild the queue. Returns the number of leads loaded. */
    public function fill(int $organization, SoftphoneAutoLead $leads): int
    {
        $size = $this->settings($organization)['size'];
        $mix = DB::table('list_mix_entries')->where('organization_id', $organization)->orderBy('list_id')->pluck('weight', 'list_id')->all();
        $queue = [];
        if ($mix === []) {
            $after = 0;
            while (count($queue) < $size && ($lead = $leads->scan($organization, $after, null)) !== null) {
                $queue[] = [(int) $lead->id, (int) $lead->list_id];
                $after = (int) $lead->id;
            }
        } else {
            $pools = [];
            foreach ($mix as $list => $weight) {
                $after = 0;
                $pools[(int) $list] = [];
                while (count($pools[(int) $list]) < $size && ($lead = $leads->scan($organization, $after, null, (int) $list)) !== null) {
                    $pools[(int) $list][] = (int) $lead->id;
                    $after = (int) $lead->id;
                }
            }
            // Weighted round robin: each pass takes `weight` leads from every list that still has some.
            while (count($queue) < $size && array_filter($pools) !== []) {
                foreach ($mix as $list => $weight) {
                    for ($i = 0; $i < $weight && $pools[(int) $list] !== [] && count($queue) < $size; $i++) {
                        $queue[] = [array_shift($pools[(int) $list]), (int) $list];
                    }
                }
            }
        }
        DB::transaction(function () use ($organization, $queue): void {
            DB::table('lead_hopper_entries')->where('organization_id', $organization)->delete();
            $rows = [];
            foreach ($queue as $index => [$lead, $list]) {
                $rows[] = ['organization_id' => $organization, 'lead_id' => $lead, 'list_id' => $list, 'seq' => $index + 1, 'loaded_at' => now()];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('lead_hopper_entries')->insert($chunk);
            }
            DB::table('hopper_settings')->updateOrInsert(['organization_id' => $organization], ['filled_at' => now(), 'updated_at' => now()]);
        });

        return count($queue);
    }

    /** The next queued lead after the cursor that is still eligible for this member; an empty hopper is filled first. */
    public function serve(int $organization, int $after, ?array $campaignIds, SoftphoneAutoLead $leads): ?object
    {
        if (! DB::table('lead_hopper_entries')->where('organization_id', $organization)->exists()) {
            $this->fill($organization, $leads);
        }
        $cursor = (int) (DB::table('lead_hopper_entries')->where('organization_id', $organization)->where('lead_id', $after)->value('seq') ?? 0);
        $entries = DB::table('lead_hopper_entries')->where('organization_id', $organization)->where('seq', '>', $cursor)->orderBy('seq')->limit(200)->get(['lead_id']);
        foreach ($entries as $entry) {
            $lead = $leads->recheck($organization, (int) $entry->lead_id, $campaignIds);
            if ($lead !== null) {
                return $lead;
            }
        }

        return null;
    }
}
