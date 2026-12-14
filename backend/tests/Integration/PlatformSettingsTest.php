<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\SystemAdmin\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlatformSettingsTest extends WorkspaceTestCase
{
    private const URL = '/api/v1/system/platform-settings';

    private function fields(array $view): array
    {
        return collect($view['sections'])->flatMap(fn ($section) => $section['fields'])->keyBy('key')->all();
    }

    public function test_every_setting_of_the_original_page_is_in_the_catalog_with_an_honest_effect(): void
    {
        $fields = collect(PlatformSettings::catalog())->flatMap(fn ($section) => $section['fields']);
        self::assertGreaterThanOrEqual(240, $fields->count());
        self::assertSame($fields->count(), $fields->pluck('key')->unique()->count());
        // Only these settings are read by the application; everything else must not claim to be live.
        $live = $fields->where('effect', 'live')->pluck('key')->sort()->values()->all();
        $expected = collect(['user_password_min_length', 'admin_records_per_page', 'callback_time_24hour'])
            ->merge($fields->filter(fn ($field) => str_starts_with($field['key'], 'label_'))->pluck('key'))->sort()->values()->all();
        self::assertSame($expected, $live);
        self::assertCount(34, array_filter($live, fn ($key) => str_starts_with($key, 'label_')));
        foreach (['queuemetrics', 'vtiger', 'altlog', 'cold', 'webphone'] as $id) {
            $section = collect(PlatformSettings::catalog())->firstWhere('id', $id);
            self::assertSame(['external'], collect($section['fields'])->pluck('effect')->unique()->values()->all(), $id);
        }
    }

    public function test_only_a_super_admin_reads_and_changes_them_and_every_change_is_checked_and_audited(): void
    {
        [$super] = $this->member('owner', 'admin');
        [$operator] = $this->member('owner', 'operator');
        $this->asMember($operator);
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL, ['expected_revision' => 1, 'values' => ['qc_claim_limit' => 5]])->assertForbidden();

        $this->asMember($super);
        $view = $this->getJson(self::URL)->assertOk()->json('data');
        $fields = $this->fields($view);
        self::assertSame('0', $fields['user_password_min_length']['value']);
        self::assertSame('SIP_and_PJSIP', $fields['allowed_sip_stacks']['value']);
        self::assertFalse($fields['altlog_db_password']['set']);
        $revision = $view['revision'];

        $this->patchJson(self::URL, ['expected_revision' => $revision, 'values' => ['qc_claim_limit' => 7, 'agent_api_active' => '0', 'default_local_gmt' => '-6', 'timeclock_end_of_day' => '2330',
            'reports_secondary_db' => ['VERM Reports'], 'label_first_name' => 'Given name']])->assertOk()->assertJsonPath('data.revision', $revision + 1);
        $fields = $this->fields($this->getJson(self::URL)->json('data'));
        self::assertSame(['7', '0', '-6.00', '2330', ['VERM Reports'], 'Given name'], array_map(fn ($key) => $fields[$key]['value'],
            ['qc_claim_limit', 'agent_api_active', 'default_local_gmt', 'timeclock_end_of_day', 'reports_secondary_db', 'label_first_name']));

        // Wrong values, unknown and read-only settings, and a stale revision are all refused.
        foreach ([['qc_claim_limit' => 100000], ['agent_api_active' => '2'], ['timeclock_end_of_day' => '2560'], ['default_local_gmt' => '40'], ['allowed_sip_stacks' => 'ISDN'],
            ['reports_secondary_db' => ['Nope']], ['nonsense_key' => '1'], ['version' => 'hacked'], ['label_city' => str_repeat('x', 300)]] as $bad) {
            $this->patchJson(self::URL, ['expected_revision' => $revision + 1, 'values' => $bad])->assertUnprocessable();
        }
        $this->patchJson(self::URL, ['expected_revision' => $revision, 'values' => ['qc_claim_limit' => 1]])->assertStatus(409);
        $this->patchJson(self::URL, ['expected_revision' => $revision + 1, 'values' => ['colour' => 'x']])->assertUnprocessable();
        $this->patchJson(self::URL, ['expected_revision' => $revision + 1, 'values' => []])->assertUnprocessable();

        $event = DB::table('identity_audit_events')->where('action', 'settings.platform.updated')->orderByDesc('id')->first();
        $details = json_decode($event->details, true);
        self::assertSame('6', $details['count']);
        self::assertStringContainsString('qc_claim_limit', $details['field']);
        self::assertStringNotContainsString('Given name', $event->details); // names only, never values
    }

    public function test_secret_settings_are_write_only_and_stored_encrypted(): void
    {
        [$super] = $this->member('owner', 'admin');
        $this->asMember($super);
        $revision = $this->getJson(self::URL)->json('data.revision');
        $this->patchJson(self::URL, ['expected_revision' => $revision, 'values' => ['qm_db_password' => 'S3cret-Value!']])->assertOk();
        $body = $this->getJson(self::URL)->assertOk()->getContent();
        self::assertStringNotContainsString('S3cret-Value!', $body);
        $field = $this->fields(json_decode($body, true)['data'])['qm_db_password'];
        self::assertTrue($field['set']);
        self::assertNull($field['value']);
        self::assertStringNotContainsString('S3cret-Value!', (string) DB::table('platform_settings')->where('key', 'qm_db_password')->value('value'));
        self::assertStringNotContainsString('S3cret-Value!', json_encode(DB::table('identity_audit_events')->get()));
        $this->patchJson(self::URL, ['expected_revision' => $revision + 1, 'values' => ['qm_db_password' => null]])->assertOk();
        self::assertFalse($this->fields($this->getJson(self::URL)->json('data'))['qm_db_password']['set']);
    }

    public function test_the_password_minimum_length_setting_is_enforced_when_creating_users(): void
    {
        [$super] = $this->member('owner', 'admin');
        $this->asMember($super);
        $create = fn (string $password) => $this->postJson('/api/v1/identity/users', ['name' => 'Synthetic new', 'email' => Str::random(8).'@goconnectivo.com', 'password' => $password, 'role' => 'super_admin']);
        $create('abcdefgh')->assertCreated(); // 8 characters pass while the setting is 0
        $revision = $this->getJson(self::URL)->json('data.revision');
        $this->patchJson(self::URL, ['expected_revision' => $revision, 'values' => ['user_password_min_length' => 12]])->assertOk();
        $create('abcdefghij')->assertUnprocessable();
        $create('abcdefghijkl')->assertCreated();
    }

    public function test_screen_labels_and_the_page_size_reach_every_signed_in_screen_without_sensitive_data(): void
    {
        [$super] = $this->member('owner', 'admin');
        $agent = User::create(['email' => 'lbl-'.Str::random(6).'@example.test', 'name' => 'Synthetic agent', 'password' => Str::random(30), 'platform_role' => 'agent'])->refresh();
        $this->asMember($super);
        $revision = $this->getJson(self::URL)->json('data.revision');
        $this->patchJson(self::URL, ['expected_revision' => $revision, 'values' => ['label_first_name' => 'Given name', 'label_phone_number' => 'Mobile', 'admin_records_per_page' => 50, 'qm_db_password' => 'S3cret-Value!']])->assertOk();
        $this->asMember($agent);
        $display = $this->getJson('/api/v1/auth/display-settings')->assertOk()->assertJsonPath('data.admin_records_per_page', 50)->assertJsonPath('data.hide_label_in_call_logs', true)->assertJsonPath('data.callback_time_24hour', false)->json('data');
        self::assertSame(['first_name' => 'Given name', 'phone_number' => 'Mobile'], $display['labels']);
        self::assertStringNotContainsString('S3cret', json_encode($display));
        $this->getJson(self::URL)->assertForbidden();
    }
}
