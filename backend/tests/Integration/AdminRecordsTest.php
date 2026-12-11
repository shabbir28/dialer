<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class AdminRecordsTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(string $role = 'owner'): void
    {
        [$user, $organization] = $this->member($role);
        $this->org = $organization->id;
        $this->asMember($user);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/admin/'.$tail;
    }

    public function test_phones_are_created_changed_and_deleted_with_their_secrets_kept_server_side(): void
    {
        $this->boot();
        $created = $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => ['fullname' => 'Ext 2001', 'protocol' => 'SIP', 'pass' => 'S3cret-pass', 'dialplan_number' => '2001']])
            ->assertCreated()->assertJsonPath('data.name', 'Ext 2001')->assertJsonPath('data.settings.pass', '')->assertJsonPath('data.secrets_set.0', 'pass')->json('data');
        $this->assertStringNotContainsString('S3cret-pass', json_encode($created));
        $stored = DB::table('admin_records')->where('code', '2001')->first();
        $this->assertStringNotContainsString('S3cret-pass', $stored->settings.$stored->secrets);
        $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => []])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => 'bad code!', 'settings' => []])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => '2002', 'settings' => ['protocol' => 'CARRIERPIGEON']])->assertStatus(422);
        $this->postJson($this->url('phones'), ['code' => '2003', 'settings' => ['not_a_setting' => 'x']])->assertStatus(422);

        $this->putJson($this->url('phones/2001'), ['expected_revision' => 1, 'settings' => ['fullname' => 'Renamed', 'pass' => '']])->assertOk()
            ->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.revision', 2)->assertJsonPath('data.secrets_set.0', 'pass');
        $this->putJson($this->url('phones/2001'), ['expected_revision' => 1, 'settings' => []])->assertStatus(409);
        $this->putJson($this->url('phones/2001'), ['expected_revision' => 2, 'settings' => [], 'clear_secrets' => ['pass']])->assertOk()->assertJsonPath('data.secrets_set', []);
        $this->getJson($this->url('phones'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.summary.fullname', 'Renamed');
        $this->getJson($this->url('phones?search=zzz'))->assertJsonCount(0, 'data');
        $this->deleteJson($this->url('phones/2001'))->assertOk();
        $this->getJson($this->url('phones/2001'))->assertStatus(404);
    }

    public function test_carriers_and_servers_and_a_server_in_use_is_kept(): void
    {
        $this->boot();
        $this->postJson($this->url('servers'), ['code' => 'DIALER1', 'settings' => ['server_description' => 'Dialer', 'server_ip' => '10.0.0.5', 'active' => 'Y']])->assertCreated();
        $this->postJson($this->url('carriers'), ['code' => 'TRUNK1', 'settings' => ['carrier_name' => 'Trunk', 'server_ip' => '10.0.0.5', 'account_entry' => "[trunk]\nsecret=abc", 'protocol' => 'SIP']])
            ->assertCreated()->assertJsonPath('data.settings.account_entry', '')->assertJsonPath('data.secrets_set.0', 'account_entry');
        $this->deleteJson($this->url('servers/DIALER1'))->assertStatus(422);
        $this->deleteJson($this->url('carriers/TRUNK1'))->assertOk();
        $this->deleteJson($this->url('servers/DIALER1'))->assertOk();
    }

    public function test_system_settings_start_from_the_defaults_and_are_saved_with_a_revision(): void
    {
        $this->boot();
        $first = $this->getJson($this->url('system-settings'))->assertOk()->assertJsonPath('data.revision', 0)->json('data');
        $this->assertArrayHasKey('enable_languages', $first['settings']);
        $this->putJson($this->url('system-settings'), ['expected_revision' => 0, 'settings' => ['enable_languages' => '1']])->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.settings.enable_languages', '1');
        $this->putJson($this->url('system-settings'), ['expected_revision' => 0, 'settings' => []])->assertStatus(409);
        $this->putJson($this->url('system-settings'), ['expected_revision' => 1, 'settings' => ['enable_languages' => 'maybe']])->assertStatus(422);
        $this->getJson($this->url('system-settings'))->assertJsonPath('data.settings.enable_languages', '1');
    }

    public function test_a_viewer_reads_but_cannot_change_and_workspaces_are_separate(): void
    {
        $this->boot();
        $this->postJson($this->url('phones'), ['code' => '2001', 'settings' => []])->assertCreated();
        [$viewer, $other] = $this->member('viewer');
        $this->asMember($viewer);
        $this->getJson('/api/v1/organizations/'.$other->id.'/admin/phones')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/organizations/'.$other->id.'/admin/phones', ['code' => '9', 'settings' => []])->assertForbidden();
        $this->getJson($this->url('phones'))->assertStatus(404);
    }
}
