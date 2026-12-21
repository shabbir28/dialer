<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class HoldMusicTest extends WorkspaceTestCase
{
    public function test_every_workspace_gets_each_hold_music_clip_and_a_class_for_it_once(): void
    {
        [$owner, $organization] = $this->member();
        [, $other] = $this->member();
        $migration = require database_path('migrations/2026_12_22_000100_add_professional_hold_music.php');
        $migration->up();
        $migration->up();

        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $clips = $this->getJson($base.'/configuration/audio-library?per_page=50')->assertOk()
            ->assertJsonPath('meta.total', 13)->json('data');
        $refs = array_column(array_column($clips, 'fields'), 'asset_ref');
        sort($refs);
        $this->assertCount(13, array_unique($refs));
        $this->assertSame(['Music on Hold'], array_values(array_unique(array_column(array_column($clips, 'fields'), 'purpose'))));

        foreach ($clips as $clip) {
            $wave = base64_decode($this->getJson($base.'/audio-library/'.$clip['id'].'/clip')->assertOk()->json('data.audio'), true);
            $this->assertSame(['RIFF', 'WAVE', 'fmt ', 'data'], [substr($wave, 0, 4), substr($wave, 8, 4), substr($wave, 12, 4), substr($wave, 36, 4)]);
            $format = unpack('vencoding/vchannels/Vrate/Vbytes/valign/vbits', substr($wave, 20, 16));
            $this->assertSame([1, 1, 16000, 16], [$format['encoding'], $format['channels'], $format['rate'], $format['bits']]);
            $samples = unpack('V', substr($wave, 40, 4))[1];
            $this->assertSame(strlen($wave) - 44, $samples);
            $this->assertGreaterThanOrEqual(60 * 16000 * 2, $samples);
            $this->assertLessThanOrEqual(90 * 16000 * 2, $samples);
        }

        $classes = $this->getJson($base.'/configuration/music-on-hold?per_page=50')->assertOk()
            ->assertJsonPath('meta.total', 13)->json('data');
        $named = array_column(array_map(fn (array $c): array => ['ref' => $c['fields']['asset_ref'], 'name' => $c['name']], $clips), 'name', 'ref');
        foreach ($classes as $class) {
            $this->assertEquals(['clips' => $class['fields']['clips'], 'order' => 'In order', 'active' => 'Yes'], $class['fields']);
            $this->assertSame($named[$class['fields']['clips']], $class['name']);
        }
        $listed = array_column(array_column($classes, 'fields'), 'clips');
        sort($listed);
        $this->assertSame($refs, $listed);

        $this->assertSame(13, DB::table('configuration_records')->where('organization_id', $other->id)
            ->where('kind', 'audio-library')->count());
        $foreign = DB::table('configuration_records')->where('organization_id', $other->id)->where('kind', 'audio-library')->value('id');
        $this->getJson($base.'/audio-library/'.$foreign.'/clip')->assertNotFound();
    }

    public function test_the_first_hold_music_set_is_archived_and_replaced_by_the_standard_and_classical_set(): void
    {
        [$owner, $organization] = $this->member();
        $now = now();
        $clip = DB::table('configuration_records')->insertGetId(['organization_id' => $organization->id, 'kind' => 'audio-library', 'name' => 'Lobby Time',
            'fields' => json_encode(['asset_ref' => 'moh-lobby-time', 'purpose' => 'Music on Hold']), 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('local_audio_clips')->insert(['record_id' => $clip, 'pcm_wave' => base64_encode('old')]);
        DB::table('configuration_records')->insert(['organization_id' => $organization->id, 'kind' => 'music-on-hold', 'name' => 'Lobby Time',
            'fields' => json_encode(['clips' => 'moh-lobby-time', 'order' => 'In order', 'active' => 'Yes']), 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $own = DB::table('configuration_records')->insertGetId(['organization_id' => $organization->id, 'kind' => 'music-on-hold', 'name' => 'Our own class',
            'fields' => json_encode(['clips' => 'greeting', 'order' => 'Random', 'active' => 'Yes']), 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);

        (require database_path('migrations/2026_12_22_000200_replace_hold_music_with_standard_and_classical.php'))->up();

        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $names = array_column($this->getJson($base.'/configuration/music-on-hold?per_page=50')->assertOk()->assertJsonPath('meta.total', 14)->json('data'), 'name');
        $this->assertContains('Our own class', $names, 'a class the workspace made itself stays');
        $this->assertContains('Vivaldi: Spring', $names);
        $this->assertContains('Standard: Cold Day', $names);
        $this->assertNotContains('Lobby Time', $names);
        $this->getJson($base.'/configuration/audio-library?per_page=50')->assertOk()->assertJsonPath('meta.total', 13);
        $this->assertNotNull(DB::table('configuration_records')->where('id', $clip)->value('deleted_at'));
        $this->assertNull(DB::table('configuration_records')->where('id', $own)->value('deleted_at'));
    }

    public function test_a_clip_streams_as_audio_with_byte_ranges_and_revalidation(): void
    {
        [$owner, $organization] = $this->member();
        [, $other] = $this->member();
        (require database_path('migrations/2026_12_22_000100_add_professional_hold_music.php'))->up();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id.'/audio-library/';
        $id = (int) DB::table('configuration_records')->where('organization_id', $organization->id)->where('kind', 'audio-library')->value('id');
        $wave = base64_decode((string) DB::table('local_audio_clips')->where('record_id', $id)->value('pcm_wave'), true);

        $whole = $this->get($base.$id.'/audio')->assertOk()->assertHeader('Content-Type', 'audio/wav')->assertHeader('Accept-Ranges', 'bytes');
        $this->assertSame($wave, $whole->getContent());
        $etag = (string) $whole->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"clip-'.$id.'-1"$/', $etag);

        $first = $this->get($base.$id.'/audio', ['Range' => 'bytes=0-99'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-99/'.strlen($wave));
        $this->assertSame(substr($wave, 0, 100), $first->getContent());
        $this->assertSame(substr($wave, -10), $this->get($base.$id.'/audio', ['Range' => 'bytes=-10'])->assertStatus(206)->getContent());
        $this->assertSame(substr($wave, 44), $this->get($base.$id.'/audio', ['Range' => 'bytes=44-'])->assertStatus(206)->getContent());
        $this->get($base.$id.'/audio', ['Range' => 'bytes=abc'])->assertStatus(416);
        $this->get($base.$id.'/audio', ['Range' => 'bytes='.strlen($wave).'-'])->assertStatus(416);
        $this->assertSame('', $this->get($base.$id.'/audio', ['If-None-Match' => $etag])->assertStatus(304)->getContent());
        $this->getJson($base.$id.'/audio?version=1')->assertUnprocessable();

        $foreign = (int) DB::table('configuration_records')->where('organization_id', $other->id)->where('kind', 'audio-library')->value('id');
        $this->get($base.$foreign.'/audio')->assertNotFound();
        DB::table('configuration_records')->where('id', $id)->update(['deleted_at' => now()]);
        $this->get($base.$id.'/audio')->assertNotFound();
    }
}
