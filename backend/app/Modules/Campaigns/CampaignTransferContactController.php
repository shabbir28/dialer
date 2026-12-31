<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\IdentityInput;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Named numbers a campaign or user group transfers calls to: the Transfer page's "Add transfer". Saving replaces the whole
 * list of that campaign or user group. Only campaigns the editor can see may be read or changed.
 */
final class CampaignTransferContactController
{
    public const MAX = 50;
    private const PRESET_BASE = 4294967296;

    public function __construct(private readonly DirectoryAccess $directory, private readonly CampaignAccess $access) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        abort_unless($request->user()->hasPermission('identity.users.read'), 403);
        DirectoryAccess::scope($request->user(), $organization);
        IdentityInput::read($request, []);
        $rows = $this->access->scope(DB::table('campaign_transfer_contacts')->where('organization_id', $organization), $request->user(), $organization, 'campaign_id')
            ->orderBy('campaign_id')->orderBy('position')->orderBy('id')->limit(5000)->get(['campaign_id', 'name', 'number']);

        return ApiResponse::success($request, $rows->map(fn ($row): array => [
            'campaign_id' => (int) $row->campaign_id, 'name' => (string) $row->name, 'number' => (string) $row->number,
        ])->all());
    }

    public function update(Request $request, int $organization, int $source): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('identity.users.manage') || $user->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
        $input = IdentityInput::read($request, [
            'contacts' => ['present', 'array', 'list', 'max:'.self::MAX],
            'contacts.*' => ['required', 'array:name,number'],
            'contacts.*.name' => ['required', 'string', 'max:60', 'regex:/\\S/'],
            'contacts.*.number' => ['required', 'string', 'regex:/^\\+?[0-9]{7,20}$/D'],
        ]);
        $contacts = array_map(fn (array $row): array => ['name' => trim((string) $row['name']), 'number' => (string) $row['number']], $input['contacts']);
        if (count(array_unique(array_column($contacts, 'number'))) !== count($contacts)) {
            throw ValidationException::withMessages(['contacts' => ['Each number can be added once.']]);
        }
        $mode = $user->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage';
        $this->directory->change($request, $organization, $mode, 'campaign.transfer_contacts.set', function () use ($request, $organization, $source, $contacts): array {
            $live = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->where('id', $source)->exists();
            if (! $live || ! $this->access->allows($request->user(), $organization, $source)) {
                throw ValidationException::withMessages(['contacts' => ['Choose an active campaign in this organization that you can access.']]);
            }
            DB::table('campaign_transfer_contacts')->where('organization_id', $organization)->where('campaign_id', $source)->delete();
            $now = now();
            DB::table('campaign_transfer_contacts')->insert(array_map(fn (array $row, int $position): array => [
                'organization_id' => $organization, 'campaign_id' => $source, 'name' => $row['name'], 'number' => $row['number'],
                'position' => $position, 'created_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now,
            ], $contacts, array_keys($contacts)));

            return ['id' => $source, 'count' => count($contacts)];
        });

        return ApiResponse::success($request, ['campaign_id' => $source, 'contacts' => $contacts]);
    }

    /**
     * The named numbers a member's transfer panel offers: those of the member's user groups first, then of their campaigns.
     * The agent is shown the name only; the number stays on the server (see numberFor).
     *
     * @return list<array{id: int, name: string, number: string, hide: bool}>
     */
    public static function forMember(int $organization, int $userId): array
    {
        $mine = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('a.user_id', $userId)->whereNull('c.archived_at')->get(['c.id', 'c.parent_id']);
        $groups = $mine->filter(fn ($row): bool => $row->parent_id !== null)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $campaigns = $mine->map(fn ($row): int => (int) ($row->parent_id ?? $row->id))->unique()->values()->all();
        $ids = array_values(array_unique([...$groups, ...$campaigns]));
        if ($ids === []) {
            return [];
        }
        $rank = array_flip($ids);
        $rows = DB::table('campaign_transfer_contacts')->where('organization_id', $organization)->whereIn('campaign_id', $ids)
            ->orderBy('position')->orderBy('id')->get(['id', 'campaign_id', 'name', 'number'])
            ->sortBy(fn ($row): int => $rank[(int) $row->campaign_id] ?? PHP_INT_MAX)->values();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->number] ??= ['id' => (int) $row->id, 'name' => (string) $row->name, 'number' => (string) $row->number, 'hide' => true];
        }
        // The campaign's Presets screen (name, number, "Hide number" Y/N) adds to the same list, after the named numbers.
        foreach (self::presets($organization, $ids, self::switchedOff($organization, $mine)) as $row) {
            $out[$row['number']] ??= $row;
        }

        return array_values($out);
    }

    /**
     * A campaign's presets belong to all its user groups, and a user group can switch some off (its Presets screen keeps them under
     * "presets_off"). A member's campaign preset is left out when every user group of that campaign the member works in has it off.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $mine  the member's assignments (id, parent_id)
     * @return array<int, array<string, true>>
     */
    private static function switchedOff(int $organization, \Illuminate\Support\Collection $mine): array
    {
        $groups = $mine->filter(fn ($row): bool => $row->parent_id !== null)->values();
        if ($groups->isEmpty()) {
            return [];
        }
        $options = DB::table('campaigns as c')
            ->leftJoin('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereIn('c.id', $groups->pluck('id')->all())->pluck('o.options', 'c.id');
        $count = [];
        $named = [];
        foreach ($groups as $group) {
            $parent = (int) $group->parent_id;
            $count[$parent] = ($count[$parent] ?? 0) + 1;
            $saved = json_decode((string) ($options[$group->id] ?? ''), true);
            foreach ((is_array($saved) ? ($saved['vicidial_tables']['presets_off'] ?? []) : []) as $row) {
                $name = strtoupper(trim((string) ($row['preset_name'] ?? '')));
                if ($name !== '') {
                    $named[$parent][$name] = ($named[$parent][$name] ?? 0) + 1;
                }
            }
        }
        $off = [];
        foreach ($named as $parent => $names) {
            foreach ($names as $name => $groupsOff) {
                if ($groupsOff >= $count[$parent]) {
                    $off[$parent][(string) $name] = true;
                }
            }
        }

        return $off;
    }

    /**
     * The presets of the Presets screen for these campaigns or user groups, in the order given. A preset has no row of its own,
     * so its id is a number above 2^32 (never a row id) made from its campaign and name (the name is unique in a campaign).
     *
     * @param  list<int>  $ids
     * @param  array<int, array<string, true>>  $off  upper-case preset names a campaign's presets are switched off by, per campaign id
     * @return list<array{id: int, name: string, number: string, hide: bool}>
     */
    private static function presets(int $organization, array $ids, array $off = []): array
    {
        $options = DB::table('campaigns as c')
            ->leftJoin('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereIn('c.id', $ids)->pluck('o.options', 'c.id');
        $out = [];
        foreach ($ids as $campaign) {
            $saved = json_decode((string) ($options[$campaign] ?? ''), true);
            foreach ((is_array($saved) ? ($saved['vicidial_tables']['presets'] ?? []) : []) as $preset) {
                $name = trim((string) ($preset['preset_name'] ?? ''));
                // Any way of writing a number is accepted ("(205) 947-8503", "+1 205-947-8503"): only its digits, * and # are dialed.
                $number = (string) preg_replace('/[^0-9*#]/', '', (string) ($preset['preset_number'] ?? ''));
                if ($name === '' || preg_match('/^[0-9*#]{3,50}$/', $number) !== 1 || isset($off[$campaign][strtoupper($name)])) {
                    continue;
                }
                $out[] = ['id' => self::PRESET_BASE + crc32($campaign.'|'.strtoupper($name)), 'name' => $name, 'number' => $number,
                    'hide' => strtoupper((string) ($preset['preset_hide_number'] ?? 'N')) === 'Y'];
            }
        }

        return $out;
    }

    /** @return array{id: int, name: string, number: string}|null One of the member's own named numbers, chosen by its id. */
    public static function numberFor(int $organization, int $userId, int $id): ?array
    {
        foreach (self::forMember($organization, $userId) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }
}
