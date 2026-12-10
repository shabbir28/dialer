<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Compliance\ContactEligibility;
use Illuminate\Support\Facades\DB;

final class LeadBulkTest extends WorkspaceTestCase
{
    public function test_numbers_are_loaded_in_bulk_without_repeats_or_suppressed_numbers(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Bulk', 'fields' => []])->assertCreated()->json('data.id');
        $suppressed = 'sub_'.substr(hash('sha256', $org->id.':13527764022'), 0, 24);
        (new ContactEligibility())->suppress($org->id, [$suppressed], 'test');
        $rows = [
            ['phone_number' => '(352) 776-4021', 'first_name' => 'Mahnoor'],
            ['phone_number' => '+1 352 776 4021', 'first_name' => 'Repeat'],
            ['phone_number' => '13527764022', 'first_name' => 'Blocked'],
            ['phone_number' => '12', 'first_name' => 'Bad'],
            ['phone_number' => '4237192251', 'email' => 'a@b.example'],
        ];
        $url = $base.'/'.$list.'/bulk-imports';
        $preview = $this->postJson($url, ['mode' => 'preview', 'provenance' => 'authorized-import', 'rows' => $rows])->assertOk()
            ->assertJsonPath('data.accepted', 2)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.quarantined_total', 2)->json('data');
        self::assertSame(0, DB::table('lead_records')->where('list_id', $list)->count());
        self::assertSame(['phone_number', 'first_name', 'email'], $preview['fields']);

        $this->postJson($url, ['mode' => 'apply', 'provenance' => 'authorized-import', 'rows' => $rows])->assertOk()->assertJsonPath('data.applied', true);
        $stored = DB::table('lead_records')->where('list_id', $list)->orderBy('id')->get();
        self::assertCount(2, $stored);
        self::assertSame('13527764021', json_decode($stored[0]->attributes, true)['phone_number']);
        self::assertSame('14237192251', json_decode($stored[1]->attributes, true)['phone_number']);

        // The same numbers are not loaded twice, here or in another list, unless repeats are asked for.
        $this->postJson($url, ['mode' => 'apply', 'provenance' => 'authorized-import', 'rows' => $rows])->assertOk()->assertJsonPath('data.accepted', 0);
        $other = $this->postJson($base, ['name' => 'Second', 'fields' => []])->json('data.id');
        $this->postJson($base.'/'.$other.'/bulk-imports', ['mode' => 'apply', 'provenance' => 'authorized-import', 'rows' => $rows])->assertOk()->assertJsonPath('data.accepted', 0);
        $this->postJson($base.'/'.$other.'/bulk-imports', ['mode' => 'apply', 'provenance' => 'authorized-import', 'allow_duplicates' => true, 'rows' => $rows])
            ->assertOk()->assertJsonPath('data.accepted', 4);

        $this->postJson($url, ['mode' => 'preview', 'provenance' => 'lab', 'rows' => [['first_name' => 'x']]])->assertUnprocessable();
        $this->postJson($url, ['mode' => 'preview', 'provenance' => 'lab', 'rows' => [['phone_number' => '13527764029', 'Bad Key' => 'x']]])->assertUnprocessable();
    }

    public function test_lists_are_switched_on_and_off_for_dialing(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Dial me', 'fields' => []])->json('data.id');
        $this->putJson($base.'/'.$list.'/active', ['active' => 'yes'])->assertUnprocessable();
        $this->putJson($base.'/'.$list.'/active', ['active' => true])->assertOk()->assertJsonPath('data.active', true);
        $this->getJson($base)->assertJsonPath('data.0.summary.active', true);
        $this->putJson($base.'/'.$list.'/active', ['active' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->getJson($base)->assertJsonPath('data.0.summary.active', false);
    }

    public function test_a_list_is_put_on_a_campaign_of_its_own_workspace_only(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Camp', 'fields' => []])->json('data.id');
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => 'spring', 'name' => 'Spring', 'kind' => 'outreach', 'provider_key' => 'spring', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson($base.'/'.$list.'/campaign', ['campaign_id' => $campaign])->assertOk()->assertJsonPath('data.campaign_id', $campaign);
        $this->getJson($base)->assertJsonPath('data.0.summary.campaign', 'Spring');
        $this->putJson($base.'/'.$list.'/campaign', ['campaign_id' => 99999999])->assertUnprocessable();
        $this->putJson($base.'/'.$list.'/campaign', ['campaign_id' => null])->assertOk()->assertJsonPath('data.campaign_id', null);
        $this->getJson($base)->assertJsonPath('data.0.summary.campaign', null);
    }

    public function test_the_dialing_source_defaults_to_lead_files_and_is_kept_per_workspace(): void
    {
        [$actor, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($actor);
        $url = "/api/v1/organizations/{$org->id}/lead-source";
        $this->getJson($url)->assertOk()->assertJsonPath('data.source', 'lead_files');
        $this->putJson($url, ['source' => 'robots'])->assertUnprocessable();
        $this->putJson($url, ['source' => 'both'])->assertOk()->assertJsonPath('data.source', 'both');
        $this->putJson($url, ['source' => 'bots'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.source', 'bots');
        $this->asMember($outsider);
        $this->getJson("/api/v1/organizations/{$other->id}/lead-source")->assertJsonPath('data.source', 'lead_files');
        $this->getJson($url)->assertNotFound();
        $this->putJson($url, ['source' => 'lead_files'])->assertNotFound();
    }

    public function test_another_workspace_cannot_load_these_leads(): void
    {
        [$actor, $org] = $this->member();
        [$outsider] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Private', 'fields' => []])->json('data.id');
        $this->asMember($outsider);
        $this->postJson($base.'/'.$list.'/bulk-imports', ['mode' => 'apply', 'provenance' => 'lab', 'rows' => [['phone_number' => '13527764021']]])->assertNotFound();
        $this->putJson($base.'/'.$list.'/active', ['active' => true])->assertNotFound();
    }

    public function test_the_vicidial_address_is_validated_kept_per_workspace_and_never_carries_credentials(): void
    {
        [$actor, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($actor);
        $url = "/api/v1/organizations/{$org->id}/vicidial-link";
        $this->getJson($url)->assertOk()->assertJsonPath('data.url', null);
        foreach (['ftp://dial.example.test', 'https://user:pass@dial.example.test', 'dial.example.test', 'javascript:alert(1)', 'https://'] as $bad) {
            $this->putJson($url, ['url' => $bad])->assertUnprocessable();
        }
        $this->putJson($url, ['url' => 'https://dial.example.test/vicidial/admin.php'])->assertOk()->assertJsonPath('data.url', 'https://dial.example.test/vicidial/admin.php');
        $this->getJson($url)->assertJsonPath('data.url', 'https://dial.example.test/vicidial/admin.php');
        $this->putJson($url, ['url' => null])->assertOk();
        $this->getJson($url)->assertJsonPath('data.url', null);
        $this->asMember($outsider);
        $this->getJson("/api/v1/organizations/{$other->id}/vicidial-link")->assertJsonPath('data.url', null);
        $this->getJson($url)->assertNotFound();
        $this->putJson($url, ['url' => 'https://dial.example.test'])->assertNotFound();
    }
}
