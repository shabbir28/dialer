<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What a user group points at: its campaign, its inbound numbers and how incoming calls pick an agent. */
final class TeamAssignments
{
    /** Stored choice => what it means. Applying it belongs to the dialer; this application only records it. */
    public const ROUTING = [
        'longest_idle' => 'Longest waiting first: the free agent who has waited the longest gets the call',
        'best_performance' => 'Best performance first: the agent with the highest connect rate gets the call',
        'fewest_calls' => 'Fewest calls first: the agent with the fewest calls today gets the call',
        'round_robin' => 'Round robin: agents take turns',
        'random' => 'Random: any free agent',
    ];

    /** Rejects a campaign of another organization, an unknown or unapproved number, and a number another group already holds. */
    public static function check(int $organization, array $data, ?int $teamId): void
    {
        if (isset($data['campaign_id']) && !DB::table('campaigns')->where('organization_id', $organization)->where('id', $data['campaign_id'])->exists()) {
            throw ValidationException::withMessages(['campaign_id' => ['Choose a campaign of this organization.']]);
        }
        $ids = $data['did_ids'] ?? [];
        if ($ids === []) {
            return;
        }
        $found = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')
            ->whereIn('id', $ids)->pluck('id')->all();
        if (count($found) !== count($ids)) {
            throw ValidationException::withMessages(['did_ids' => ['Choose approved numbers of this organization.']]);
        }
        $taken = DB::table('organization_teams')->where('organization_id', $organization)
            ->when($teamId !== null, fn ($query) => $query->where('id', '!=', $teamId))
            ->where(function ($query) use ($ids): void {
                foreach ($ids as $id) {
                    $query->orWhereRaw('did_ids @> ?::jsonb', [json_encode([$id])]);
                }
            })->first(['name']);
        if ($taken !== null) {
            throw ValidationException::withMessages(['did_ids' => ['A number can belong to one group only; it is already in "'.$taken->name.'".']]);
        }
    }

    /** The team as the API shows it: the numbers resolved to name first, then the number. */
    public static function present(array $team, array $dids): array
    {
        $team['dids'] = array_values(array_filter(array_map(
            static fn (int $id): ?array => $dids[$id] ?? null,
            array_map('intval', (array) ($team['did_ids'] ?? [])),
        )));

        return $team;
    }

    /** @return array<int, array{id: int, name: string, number: string}> every approved number of the organization */
    public static function numbers(int $organization): array
    {
        $rows = [];
        foreach (DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'code']) as $row) {
            $rows[(int) $row->id] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'number' => substr((string) $row->code, 4)];
        }

        return $rows;
    }
}
