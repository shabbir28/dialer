<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TeamGroupAssignmentTest extends WorkspaceTestCase
{
    public function test_a_group_needs_no_branch_and_holds_a_campaign_numbers_and_a_routing_choice(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => 'ZZ'.Str::random(4), 'name' => 'Closers', 'kind' => 'service', 'created_at' => now(), 'updated_at' => now()]);
        $foreignCampaign = DB::table('campaigns')->insertGetId(['organization_id' => $other->id, 'code' => 'ZZ'.Str::random(4), 'name' => 'Foreign', 'kind' => 'service', 'created_at' => now(), 'updated_at' => now()]);
        $did = fn (int $tenant, string $name, string $number, string $status = 'approved') => DB::table('inbound_destinations')->insertGetId([
            'organization_id' => $tenant, 'code' => 'did:+'.$number, 'name' => $name, 'kind' => 'did', 'status' => $status]);
        $sales = $did($org->id, 'Sales line', '15550100');
        $support = $did($org->id, 'Support line', '15550101');
        $draft = $did($org->id, 'Draft line', '15550102', 'draft');
        $foreign = $did($other->id, 'Foreign line', '15550103');

        $group = $this->postJson($base.'/teams', ['name' => 'Closers desk', 'campaign_id' => $campaign, 'active' => true, 'call_routing' => 'best_performance', 'did_ids' => [$sales]])
            ->assertCreated()->assertJsonPath('data.branch_id', null)->assertJsonPath('data.campaign_id', $campaign)->assertJsonPath('data.call_routing', 'best_performance')
            ->assertJsonPath('data.dids.0.name', 'Sales line')->assertJsonPath('data.dids.0.number', '+15550100')->json('data.id');
        $this->postJson($base.'/teams', ['name' => 'Plain group'])->assertCreated()->assertJsonPath('data.call_routing', 'longest_idle')->assertJsonPath('data.active', true)->assertJsonPath('data.did_ids', []);
        $this->postJson($base.'/teams', ['name' => 'closers DESK'])->assertConflict(); // names stay unique without a branch

        // Rejected: a number another group holds, an unapproved or foreign number, a foreign campaign, an unknown routing choice.
        $this->postJson($base.'/teams', ['name' => 'Second', 'did_ids' => [$sales]])->assertUnprocessable()->assertJsonPath('error.details.did_ids.0', fn ($m) => str_contains($m, 'Closers desk'));
        foreach ([[$draft], [$foreign]] as $ids) {
            $this->postJson($base.'/teams', ['name' => 'Third', 'did_ids' => $ids])->assertUnprocessable();
        }
        $this->postJson($base.'/teams', ['name' => 'Fourth', 'campaign_id' => $foreignCampaign])->assertUnprocessable();
        $this->postJson($base.'/teams', ['name' => 'Fifth', 'call_routing' => 'whoever'])->assertUnprocessable();

        // The same group keeps its own number when saved again, and can swap it.
        $this->patchJson($base.'/teams/'.$group, ['did_ids' => [$sales, $support], 'active' => false])->assertOk()->assertJsonPath('data.active', false)
            ->assertJsonCount(2, 'data.dids');
        $listed = $this->getJson($base.'/teams')->assertOk()->json('data');
        self::assertSame(['Sales line', 'Support line'], array_column($listed[array_search('Closers desk', array_column($listed, 'name'))]['dids'], 'name'));
        $numbers = collect($this->getJson($base.'/team-numbers')->assertOk()->json('data'))->keyBy('id');
        self::assertSame('Closers desk', $numbers[$sales]['group']['name']);
        self::assertSame('Closers desk', $numbers[$support]['group']['name']);
        self::assertArrayNotHasKey($draft, $numbers->all());
        self::assertArrayNotHasKey($foreign, $numbers->all());

        $this->asMember($outsider);
        $this->getJson('/api/v1/organizations/'.$org->id.'/team-numbers')->assertNotFound();
    }
}
