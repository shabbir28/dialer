<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Agents\SoftphoneDids;
use Illuminate\Support\Facades\DB;

/** Area-code caller ID: show a customer a local number. Only numbers the workspace owns can be used. */
final class AreaCodeCallerId
{
    /** National digits of the number to show for this destination, or null when no active rule applies. */
    public function for(int $organization, string $destination): ?string
    {
        $national = SoftphoneDids::national($destination);
        if (strlen($national) !== 10) {
            return null;
        }
        $callerId = DB::table('areacode_caller_ids')->where('organization_id', $organization)->whereNull('archived_at')->where('active', true)
            ->where('areacode', substr($national, 0, 3))->value('caller_id');
        // A rule is only honoured while its number is still an approved inbound number of the workspace.
        return $callerId !== null && in_array($callerId, $this->owned($organization), true) ? $callerId : null;
    }

    /** @return list<string> */
    public function owned(int $organization): array
    {
        return DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')
            ->pluck('code')->map(fn ($code): string => SoftphoneDids::national(substr((string) $code, 4)))->filter()->values()->all();
    }
}
