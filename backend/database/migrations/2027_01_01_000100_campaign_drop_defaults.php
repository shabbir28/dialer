<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drop Call Seconds and Drop Action are used now (dialer-autowait). Campaigns saved with VICIdial's old screen defaults (5 seconds,
 * AUDIO "buzz", which did nothing until now) would drop answered customers after 5 seconds, so they get the new defaults the owner
 * chose: 30 seconds, then HANGUP, with the built-in safe harbor message ready for AUDIO. A value anyone set on purpose stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('campaigns as c')
            ->join('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->get(['o.version_id', 'o.options']);
        foreach ($rows as $row) {
            $options = json_decode((string) $row->options, true);
            if (! is_array($options) || ! is_array($options['vicidial'] ?? null)) {
                continue;
            }
            $own = $options['vicidial'];
            $changed = false;
            if (in_array($own['drop_call_seconds'] ?? null, ['5', ''], true)) {
                $own['drop_call_seconds'] = '30';
                $changed = true;
            }
            if (($own['drop_action'] ?? null) === 'AUDIO' && in_array($own['safe_harbor_audio'] ?? 'buzz', ['buzz', ''], true)) {
                $own['drop_action'] = 'HANGUP';
                $changed = true;
            }
            if (in_array($own['safe_harbor_audio'] ?? null, ['buzz', ''], true)) {
                $own['safe_harbor_audio'] = 'safe-harbor';
                $changed = true;
            }
            if ($changed) {
                $options['vicidial'] = $own;
                DB::table('campaign_version_options')->where('version_id', $row->version_id)
                    ->update(['options' => json_encode((object) $options, JSON_THROW_ON_ERROR)]);
            }
        }
    }

    public function down(): void
    {
        // The old values dropped customers after 5 seconds; they are not put back.
    }
};
