<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use Illuminate\Support\Facades\DB;

/**
 * A campaign's VICIdial statuses become the softphone wrap-up dispositions of that campaign. Each agent-selectable
 * status is kept as a disposition record (code, name, flags and the hot key as its keyboard shortcut); a status that is
 * removed or no longer selectable loses its record. Dispositions created on the Dispositions page are left alone.
 */
final class CampaignStatusSync
{
    /**
     * @param  array<string, mixed>  $before  the campaign options before this save (empty for a new campaign)
     * @param  array<string, mixed>  $after   the campaign options being saved
     */
    public function sync(int $organization, int $campaign, array $before, array $after): void
    {
        $this->apply($organization, $campaign, $before, $after, []);
    }

    /**
     * A status group of the Admin screens changed: the campaigns that use it get its statuses as dispositions again.
     *
     * @param list<string> $oldStatuses the status codes the group had before this change (so removed ones are dropped)
     */
    public function resyncGroup(int $organization, string $group, array $oldStatuses): void
    {
        $rows = DB::table('campaigns as c')
            ->join('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereNull('c.archived_at')->get(['c.id', 'o.options']);
        foreach ($rows as $row) {
            $options = json_decode((string) $row->options, true) ?: [];
            if (($options['vicidial']['status_group_id'] ?? '') === $group) {
                $this->apply($organization, (int) $row->id, $options, $options, $oldStatuses);
            }
        }
    }

    /** @return list<array<string, string>> the statuses of a status group (lines "STATUS,Description,Selectable Y/N") */
    public function groupStatuses(int $organization, string $group): array
    {
        $json = $group === '' ? null : DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'status_group')->where('code', $group)->value('settings');
        $out = [];
        foreach (preg_split('/\R/', (string) (json_decode((string) $json, true)['statuses'] ?? '')) ?: [] as $line) {
            $cells = array_map('trim', explode(',', $line));
            if (preg_match('/^[A-Za-z0-9_-]{1,6}$/D', $cells[0] ?? '') !== 1) {
                continue;
            }
            $out[] = ['status' => $cells[0], 'status_name' => $cells[1] ?? $cells[0], 'selectable' => strtoupper($cells[2] ?? 'Y') === 'N' ? 'N' : 'Y'];
        }

        return $out;
    }

    /** @param list<string> $extraManaged */
    private function apply(int $organization, int $campaign, array $before, array $after, array $extraManaged): void
    {
        $groupNow = $this->groupStatuses($organization, (string) ($after['vicidial']['status_group_id'] ?? ''));
        $groupBefore = $this->groupStatuses($organization, (string) ($before['vicidial']['status_group_id'] ?? ''));
        if (! isset($after['vicidial_tables']) && ! isset($before['vicidial_tables']) && $groupNow === [] && $groupBefore === [] && $extraManaged === []) {
            return;
        }
        // The campaign's own statuses win over a status group's with the same code.
        $own = $after['vicidial_tables']['statuses'] ?? [];
        $ownCodes = array_map(fn (array $s): string => strtoupper((string) $s['status']), $own);
        $statuses = [...$own, ...array_values(array_filter($groupNow, fn (array $s): bool => ! in_array(strtoupper($s['status']), $ownCodes, true)))];
        $hotkeys = collect($after['vicidial_tables']['hotkeys'] ?? [])->mapWithKeys(fn (array $row): array => [strtoupper((string) $row['status']) => (string) $row['hotkey']]);
        $wanted = [];
        foreach (array_values($statuses) as $position => $status) {
            if (($status['selectable'] ?? 'Y') !== 'Y') {
                continue;
            }
            $code = (string) $status['status'];
            $wanted[strtoupper($code)] = ['name' => mb_substr((string) $status['status_name'], 0, 100), 'fields' => $this->fields($status, $campaign, $position + 1, $hotkeys[strtoupper($code)] ?? null)];
        }
        // Only codes this sync has managed (listed now or before, in the campaign or its status group) are touched.
        $managed = collect([...($before['vicidial_tables']['statuses'] ?? []), ...$statuses, ...$groupBefore])->map(fn (array $s): string => strtoupper((string) $s['status']))
            ->merge(array_map('strtoupper', $extraManaged))->unique()->all();
        $records = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'disposition-codes')
            ->whereNull('deleted_at')->whereRaw("(fields->>'campaign_id')::bigint = ?", [$campaign])->lockForUpdate()->get();
        foreach ($records as $record) {
            $code = strtoupper((string) (json_decode($record->fields, true)['code'] ?? ''));
            if (! in_array($code, $managed, true)) {
                continue;
            }
            if (isset($wanted[$code])) {
                DB::table('configuration_records')->where('id', $record->id)->update(['name' => $wanted[$code]['name'],
                    'fields' => json_encode($wanted[$code]['fields'], JSON_THROW_ON_ERROR), 'version' => $record->version + 1, 'updated_at' => now()]);
                unset($wanted[$code]);
            } else {
                DB::table('configuration_records')->where('id', $record->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ($wanted as $item) {
            DB::table('configuration_records')->insert(['organization_id' => $organization, 'kind' => 'disposition-codes', 'name' => $item['name'],
                'fields' => json_encode($item['fields'], JSON_THROW_ON_ERROR), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @param array<string, mixed> $status */
    private function fields(array $status, int $campaign, int $position, ?string $hotkey): array
    {
        $yes = fn (string $key): string => ($status[$key] ?? 'N') === 'Y' ? 'Yes' : 'No';
        $category = match (true) {
            ($status['sale'] ?? 'N') === 'Y' => 'Sale',
            ($status['dnc'] ?? 'N') === 'Y' => 'Do not call',
            ($status['scheduled_callback'] ?? 'N') === 'Y' => 'Callback',
            ($status['customer_contact'] ?? 'N') === 'Y' || ($status['human_answered'] ?? 'N') === 'Y' || ($status['not_interested'] ?? 'N') === 'Y' => 'Contact',
            ($status['answering_machine'] ?? 'N') === 'Y' || ($status['unworkable'] ?? 'N') === 'Y' => 'No contact',
            default => 'Other',
        };

        return array_filter([
            'code' => (string) $status['status'], 'category' => $category, 'position' => min(999, $position), 'shortcut' => $hotkey,
            'campaign_id' => $campaign, 'finished' => $yes('completed'), 'sale' => $yes('sale'), 'answered' => $yes('human_answered'),
            'contact' => $yes('customer_contact'), 'machine' => $yes('answering_machine'), 'declined' => $yes('not_interested'),
            'unworkable' => $yes('unworkable'), 'callback' => $yes('scheduled_callback'),
        ], fn ($value) => $value !== null);
    }
}
