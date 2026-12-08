<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DatabaseVoiceCatalog implements VoiceCatalog
{
    public function route(string $dialed): ?VoiceRoute
    {
        $digits = preg_replace('/\D/', '', $dialed) ?? '';
        $national = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
        if (preg_match('/^[0-9]{7,15}$/D', $national) !== 1) {
            return null;
        }
        $rows = DB::table('inbound_destinations')->where('kind', 'did')->where('status', 'approved')
            ->whereIn('code', ['did_'.$national, 'did_1'.$national])->get(['id', 'organization_id', 'code']);
        // A number that two workspaces both claim is never routed: it fails closed.
        if ($rows->count() !== 1) {
            return null;
        }
        $row = $rows->first();
        $fields = ConfigurationRecord::where('organization_id', $row->organization_id)->where('kind', 'did-preferences')
            ->where('name', (string) $row->id)->first()?->fields ?? [];
        if (($fields['route_type'] ?? null) !== 'webhook' || ($fields['active'] ?? true) === false || !isset($fields['voice_url'])) {
            return null;
        }
        $secret = null;
        if (isset($fields['voice_secret'])) {
            try {
                $secret = Crypt::decryptString($fields['voice_secret']);
            } catch (Throwable) {
                return null; // A secret that cannot be read must not turn into an unsigned request.
            }
        }

        return new VoiceRoute((int) $row->organization_id, substr((string) $row->code, 4), $fields['voice_url'], $fields['voice_method'] ?? 'POST',
            $fields['voice_fallback_url'] ?? null, $secret, (int) ($fields['voice_timeout_ms'] ?? 8000));
    }

    public function extensionExists(int $organization, string $number): bool
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')
            ->where('fields->status', 'Active')->where('fields->number', $number)->exists();
    }

    public function queue(int $organization, string $name): ?string
    {
        // Every workspace has one queue, generated from its softphone extensions (see ExtensionRouting).
        return $name === 'support' ? 'org'.$organization.'support' : null;
    }
}
