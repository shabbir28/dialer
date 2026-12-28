<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * Finds out when a number an agent wants to transfer to is one of this workspace's own inbound numbers that rings an extension.
 * Sending such a call out through the carrier would only make it come back in, so the transfer goes straight to that extension.
 */
final class OwnNumbers
{
    /** The extension an inbound number of this workspace rings, or null when the number is not one of ours (or does not ring an extension). */
    public static function extensionFor(int $organization, string $number): ?string
    {
        $national = SoftphoneDids::national($number);
        if ($national === '') {
            return null;
        }
        foreach (DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')->get(['id', 'code']) as $destination) {
            if (SoftphoneDids::national(substr((string) $destination->code, 4)) !== $national) {
                continue;
            }
            $route = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')->where('name', (string) $destination->id)->first();
            if ($route === null || ($route->fields['route_type'] ?? null) !== 'extension' || ($route->fields['active'] ?? true) === false || ! is_int($route->fields['route_id'] ?? null)) {
                continue;
            }
            $extension = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
                ->where('fields->status', 'Active')->find($route->fields['route_id']);
            $number = (string) ($extension?->fields['number'] ?? '');
            if (preg_match('/^[0-9]{2,8}$/D', $number) === 1) {
                return $number;
            }
        }

        return null;
    }
}
