<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Every workspace gets the hold-music clips (resources/hold-music) in its audio library, and one music on hold
        // class per clip, named after it. A clip or class the workspace already has is left alone.
        $now = now();
        foreach (DB::table('organizations')->orderBy('id')->pluck('id') as $organization) {
            DB::transaction(function () use ($organization, $now): void {
                $records = fn (string $kind) => DB::table('configuration_records')
                    ->where('organization_id', $organization)->where('kind', $kind)->whereNull('deleted_at');
                foreach ($this->tracks() as $track) {
                    if (!$records('audio-library')->where('fields->asset_ref', $track['ref'])->exists()) {
                        $id = DB::table('configuration_records')->insertGetId([
                            'organization_id' => $organization,
                            'kind' => 'audio-library',
                            'name' => $track['name'],
                            'fields' => json_encode(['asset_ref' => $track['ref'], 'purpose' => 'Music on Hold', 'notes' => $track['notes']]),
                            'version' => 1,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        DB::table('local_audio_clips')->insert([
                            'record_id' => $id,
                            'pcm_wave' => base64_encode((string) file_get_contents(resource_path('hold-music/'.$track['ref'].'.wav'))),
                        ]);
                    }
                    if (!$records('music-on-hold')->where('fields->clips', $track['ref'])->exists()) {
                        DB::table('configuration_records')->insert([
                            'organization_id' => $organization,
                            'kind' => 'music-on-hold',
                            'name' => $track['name'],
                            'fields' => json_encode(['clips' => $track['ref'], 'order' => 'In order', 'active' => 'Yes']),
                            'version' => 1,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        $refs = array_column($this->tracks(), 'ref');
        DB::table('configuration_records')->where('kind', 'audio-library')->whereIn(DB::raw("fields->>'asset_ref'"), $refs)->delete();
        DB::table('configuration_records')->where('kind', 'music-on-hold')->whereIn(DB::raw("fields->>'clips'"), $refs)->delete();
    }

    /** @return list<array{ref: string, name: string, notes: string}> */
    private function tracks(): array
    {
        return json_decode((string) file_get_contents(resource_path('hold-music/tracks.json')), true, flags: JSON_THROW_ON_ERROR)['tracks'];
    }
};
