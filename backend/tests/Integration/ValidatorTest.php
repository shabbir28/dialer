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
        // The Transfer page says "None" for the Validators group (no route), so a validator is offered nobody.
        $this->assertSame([], $this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'));
        // Sent to the campaign of the team lead, the validator is offered the team lead only, never agents or Super Admins.
        $this->asMember($super);
        $this->putJson($base.'/campaign-transfers/'.$group, ['target_campaign_id' => $campaign])->assertOk();
        $this->asMember($validator);
        $numbers = collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->all();
        $this->assertSame(['4003'], $numbers);

        $this->asMember($agent);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.validator', false);
        $this->assertSame([], $this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'), 'an agent whose group says None is offered nobody');
        // A Super Admin has no campaign and is not limited.
        $this->asMember($super);
        $numbers = collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->sort()->values()->all();
        $this->assertSame(['4001', '4002', '4003'], $numbers);
    }

    public function test_the_transfer_page_limits_an_agent_to_the_people_of_the_campaign_or_user_group_set_for_their_group(): void
    {
        [$super, $organization] = $this->member();
        $org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $closer = $this->postJson($base.'/campaigns', ['code' => 'JRC', 'name' => 'Jr Closer', 'kind' => 'outreach', 'parent_id' => $campaign])->assertCreated()->json('data.id');
        $valid = $this->postJson($base.'/campaigns', ['code' => 'VAL', 'name' => 'Validators', 'kind' => 'outreach', 'parent_id' => $campaign])->assertCreated()->json('data.id');
        $sender = $this->person($org, 'Sender', 'agent', $closer, '5001');
        $this->person($org, 'Valid', 'agent', $valid, '5002');
        $other = $this->person($org, 'Other', 'agent', $closer, '5003');
        $this->line($org, '5004', $super->id);

        // No route yet (the Transfer page says None): the agent is offered nobody, and no workspace queue.
        $this->asMember($sender);
        $none = $this->getJson($base.'/softphone/transfer-targets')->assertOk();
        $this->assertSame([], $none->json('data.extensions'));
        $none->assertJsonCount(0, 'data.queues');

        $this->asMember($super);
        $this->putJson($base.'/campaign-transfers/'.$closer, ['target_campaign_id' => $valid])->assertOk();

        $this->asMember($sender);
        $targets = $this->getJson($base.'/softphone/transfer-targets')->assertOk();
        $this->assertSame(['5002'], collect($targets->json('data.extensions'))->pluck('number')->all());
        $targets->assertJsonCount(0, 'data.queues');
        // The server refuses an extension outside the destination, even when typed in by hand.
        $this->postJson($base.'/softphone/transfer', ['extension' => '5003'])->assertUnprocessable();
        $this->postJson($base.'/softphone/queue-transfer', ['queue' => 'org'.$org.'support'])->assertUnprocessable();

        // A second member of the same group follows the same route; a member of a group set to None is offered nobody.
        $this->asMember($other);
        $this->assertSame(['5002'], collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->all());
        $free = $this->person($org, 'Free', 'agent', $campaign, '5005');
        $this->asMember($free);
        $this->assertSame([], $this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'));
        // A Super Admin has no campaign and is not limited.
        $this->asMember($super);
        $numbers = collect($this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.extensions'))->pluck('number')->sort()->values()->all();
        $this->assertSame(['5001', '5002', '5003', '5005'], $numbers);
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
        // A caller who rings an agent's own number and gets no answer waits in that agent's campaign queue, not in another campaign's.
        $agentLine = DB::table('configuration_records')->where('organization_id', $org)->where('kind', 'extension-profiles')->where('fields->number', '4002')->first();
        DB::table('configuration_records')->where('id', $agentLine->id)->update(['fields' => json_encode(array_merge(json_decode($agentLine->fields, true), ['caller_id' => '2055550142']))]);
        $validatorLine = DB::table('configuration_records')->where('organization_id', $org)->where('kind', 'extension-profiles')->where('fields->number', '4001')->first();
        DB::table('configuration_records')->where('id', $validatorLine->id)->update(['fields' => json_encode(array_merge(json_decode($validatorLine->fields, true), ['caller_id' => '2055550143']))]);
        app(\App\Modules\Agents\ExtensionRouting::class)->sync();
        $plan = (string) file_get_contents($routes);
        self::assertMatchesRegularExpression('/exten => 2055550142,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Dial\(PJSIP\/4002,30\)\n same => n,Queue\(org'.$org.'c'.$campaign.',,,,60\)/', $plan);
        // A validator's own number rings only them; with no answer the caller hears a message and never reaches anyone else.
        self::assertMatchesRegularExpression('/exten => 2055550143,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Dial\(PJSIP\/4001,40\)\n same => n,Answer\(\)\n same => n,Playback\(vm-nobodyavail/', $plan);
        array_map('unlink', [$queues, $routes]);
    }

    public function test_a_number_that_belongs_to_one_agent_rings_that_agent_even_when_it_is_also_a_campaign_number(): void
    {
        [$super, $organization] = $this->member();
        $org = $organization->id;
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->person($org, 'One', 'agent', $campaign, '4002');
        $this->person($org, 'Two', 'agent', $campaign, '4003');
        $own = DB::table('configuration_records')->where('organization_id', $org)->where('kind', 'extension-profiles')->where('fields->number', '4002')->first();
        DB::table('configuration_records')->where('id', $own->id)->update(['fields' => json_encode(array_merge(json_decode($own->fields, true), ['caller_id' => '2055550150']))]);
        $shared = DB::table('configuration_records')->where('organization_id', $org)->where('kind', 'extension-profiles')->where('fields->number', '4003')->first();
        DB::table('configuration_records')->where('id', $shared->id)->update(['fields' => json_encode(array_merge(json_decode($shared->fields, true), ['caller_id' => '2055550151']))]);
        foreach (['2055550150', '2055550151', '2055550152'] as $did) {
            DB::table('campaign_dids')->insert(['organization_id' => $org, 'campaign_id' => $campaign, 'did' => $did, 'scope' => 'campaign', 'created_at' => now(), 'updated_at' => now()]);
        }
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.did_routes_file' => $routes, 'dialer.softphone.queues_file' => tempnam(sys_get_temp_dir(), 'q'), 'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.secret' => 'synthetic-secret']);
        app(\App\Modules\Agents\ExtensionRouting::class)->sync();
        $plan = (string) file_get_contents($routes);
        self::assertMatchesRegularExpression('/exten => 2055550150,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Dial\(PJSIP\/4002,30\)\n same => n,Queue\(/', $plan, 'a number that is one agent\'s own caller ID rings that agent');
        self::assertMatchesRegularExpression('/exten => 2055550151,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Dial\(PJSIP\/4003,30\)/', $plan);
        self::assertMatchesRegularExpression('/exten => 2055550152,1,NoOp.*\n(?: same => n,MixMonitor.*\n)? same => n,Queue\(org'.$org.'c'.$campaign.',,,,60\)/', $plan, 'a campaign number nobody owns stays a campaign queue');
        unlink($routes);
    }
}
