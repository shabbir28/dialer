<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\Validators;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ValidatorTest extends WorkspaceTestCase
{
    private function line(int $org, string $number, ?int $user): void
    {
        DB::table('carrier_assets')->insert(['organization_id' => $org, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Line '.$number]);
        DB::table('configuration_records')->insert(['organization_id' => $org, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $user, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number])]);
    }

    private function person(int $org, string $name, string $role, ?int $campaign, string $extension): User
    {
        $user = User::create(['email' => Str::uuid().'@example.test', 'name' => $name, 'password' => Str::random(36), 'platform_role' => $role])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'role' => 'viewer']);
        if ($campaign !== null) {
            DB::table('campaign_assignments')->insert(['organization_id' => $org, 'user_id' => $user->id, 'campaign_id' => $campaign, 'created_at' => now()]);
        }
        $this->line($org, $extension, $user->id);

        return $user;
    }

    public function test_a_validator_gets_no_leads_and_is_not_offered_agents_or_super_admins_to_transfer_to(): void
    {
        [$super, $organization] = $this->member();
        $org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $group = $this->postJson($base.'/campaigns', ['code' => 'VAL', 'name' => 'Validators', 'kind' => 'outreach', 'parent_id' => $campaign])->assertCreated()->json('data.id');
        $validator = $this->person($org, 'Valid', 'agent', $group, '4001');
        $agent = $this->person($org, 'Plain', 'agent', $campaign, '4002');
        $lead = $this->person($org, 'Lead', 'team_lead', $campaign, '4003');
        $this->line($org, '4004', $super->id);

        self::assertSame([$validator->id], Validators::ids($org));
        $this->asMember($validator);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.validator', true);
        $numbers = collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->all();
        $this->assertSame(['4003'], $numbers);

        $this->asMember($agent);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.validator', false);
        $numbers = collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->sort()->values()->all();
        $this->assertSame(['4001', '4003', '4004'], $numbers);
    }

    public function test_a_validator_is_not_a_member_of_any_queue_but_still_rings_on_their_own_number(): void
    {
        [$super, $organization] = $this->member();
        $org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $group = $this->postJson($base.'/campaigns', ['code' => 'VAL', 'name' => 'Validators', 'kind' => 'outreach', 'parent_id' => $campaign])->assertCreated()->json('data.id');
        $this->person($org, 'Valid', 'agent', $group, '4001');
        $this->person($org, 'Plain', 'agent', $campaign, '4002');
        $queues = tempnam(sys_get_temp_dir(), 'q');
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.queues_file' => $queues, 'dialer.softphone.did_routes_file' => $routes, 'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.secret' => 'synthetic-secret']);
        app(\App\Modules\Agents\ExtensionRouting::class)->sync();
        $text = (string) file_get_contents($queues);
        self::assertStringNotContainsString('member => PJSIP/4001', $text, 'a validator is never rung by a queue');
        self::assertStringContainsString('member => PJSIP/4002', $text);
        array_map('unlink', [$queues, $routes]);
    }
}
