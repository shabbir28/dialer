<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DialPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $user;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->user = User::create(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'admin'])->refresh();
        $this->org->members()->attach($this->user, ['role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user, 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->root = '/api/v1/organizations/'.$this->org->id.'/';
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Phone']);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Phone 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $this->user->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1']]);
        foreach (['did_12125550100' => 'NYC', 'did_13105550100' => 'LA'] as $code => $name) {
            DB::table('inbound_destinations')->insert(['organization_id' => $this->org->id, 'code' => $code, 'name' => $name, 'kind' => 'did', 'status' => 'approved']);
        }
    }

    private function callerId(): string
    {
        $row = DB::table('call_control_actions')->where('organization_id', $this->org->id)->where('operation', 'click-to-call')->orderByDesc('id')->first();

        return (string) json_decode($row->parameters, true)['caller_id'];
    }

    public function test_area_code_rules_only_use_owned_numbers_and_choose_the_caller_id_on_dial(): void
    {
        $url = $this->root.'areacode-caller-ids';
        $this->postJson($url, ['areacode' => '212', 'caller_id' => '+1 415 555 0000'])->assertUnprocessable(); // not owned
        $this->postJson($url, ['areacode' => '055', 'caller_id' => '2125550100'])->assertUnprocessable();
        $id = $this->postJson($url, ['areacode' => '212', 'caller_id' => '+1 212 555 0100'])->assertCreated()->assertJsonPath('data.caller_id', '2125550100')->json('data.id');
        $this->postJson($url, ['areacode' => '212', 'caller_id' => '3105550100'])->assertStatus(409);
        $this->postJson($url, ['areacode' => '310', 'caller_id' => '3105550100'])->assertCreated();

        $this->postJson($this->root.'softphone/dial', ['destination' => '+12125550123'])->assertOk();
        self::assertSame('2125550100', $this->callerId());
        $this->postJson($this->root.'softphone/dial', ['destination' => '+13105550123'])->assertOk();
        self::assertSame('3105550100', $this->callerId());
        $this->postJson($this->root.'softphone/dial', ['destination' => '+16175550123'])->assertOk(); // no rule for 617
        self::assertNotSame('', $this->callerId());

        // The agent's own pick always wins; turning the rule off falls back to the default.
        $this->putJson($this->root.'softphone/caller-id', ['number' => '3105550100'])->assertOk();
        $this->postJson($this->root.'softphone/dial', ['destination' => '+12125550123'])->assertOk();
        self::assertSame('3105550100', $this->callerId());
        Cache::flush();
        $this->patchJson($url.'/'.$id, ['active' => false])->assertOk();
        $this->postJson($this->root.'softphone/dial', ['destination' => '+12125550123'])->assertOk();
        self::assertNotSame('2125550100', $this->callerId());
        $this->deleteJson($url.'/'.$id)->assertOk();
        self::assertSame(1, DB::table('identity_audit_events')->where('action', 'areacode-cid.archived')->count());
    }

    public function test_presets_are_managed_by_admins_and_listed_for_agents_when_active(): void
    {
        $url = $this->root.'dial-presets';
        $id = $this->postJson($url, ['name' => 'Support line', 'number' => '+1 555 010 0000'])->assertCreated()->json('data.id');
        $this->postJson($url, ['name' => 'support LINE', 'number' => '+15550100001'])->assertStatus(409);
        $this->postJson($url, ['name' => 'Bad', 'number' => 'abc'])->assertUnprocessable();
        $this->postJson($url, ['name' => 'Off', 'number' => '+15550100002', 'active' => false])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->root.'softphone/presets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Support line');
        $this->patchJson($url.'/'.$id, ['active' => false])->assertOk();
        $this->getJson($this->root.'softphone/presets')->assertJsonCount(0, 'data');
        $other = Organization::create(['name' => (string) Str::uuid()]);
        $this->patchJson('/api/v1/organizations/'.$other->id.'/dial-presets/'.$id, ['active' => true])->assertNotFound();
    }
}
