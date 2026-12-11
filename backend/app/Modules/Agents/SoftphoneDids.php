<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The numbers shown on a softphone. An agent sees the numbers assigned to their own extension (and the extension's own
 * caller ID); a super admin sees every approved inbound number of the workspace and picks which one customers see on
 * outbound calls. The pick is remembered per member and workspace, and only ever one of the numbers they are shown.
 */
final class SoftphoneDids
{
    /**
     * Each number says what it is: an `inbound` number (customers call it; `routes_to` says who answers) or the
     * extension's own `extension` caller ID (shown to customers on outbound calls only).
     *
     * @return list<array{number: string, display: string, label: string, kind: string, routes_to: string}>
     */
    public function available(int $organization, User $actor, ?ConfigurationRecord $line): array
    {
        $destinations = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')
            ->where('status', 'approved')->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']);
        $preferences = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')
            ->whereIn('name', $destinations->pluck('id')->map(strval(...))->all())->get()->keyBy('name');
        $extensions = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get()
            ->mapWithKeys(fn (ConfigurationRecord $row): array => [$row->id => (string) ($row->fields['number'] ?? '')]);
        $found = [];
        foreach ($destinations as $destination) {
            $fields = $preferences->get((string) $destination->id)?->fields ?? [];
            $national = self::national(substr((string) $destination->code, 4));
            $mine = $line !== null && ($fields['route_type'] ?? null) === 'extension' && ($fields['route_id'] ?? null) === $line->id
                && ($fields['active'] ?? true) !== false;
            if ($national !== '' && ($actor->isSuperAdmin() || $mine)) {
                $label = (string) ($fields['description'] ?? $destination->name);
                $found[$national] ??= ['number' => $national, 'display' => self::display($national),
                    // A label that only repeats the number says nothing, so it is left out.
                    'label' => self::national($label) === $national ? '' : $label, 'kind' => 'inbound',
                    'routes_to' => match ($fields['route_type'] ?? null) {
                        'extension' => ($extensions[$fields['route_id'] ?? 0] ?? '') !== '' ? 'Extension '.$extensions[$fields['route_id']] : 'Not assigned',
                        'webhook' => 'Programmable voice', 'queue' => 'Queue', 'ivr' => 'IVR menu', 'voicemail' => 'Voicemail',
                        'conference' => 'Conference', 'time-condition' => 'Time condition', default => 'Not assigned',
                    }];
            }
        }
        $own = $line === null ? '' : self::national((string) ($line->fields['caller_id'] ?? ''));
        if ($own !== '' && !isset($found[$own])) {
            $found[$own] = ['number' => $own, 'display' => self::display($own), 'label' => '', 'kind' => 'extension', 'routes_to' => 'Extension '.$line->fields['number']];
        }

        return array_values($found);
    }

    /** The number customers see on this member's outbound calls, digits only; empty when none applies. */
    public function selected(int $organization, User $actor, ?ConfigurationRecord $line): string
    {
        $available = array_column($this->available($organization, $actor, $line), 'number');
        $picked = (string) Cache::get($this->key($organization, $actor), '');
        if ($picked !== '' && in_array($picked, $available, true)) {
            return $picked;
        }
        $own = $line === null ? '' : self::national((string) ($line->fields['caller_id'] ?? ''));

        return in_array($own, $available, true) ? $own : ($available[0] ?? '');
    }

    /** The number this member picked themselves, if it is still one they may use; empty otherwise. */
    public function picked(int $organization, User $actor, ?ConfigurationRecord $line): string
    {
        $picked = (string) Cache::get($this->key($organization, $actor), '');

        return $picked !== '' && in_array($picked, array_column($this->available($organization, $actor, $line), 'number'), true) ? $picked : '';
    }

    /** @return bool false when the number is not one this member may use */
    public function select(int $organization, User $actor, ?ConfigurationRecord $line, string $number): bool
    {
        $number = self::national($number);
        if (!in_array($number, array_column($this->available($organization, $actor, $line), 'number'), true)) {
            return false;
        }
        Cache::forever($this->key($organization, $actor), $number);

        return true;
    }

    /** Digits without a leading 1 country code or +. */
    public static function national(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1 ? $digits : '';
    }

    public static function display(string $national): string
    {
        return strlen($national) === 10 ? '+1 '.substr($national, 0, 3).' '.substr($national, 3, 3).' '.substr($national, 6) : '+'.$national;
    }

    private function key(int $organization, User $actor): string
    {
        return 'softphone:did:'.$organization.':'.$actor->getKey();
    }
}
