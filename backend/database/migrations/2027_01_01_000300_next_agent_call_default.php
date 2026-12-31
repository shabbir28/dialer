<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Next Agent Call is used now (the campaign queue's strategy and penalties). Until now every campaign queue rang the agent who had
 * waited longest, whatever the screen said, and the screen's old default "random" was saved with every campaign. Those campaigns get
 * VICIdial's own default, longest_wait_time, so their agents keep getting calls the way they do today.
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
            if (! is_array($options) || ! is_array($options['vicidial'] ?? null) || ($options['vicidial']['next_agent_call'] ?? null) !== 'random') {
                continue;
            }
            $options['vicidial']['next_agent_call'] = 'longest_wait_time';
            DB::table('campaign_version_options')->where('version_id', $row->version_id)
                ->update(['options' => json_encode((object) $options, JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(): void
    {
        // longest_wait_time is what these campaigns always did; nothing is put back.
    }
};
