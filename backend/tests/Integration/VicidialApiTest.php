<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\VicidialApi\ApiCredential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class VicidialApiTest extends WorkspaceTestCase
{
    private function apiUser(int $org, array $permissions, int $level = 9, string $name = 'apiuser', array $ips = []): void
    {
        ApiCredential::create(['organization_id' => $org, 'username' => $name, 'password_hash' => Hash::make('Api-Secret-123'), 'user_level' => $level,
            'permissions' => $permissions, 'allowed_ips' => $ips, 'active' => true]);
    }

    private function makeList(int $org, string $name): object
    {
        return (object) ['id' => DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => $name, 'fields' => '[]'])];
    }

    private function api(string $api, array $params): \Illuminate\Testing\TestResponse
    {
        return $this->post('/api/v1/vicidial/'.$api, $params + ['user' => 'apiuser', 'pass' => 'Api-Secret-123', 'source' => 'test']);
    }

    public function test_replies_are_plain_text_and_a_wrong_login_looks_the_same_as_an_unknown_user(): void
    {
        [, $org] = $this->member();
        $this->apiUser($org->id, ['api_access', 'view_reports']);
        $this->api('non-agent', ['function' => 'version'])->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertSee('VERSION:', false);
        $bad = $this->api('non-agent', ['function' => 'users_list', 'pass' => 'nope'])->getContent();
        $unknown = $this->api('non-agent', ['function' => 'users_list', 'user' => 'nobody'])->getContent();
        self::assertStringStartsWith('ERROR: auth USER DOES NOT HAVE PERMISSION', $bad);
        self::assertStringStartsWith('ERROR: auth USER DOES NOT HAVE PERMISSION', $unknown);
        $this->api('non-agent', [])->assertSee('ERROR: NO FUNCTION SPECIFIED', false);
        $this->api('non-agent', ['function' => 'rm_rf'])->assertSee('ERROR: rm_rf NOT VALID', false);
        $this->api('non-agent', ['function' => 'users_list', 'source' => ''])->assertSee('SOURCE IS MISSING', false);
    }

    public function test_failed_logins_are_limited_and_an_ip_allow_list_is_enforced(): void
    {
        [, $org] = $this->member();
        RateLimiter::clear('vicidial-api-fail:127.0.0.1|apiuser');
        $this->apiUser($org->id, ['api_access', 'view_reports'], 9, 'apiuser', ['10.9.9.9']);
        $this->api('non-agent', ['function' => 'users_list'])->assertSee('ERROR: auth', false);
        DB::table('api_credentials')->update(['allowed_ips' => '[]']);
        for ($i = 0; $i < 10; $i++) {
            $this->api('non-agent', ['function' => 'users_list', 'pass' => 'wrong']);
        }
        $this->api('non-agent', ['function' => 'users_list'])->assertSee('TOO MANY FAILED ATTEMPTS', false);
        RateLimiter::clear('vicidial-api-fail:127.0.0.1|apiuser');
    }

    public function test_level_and_permission_flags_gate_every_function(): void
    {
        [, $org] = $this->member();
        $this->apiUser($org->id, ['api_access'], 9);
        $this->api('non-agent', ['function' => 'users_list'])->assertSee('USER DOES NOT HAVE PERMISSION', false);
        DB::table('api_credentials')->update(['permissions' => json_encode(['api_access', 'view_reports']), 'user_level' => 5]);
        $this->api('non-agent', ['function' => 'users_list'])->assertSee('USER DOES NOT HAVE PERMISSION', false);
        DB::table('api_credentials')->update(['user_level' => 9]);
        $this->api('non-agent', ['function' => 'users_list', 'stage' => 'csv', 'header' => 'YES'])->assertSee('user,full_name,user_group,user_level,active,email', false);
        $this->api('agent', ['function' => 'external_pause', 'value' => 'PAUSE', 'agent_user' => '1'])->assertSee('USER DOES NOT HAVE PERMISSION', false);
    }

    public function test_leads_are_added_found_updated_and_a_do_not_call_number_is_refused(): void
    {
        [, $org] = $this->member();
        $this->apiUser($org->id, ['api_access', 'view_reports', 'modify_leads', 'modify_lists', 'delete_from_dnc']);
        $list = $this->makeList($org->id, 'API list');

        $added = $this->api('non-agent', ['function' => 'add_lead', 'phone_number' => '2125550143', 'list_id' => $list->id, 'first_name' => 'Ada', 'last_name' => 'Lovelace'])->getContent();
        self::assertStringContainsString('SUCCESS: add_lead LEAD HAS BEEN ADDED - 12125550143|apiuser|'.$list->id.'|', $added);
        preg_match('/\|(\d+)\|0\s*$/', $added, $m);
        $id = $m[1];
        $this->api('non-agent', ['function' => 'add_lead', 'phone_number' => '2125550143', 'list_id' => $list->id])->assertSee('DUPLICATE PHONE NUMBER IN LIST', false);
        $this->api('non-agent', ['function' => 'add_lead', 'phone_number' => '123', 'list_id' => $list->id])->assertSee('ERROR: add_lead', false);
        $this->api('non-agent', ['function' => 'add_lead', 'phone_number' => '2125550199', 'list_id' => 999999])->assertSee('LIST DOES NOT EXIST', false);

        $this->api('non-agent', ['function' => 'lead_search', 'phone_number' => '212-555-0143'])->assertSee('|1|'.$id, false);
        $info = $this->api('non-agent', ['function' => 'lead_all_info', 'lead_id' => $id, 'stage' => 'csv', 'header' => 'YES'])->getContent();
        self::assertStringContainsString('Ada', $info);
        self::assertStringContainsString('lead_id', $info);
        $this->api('non-agent', ['function' => 'update_lead', 'lead_id' => $id, 'first_name' => 'Augusta'])->assertSee('LEAD HAS BEEN UPDATED', false);
        $this->api('non-agent', ['function' => 'lead_field_info', 'lead_id' => $id, 'field_name' => 'first_name'])->assertSee('Augusta', false);
        $this->api('non-agent', ['function' => 'lead_field_info', 'lead_id' => $id, 'field_name' => 'ssn'])->assertSee('INVALID FIELD NAME', false);

        $this->api('non-agent', ['function' => 'add_dnc_phone', 'phone_number' => '2125550177', 'campaign_id' => 'SYSTEM_INTERNAL'])->assertSee('DNC NUMBER HAS BEEN ADDED', false);
        $this->api('non-agent', ['function' => 'add_dnc_phone', 'phone_number' => '2125550177', 'campaign_id' => 'SYSTEM_INTERNAL'])->assertSee('ALREADY EXISTS', false);
        $this->api('non-agent', ['function' => 'add_lead', 'phone_number' => '2125550177', 'list_id' => $list->id])->assertSee('SUPPRESSED OR ON THE DO NOT CALL LIST', false);
        $this->api('non-agent', ['function' => 'check_phone_number', 'phone_number' => '2125550177', 'dnc_check' => 'Y'])->assertSee('|0|DNC', false);
        $this->api('non-agent', ['function' => 'delete_dnc_phone', 'phone_number' => '2125550177', 'campaign_id' => 'SYSTEM_INTERNAL'])->assertSee('DNC NUMBER HAS BEEN DELETED', false);

        $this->api('non-agent', ['function' => 'update_lead', 'lead_id' => $id, 'delete_lead' => 'Y'])->assertSee('LEAD HAS BEEN DELETED', false);
        $this->api('non-agent', ['function' => 'lead_all_info', 'lead_id' => $id])->assertSee('NO MATCHES FOUND', false);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'api.non-agent.add_lead']);
    }

    public function test_an_api_user_never_reaches_another_organizations_leads(): void
    {
        [, $org] = $this->member();
        $this->apiUser($org->id, ['api_access', 'view_reports']);
        $other = \App\Modules\Organizations\Organization::create(['name' => (string) \Illuminate\Support\Str::uuid()])->id;
        $list = $this->makeList($other, 'Theirs');
        $lead = DB::table('lead_records')->insertGetId(['organization_id' => $other, 'list_id' => $list->id, 'subject_ref' => 'sub_x', 'attributes' => json_encode(['phone_number' => '12125550111']), 'provenance' => 'api']);
        $this->api('non-agent', ['function' => 'lead_all_info', 'lead_id' => $lead])->assertSee('NO MATCHES FOUND', false);
        $this->api('non-agent', ['function' => 'lead_search', 'phone_number' => '2125550111'])->assertSee('|0|', false);
    }

    public function test_the_agent_api_pauses_and_logs_out_a_signed_in_agent_only(): void
    {
        [$user, $org] = $this->member();
        $this->apiUser($org->id, ['agent_api_access']);
        $this->api('agent', ['function' => 'external_pause', 'value' => 'PAUSE', 'agent_user' => $user->email])->assertSee('agent_user IS NOT LOGGED IN', false);
        DB::table('sessions')->insert(['id' => 'sess-api-test', 'user_id' => $user->id, 'ip_address' => '127.0.0.1', 'user_agent' => 't', 'payload' => '', 'last_activity' => now()->timestamp]);
        $this->api('agent', ['function' => 'external_pause', 'value' => 'MAYBE', 'agent_user' => $user->email])->assertSee('value MUST BE PAUSE OR RESUME', false);
        $this->api('agent', ['function' => 'calls_in_queue_count', 'value' => 'DISPLAY'])->assertSee('SUCCESS: calls_in_queue_count - 0', false);
        $this->api('agent', ['function' => 'logout', 'value' => 'LOGOUT', 'agent_user' => $user->email])->assertSee('SUCCESS: logout function set - LOGOUT|', false);
        self::assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->api('agent', ['function' => 'dial_the_world'])->assertSee('NOT VALID', false);
    }

    public function test_api_users_are_managed_by_an_admin_and_the_password_is_shown_once(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $created = $this->postJson('/api/v1/organizations/'.$org->id.'/api-users', ['username' => 'crm.sync', 'permissions' => ['api_access', 'view_reports'], 'user_level' => 8])->assertCreated();
        $password = $created->json('data.password');
        self::assertSame(20, strlen($password));
        $id = $created->json('data.id');
        self::assertStringNotContainsString($password, (string) DB::table('api_credentials')->where('id', $id)->value('password_hash'));
        $this->getJson('/api/v1/organizations/'.$org->id.'/api-users')->assertOk()->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.0.password_hash');
        $this->postJson('/api/v1/organizations/'.$org->id.'/api-users', ['username' => 'crm.sync'])->assertUnprocessable();
        $this->postJson('/api/v1/organizations/'.$org->id.'/api-users', ['username' => 'bad name!'])->assertUnprocessable();
        $this->postJson('/api/v1/organizations/'.$org->id.'/api-users', ['username' => 'okname', 'permissions' => ['root']])->assertUnprocessable();
        $this->post('/api/v1/vicidial/non-agent', ['function' => 'users_list', 'user' => 'crm.sync', 'pass' => $password, 'source' => 'crm'])->assertSee('|', false);
        $this->patchJson('/api/v1/organizations/'.$org->id.'/api-users/'.$id, ['active' => false])->assertOk();
        $this->post('/api/v1/vicidial/non-agent', ['function' => 'users_list', 'user' => 'crm.sync', 'pass' => $password, 'source' => 'crm'])->assertSee('ERROR: auth', false);
        $this->deleteJson('/api/v1/organizations/'.$org->id.'/api-users/'.$id)->assertOk();
        $this->assertDatabaseMissing('api_credentials', ['id' => $id]);
    }
}
