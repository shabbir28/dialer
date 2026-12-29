<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Campaigns\UnassignedDids;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Changes the inbound and outbound number of one person: the inbound number rings the person's extension, the outbound number is the
 * extension's caller ID. A number must be free (or already this person's); a new one typed here joins the inventory, like on the Add form.
 * A number given up is released, so it can be given to somebody else.
 */
final class UserDidChange
{
    public function __construct(private readonly UnassignedDids $inventory) {}

    /**
     * @param array{inbound_did?: string|null, outbound_did?: string|null} $values null or empty clears a number; a missing key leaves it as it is
     * @return array{inbound: list<string>, outbound: string|null}
     */
    public function change(Request $request, int $organization, User $target, array $values): array
    {
        $actor = $request->user();
        Gate::forUser($actor)->authorize('update', $target);
        abort_unless($actor->hasPermission('carriers.manage', $organization) || $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION, $organization) || $actor->isSuperAdmin(), 403);
        DirectoryAccess::scope($actor, $organization, $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage', true);

        return DB::transaction(function () use ($request, $organization, $target, $values, $actor): array {
            $profile = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->assigned_user_id', $target->id)
                ->lockForUpdate()->first();
            if ($profile === null) {
                throw ValidationException::withMessages(['inbound_did' => ['This person has no extension yet. Give an extension first, then set the numbers.']]);
            }
            $wanted = [];
            foreach (['inbound_did', 'outbound_did'] as $key) {
                if (! array_key_exists($key, $values)) {
                    continue;
                }
                $raw = trim((string) $values[$key]);
                $national = $raw === '' ? '' : SoftphoneDids::national($raw);
                if ($raw !== '' && $national === '') {
                    throw ValidationException::withMessages([$key => ['Enter a phone number of 7 to 15 digits.']]);
                }
                $wanted[$key] = $national;
            }
            $current = $this->current($organization, $profile);
            $free = collect($this->inventory->list($organization));
            // A number typed here that is not in the inventory yet joins it (approved); one somebody else uses is refused.
            foreach ($wanted as $key => $national) {
                $mine = in_array($national, $current['inbound'], true) || $national === $current['outbound'];
                if ($national === '' || $mine || $free->firstWhere('number', $national) !== null) {
                    continue;
                }
                if ($this->inventory->known($organization, $national) || isset($this->inventory->used($organization)[$national])) {
                    throw ValidationException::withMessages([$key => ['This number is already used by '.$this->inventory->holder($organization, $national).'. Choose a free number.']]);
                }
                abort_unless($actor->hasPermission('inbound.manage', $organization) || $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION, $organization) || $actor->isSuperAdmin(), 403);
                $free->push($this->inventory->register($organization, $national, $actor->id));
            }

            if (array_key_exists('outbound_did', $wanted) && $wanted['outbound_did'] !== ($current['outbound'] ?? '')) {
                $profile->fields = [...$profile->fields, 'caller_id' => $wanted['outbound_did']];
                $profile->version++;
                $profile->save();
                AuditTrail::record($request, 'configuration.extension-profiles.updated', 'organization:'.$organization, $profile->id);
            }
            if (array_key_exists('inbound_did', $wanted) && $wanted['inbound_did'] !== ($current['inbound'][0] ?? '')) {
                // The old primary number is released: it no longer rings this extension.
                if (isset($current['inbound'][0])) {
                    $this->release($request, $organization, $profile, $current['inbound'][0]);
                }
                if ($wanted['inbound_did'] !== '') {
                    $this->route($request, $organization, $profile, $wanted['inbound_did'], $free->firstWhere('number', $wanted['inbound_did']));
                }
            }

            return $this->current($organization, $profile->refresh());
        }, 3);
    }

    /** @return array{inbound: list<string>, outbound: string|null} */
    private function current(int $organization, ConfigurationRecord $profile): array
    {
        $outbound = SoftphoneDids::national((string) ($profile->fields['caller_id'] ?? ''));
        $inbound = [];
        foreach ($this->routes($organization, $profile) as $number => $unused) {
            $inbound[] = (string) $number;
        }

        return ['inbound' => $inbound, 'outbound' => $outbound === '' ? null : $outbound];
    }

    /** @return array<string, ConfigurationRecord> national number => the route record that rings this extension */
    private function routes(int $organization, ConfigurationRecord $profile): array
    {
        $rows = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')->where('fields->route_type', 'extension')->where('fields->route_id', $profile->id)->orderBy('id')->get()
            ->filter(fn (ConfigurationRecord $row): bool => ($row->fields['active'] ?? true) !== false);
        $codes = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->whereIn('id', $rows->pluck('name')->map(fn ($id): int => (int) $id)->all())->pluck('code', 'id');
        $found = [];
        foreach ($rows as $row) {
            $national = SoftphoneDids::national(substr((string) ($codes[(int) $row->name] ?? ''), 4));
            if ($national !== '') {
                $found[$national] = $row;
            }
        }

        return $found;
    }

    private function release(Request $request, int $organization, ConfigurationRecord $profile, string $national): void
    {
        $row = $this->routes($organization, $profile)[$national] ?? null;
        if ($row === null) {
            return;
        }
        $fields = $row->fields;
        unset($fields['route_type'], $fields['route_id']);
        $row->fields = [...$fields, 'active' => false];
        $row->version = ($row->version ?? 0) + 1;
        $row->save();
        AuditTrail::record($request, 'configuration.did-preferences.updated', 'organization:'.$organization, (int) $row->name);
    }

    private function route(Request $request, int $organization, ConfigurationRecord $profile, string $national, ?array $entry): void
    {
        if ($entry === null) {
            // The number is this person's own caller ID: it is in the inventory already, so find its entry there.
            $row = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')->get(['id', 'code'])
                ->first(fn ($d): bool => SoftphoneDids::national(substr((string) $d->code, 4)) === $national);
            if ($row === null) {
                throw ValidationException::withMessages(['inbound_did' => ['This number is not in the DID inventory.']]);
            }
            $entry = ['destination_id' => (int) $row->id, 'display' => SoftphoneDids::display($national)];
        }
        $preference = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')->where('name', (string) $entry['destination_id'])->first()
            ?? (new ConfigurationRecord())->forceFill(['organization_id' => $organization, 'kind' => 'did-preferences', 'name' => (string) $entry['destination_id']]);
        $preference->fields = [...($preference->exists ? $preference->fields : []), 'active' => true, 'route_type' => 'extension', 'route_id' => $profile->id, 'description' => $entry['display']];
        $preference->version = ($preference->version ?? 0) + 1;
        $preference->save();
        AuditTrail::record($request, 'configuration.did-preferences.updated', 'organization:'.$organization, $entry['destination_id']);
    }
}
