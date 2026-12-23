<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Workspace\ConfigurationRecord;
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
        foreach ([[['phone_number' => '13527764029', 'city' => str_repeat('x', 121)]], [['phone_number' => '13527764029', 'city' => ['x']]], [['phone_number' => 13527764029]],
            [['phone_number' => '   ']], [['phone_number' => '1'.str_repeat('3', 40)]], [array_fill_keys(array_map(fn (int $i): string => 'f'.$i, range(1, 30)), 'x') + ['phone_number' => '13527764029']], ['13527764029']] as $bad) {
            $this->postJson($url, ['mode' => 'preview', 'provenance' => 'lab', 'rows' => $bad])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        }
    }

    public function test_a_list_is_deleted_for_good_with_its_leads_only_after_confirming_and_when_it_is_not_dialing(): void
    {
        [$actor, $org] = $this->member();
        [$outsider] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $rows = [['phone_number' => '4237192251'], ['phone_number' => '4237192252']];
        $list = $this->postJson($base, ['name' => 'Delete me', 'fields' => []])->assertCreated()->json('data.id');
        $keep = $this->postJson($base, ['name' => 'Keep me', 'fields' => []])->assertCreated()->json('data.id');
        $this->postJson($base.'/'.$list.'/bulk-imports', ['mode' => 'apply', 'provenance' => 'authorized-import', 'rows' => $rows])->assertOk();
        $this->postJson($base.'/'.$keep.'/bulk-imports', ['mode' => 'apply', 'provenance' => 'authorized-import', 'rows' => [['phone_number' => '4237192259']]])->assertOk();
        $campaign = $this->postJson("/api/v1/organizations/{$org->id}/campaigns", ['code' => 'DL'.strtoupper(substr(md5((string) $list), 0, 5)), 'name' => 'Dialing', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $attempt = DB::table('auto_dial_attempts')->insertGetId(['organization_id' => $org->id, 'campaign_id' => $campaign, 'lead_record_id' => DB::table('lead_records')->where('list_id', $list)->value('id'), 'number' => '14237192251', 'outcome' => 'no_answer', 'created_at' => now()]);

        // Nothing is deleted without typing DELETE.
        $this->deleteJson($base.'/'.$list.'/permanent')->assertUnprocessable();
        $this->deleteJson($base.'/'.$list.'/permanent', ['confirm' => 'delete'])->assertUnprocessable();
        self::assertSame(2, DB::table('lead_records')->where('list_id', $list)->count());

        // A list that is switched on for dialing is not deleted.
        $preference = \App\Modules\Workspace\ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'list-preferences', 'name' => (string) $list, 'version' => 1, 'fields' => ['campaign_id' => $campaign, 'active' => true]]);
        $this->deleteJson($base.'/'.$list.'/permanent', ['confirm' => 'DELETE'])->assertUnprocessable();
        $preference->update(['fields' => ['campaign_id' => $campaign, 'active' => false]]);

        $this->asMember($outsider);
        $this->deleteJson($base.'/'.$list.'/permanent', ['confirm' => 'DELETE'])->assertNotFound();
        $this->asMember($actor);
        $this->deleteJson($base.'/'.$list.'/permanent', ['confirm' => 'DELETE'])->assertOk()->assertJsonPath('data.leads', 2)->assertJsonPath('data.deleted', true);
        self::assertSame(0, DB::table('lead_records')->where('list_id', $list)->count());
        self::assertSame(0, DB::table('lead_lists')->where('id', $list)->count());
        self::assertSame(0, DB::table('configuration_records')->where('kind', 'list-preferences')->where('name', (string) $list)->count());
        self::assertSame(1, DB::table('lead_records')->where('list_id', $keep)->count(), 'another list is untouched');
        self::assertNull(DB::table('auto_dial_attempts')->where('id', $attempt)->value('lead_record_id'), 'the attempt keeps its row without the removed lead');
        // The name is free again.
        $this->postJson($base, ['name' => 'Delete me', 'fields' => []])->assertCreated();
    }

    public function test_the_lead_loader_options_check_length_area_code_duplicates_and_state_names(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Loader', 'fields' => []])->assertCreated()->json('data.id');
        $url = $base.'/'.$list.'/bulk-imports';
        $options = ['mode' => 'apply', 'provenance' => 'authorized-import', 'phone_length' => 10, 'phone_code' => '1', 'usacan_check' => 'areacode', 'state_conversion' => true, 'dupcheck' => 'list'];
        $rows = [
            ['phone_number' => '2145550101', 'state' => 'Texas', 'title' => 'Mr', 'address1' => '1 Main St', 'middle_initial' => 'Q', 'rank' => '5'],
            ['phone_number' => '2145550101', 'state' => 'TX'],
            ['phone_number' => '214555010', 'state' => 'TX'],
            ['phone_number' => '1115550102', 'state' => 'TX'],
            ['phone_number' => '9115550103', 'state' => 'TX'],
            ['phone_number' => '12145550104', 'state' => 'North Carolina'],
        ];
        $this->postJson($url, [...$options, 'rows' => $rows])->assertOk()->assertJsonPath('data.accepted', 2)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.quarantined_total', 3);
        $stored = DB::table('lead_records')->where('list_id', $list)->orderBy('id')->get()->map(fn ($r) => json_decode($r->attributes, true));
        self::assertSame('12145550101', $stored[0]['phone_number']);
        self::assertSame('TX', $stored[0]['state']);
        self::assertSame('NC', $stored[1]['state']);
        self::assertSame('Mr', $stored[0]['title']);
        // Checking duplicates in this list only: a second list may hold the same number; "none" loads repeats.
        $other = $this->postJson($base, ['name' => 'Other', 'fields' => []])->json('data.id');
        $this->postJson($base.'/'.$other.'/bulk-imports', [...$options, 'rows' => [['phone_number' => '2145550101']]])->assertOk()->assertJsonPath('data.accepted', 1);
        $this->postJson($base.'/'.$other.'/bulk-imports', [...$options, 'dupcheck' => 'none', 'rows' => [['phone_number' => '2145550101'], ['phone_number' => '2145550101']]])->assertOk()->assertJsonPath('data.accepted', 2);
        $this->postJson($url, [...$options, 'dupcheck' => 'everywhere', 'rows' => $rows])->assertUnprocessable();
        $this->postJson($url, [...$options, 'phone_length' => 3, 'rows' => $rows])->assertUnprocessable();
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

    public function test_a_list_is_linked_to_a_lead_vendor_of_its_own_workspace_only(): void
    {
        [$actor, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/lead-lists";
        $list = $this->postJson($base, ['name' => 'Bought', 'fields' => []])->json('data.id');
        $vendor = ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'lead-vendors', 'name' => 'Acme Leads', 'version' => 1, 'fields' => ['cost' => 25]])->id;
        $foreign = ConfigurationRecord::forceCreate(['organization_id' => $other->id, 'kind' => 'lead-vendors', 'name' => 'Elsewhere', 'version' => 1, 'fields' => []])->id;
        $this->putJson($base.'/'.$list.'/vendor', ['vendor_id' => $vendor])->assertOk()->assertJsonPath('data.vendor_id', $vendor);
        $this->getJson($base)->assertJsonPath('data.0.summary.vendor', 'Acme Leads')->assertJsonPath('data.0.summary.vendor_id', $vendor);
        $this->putJson($base.'/'.$list.'/vendor', ['vendor_id' => $foreign])->assertUnprocessable();
        $this->putJson($base.'/'.$list.'/vendor', ['vendor_id' => 99999999])->assertUnprocessable();
        $this->putJson($base.'/'.$list.'/vendor', ['vendor_id' => null])->assertOk()->assertJsonPath('data.vendor_id', null);
        $this->getJson($base)->assertJsonPath('data.0.summary.vendor', null);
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
