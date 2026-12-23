<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Workspace\ConfigurationRecord;

/**
 * Gives back everything a user held on the phone side when the account is deleted: the extension is free again for the next
 * user, its outbound number (caller ID) is no longer used, and the inbound numbers that rang it stop being routed. The numbers
 * stay in the DID inventory, so they can be given to someone else at once.
 */
final class ReleaseUserLines
{
    /** @param int|null $user null releases the lines of every deleted account (used once to clean up older deletions) */
    public static function forUser(?int $user): int
    {
        $query = ConfigurationRecord::where('kind', 'extension-profiles')->whereNotNull('fields->assigned_user_id');
        if ($user !== null) {
            $query->where('fields->assigned_user_id', $user);
        }
        $released = 0;
        foreach ($query->lockForUpdate()->get() as $line) {
            $owner = (int) ($line->fields['assigned_user_id'] ?? 0);
            if ($user === null && ! \Illuminate\Support\Facades\DB::table('users')->where('id', $owner)->whereNotNull('deleted_at')->exists()) {
                continue;
            }
            // Inbound: numbers routed to this extension are no longer routed anywhere.
            foreach (ConfigurationRecord::where('organization_id', $line->organization_id)->where('kind', 'did-preferences')->get() as $route) {
                if (($route->fields['route_type'] ?? null) === 'extension' && (int) ($route->fields['route_id'] ?? 0) === (int) $line->id) {
                    $fields = $route->fields;
                    unset($fields['route_type'], $fields['route_id']);
                    $fields['active'] = false;
                    $route->fields = $fields;
                    $route->version = ($route->version ?? 0) + 1;
                    $route->save();
                }
            }
            // Outbound: the caller ID goes back to the inventory; the extension is unassigned.
            $fields = $line->fields;
            unset($fields['assigned_user_id'], $fields['caller_id']);
            $line->fields = $fields;
            $line->version++;
            $line->save();
            $released++;
        }

        return $released;
    }
}
