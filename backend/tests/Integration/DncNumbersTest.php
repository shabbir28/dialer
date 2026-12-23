<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class DncNumbersTest extends WorkspaceTestCase
{
    public function test_numbers_are_added_searched_downloaded_and_deleted(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/dnc-numbers';
        $this->postJson($url, ['mode' => 'add', 'numbers' => ['(214) 555-0001', '2145550001', '+1 310 555 0002', 'abc', '12']])->assertOk()
            ->assertJsonPath('data.added', 2)->assertJsonPath('data.already_listed', 1)->assertJsonPath('data.invalid', 2);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($url.'?search=214-555-0001')->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '12145550001');
        $this->getJson($url.'?search=999')->assertJsonCount(0, 'data');
        $this->getJson($url.'?search=0002')->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '13105550002');
        $this->getJson($url.'?search=555')->assertJsonCount(2, 'data');
        $this->getJson($url.'?search=55')->assertJsonCount(0, 'data');
        $this->getJson($url.'/download')->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.numbers.1', '13105550002');
        $this->postJson($url, ['mode' => 'delete', 'numbers' => ['2145550001', '2125550009']])->assertOk()->assertJsonPath('data.deleted', 1)->assertJsonPath('data.not_listed', 1);
        $this->getJson($url)->assertJsonCount(1, 'data');
        $this->postJson($url, ['mode' => 'nope', 'numbers' => ['2145550001']])->assertStatus(422);
        $this->postJson($url, ['mode' => 'add', 'numbers' => []])->assertStatus(422);
    }

    public function test_the_all_campaigns_choices_change_several_campaign_lists_at_once(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id;
        $a = $this->postJson($base.'/campaigns', ['code' => 'ALLA', 'name' => 'A', 'kind' => 'outreach', 'options' => ['vicidial' => ['use_campaign_dnc' => 'Y']]])->assertCreated()->json('data.id');
        $b = $this->postJson($base.'/campaigns', ['code' => 'ALLB', 'name' => 'B', 'kind' => 'outreach', 'options' => ['vicidial' => ['active' => 'N']]])->assertCreated()->json('data.id');
        $c = $this->postJson($base.'/campaigns', ['code' => 'ALLC', 'name' => 'C', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $count = fn (int $campaign): int => DB::table('dnc_numbers')->where('campaign_id', $campaign)->count();
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'list' => 'ALL_DNC_CAMPAIGNS', 'numbers' => ['214-555-0001']])->assertOk()->assertJsonPath('data.added', 1)->assertJsonPath('data.lists', 1);
        self::assertSame([1, 0, 0], [$count($a), $count($b), $count($c)]);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'list' => 'ALL_ACTIVE_CAMPAIGNS', 'numbers' => ['214-555-0002']])->assertOk()->assertJsonPath('data.lists', 2);
        self::assertSame([2, 0, 1], [$count($a), $count($b), $count($c)]);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'list' => 'ALL_CAMPAIGNS', 'numbers' => ['214-555-0003']])->assertOk()->assertJsonPath('data.added', 3)->assertJsonPath('data.lists', 3);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'delete', 'list' => 'ALL_CAMPAIGNS', 'numbers' => ['214-555-0003']])->assertOk()->assertJsonPath('data.deleted', 3);
        self::assertSame([2, 0, 1], [$count($a), $count($b), $count($c)]);
        self::assertSame(0, DB::table('dnc_numbers')->whereNull('campaign_id')->count());   // the internal list is never touched by these choices
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'list' => 'EVERYTHING', 'numbers' => ['2145550009']])->assertStatus(422);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'list' => 'ALL_CAMPAIGNS', 'campaign_id' => $a, 'numbers' => ['2145550009']])->assertStatus(422);
    }

    public function test_a_viewer_can_read_but_not_change_and_other_workspaces_are_separate(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/dnc-numbers';
        $this->postJson($url, ['mode' => 'add', 'numbers' => ['2145550001']])->assertOk();
        [$other, $otherOrg] = $this->member('viewer');
        $this->asMember($other);
        $this->getJson('/api/v1/organizations/'.$otherOrg->id.'/dnc-numbers')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/organizations/'.$otherOrg->id.'/dnc-numbers', ['mode' => 'add', 'numbers' => ['2145550002']])->assertForbidden();
        $this->getJson($url)->assertStatus(404);
        $this->assertSame(1, DB::table('dnc_numbers')->count());
    }

    public function test_campaign_dnc_lists_are_separate_from_the_internal_list_and_stop_dialing(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id;
        $a = $this->postJson($base.'/campaigns', ['code' => 'CAMPA', 'name' => 'A', 'kind' => 'outreach', 'options' => ['vicidial' => ['use_campaign_dnc' => 'Y']]])->assertCreated()->json('data.id');
        $b = $this->postJson($base.'/campaigns', ['code' => 'CAMPB', 'name' => 'B', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'campaign_id' => $a, 'numbers' => ['214-555-0001', '214-555-0002']])->assertOk()->assertJsonPath('data.added', 2);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'numbers' => ['214-555-0001']])->assertOk()->assertJsonPath('data.added', 1);   // the internal list is separate
        $this->postJson($base.'/dnc-numbers', ['mode' => 'add', 'campaign_id' => $b, 'numbers' => ['214-555-0001']])->assertOk()->assertJsonPath('data.added', 1);
        $this->getJson($base.'/dnc-numbers?campaign_id='.$a)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($base.'/dnc-numbers')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($base.'/dnc-numbers/download?campaign_id='.$a)->assertOk()->assertJsonPath('data.total', 2);
        $this->postJson($base.'/dnc-numbers', ['mode' => 'delete', 'campaign_id' => $a, 'numbers' => ['214-555-0002']])->assertOk()->assertJsonPath('data.deleted', 1);
        $this->getJson($base.'/dnc-numbers?campaign_id='.$a)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($base.'/dnc-numbers?campaign_id=999999')->assertNotFound();
        $this->assertTrue(\App\Modules\Compliance\DncNumbers::contains($org->id, '214-555-0001'));
        $this->assertFalse(\App\Modules\Compliance\DncNumbers::contains($org->id, '214-555-0002'), 'only the campaign list has it');
        $this->assertSame([], \App\Modules\Compliance\DncNumbers::forCampaign($org->id, $a, ['use_campaign_dnc' => 'N']), 'Use Campaign DNC List N ignores it');
        $this->assertCount(1, \App\Modules\Compliance\DncNumbers::forCampaign($org->id, $b, ['use_campaign_dnc' => 'N', 'use_other_campaign_dnc' => 'CAMPA']), 'Other Campaign DNC borrows another campaign\'s list');
    }

    public function test_every_list_at_once_shows_each_number_with_its_list_newest_first(): void
    {
        [$user, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$org->id;
        $a = $this->postJson($base.'/campaigns', ['code' => 'EVRA', 'name' => 'A', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $gone = $this->postJson($base.'/campaigns', ['code' => 'EVRB', 'name' => 'B', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        DB::table('dnc_numbers')->insert([
            ['organization_id' => $org->id, 'campaign_id' => null, 'phone' => '12145550001', 'added_by' => $user->id, 'created_at' => now()->subDays(3)],
            ['organization_id' => $org->id, 'campaign_id' => $a, 'phone' => '12145550002', 'added_by' => $user->id, 'created_at' => now()->subHour()],
            ['organization_id' => $org->id, 'campaign_id' => $gone, 'phone' => '12145550003', 'added_by' => $user->id, 'created_at' => now()],
            ['organization_id' => $other->id, 'campaign_id' => null, 'phone' => '12145550004', 'added_by' => $user->id, 'created_at' => now()],
        ]);
        DB::table('campaigns')->where('id', $gone)->update(['archived_at' => now()]);
        $url = $base.'/dnc-numbers?all=1';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.phone', '12145550002')->assertJsonPath('data.0.campaign_id', $a)
            ->assertJsonPath('data.1.phone', '12145550001')->assertJsonPath('data.1.campaign_id', null);
        $this->getJson($url.'&added_since='.urlencode(now()->subDay()->toIso8601String()))->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($url.'&search=0001')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.campaign_id', null);
        $this->getJson($base.'/dnc-numbers?campaign_id='.$a)->assertOk()->assertJsonPath('data.0.campaign_id', $a);
        $this->getJson($url.'&campaign_id='.$a)->assertUnprocessable();
        // A campaign together with its user groups' lists.
        $group = $this->postJson($base.'/campaigns', ['code' => 'EVRAG', 'name' => 'A group', 'kind' => 'outreach', 'parent_id' => $a])->assertCreated()->json('data.id');
        DB::table('dnc_numbers')->insert(['organization_id' => $org->id, 'campaign_id' => $group, 'phone' => '12145550005', 'added_by' => $user->id, 'created_at' => now()]);
        $this->getJson($base.'/dnc-numbers?campaign_id='.$a)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($base.'/dnc-numbers?campaign_id='.$a.'&with_groups=1')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.campaign_id', $group)->assertJsonPath('data.1.campaign_id', $a);
        $this->getJson($base.'/dnc-numbers?with_groups=1')->assertUnprocessable();
        $this->getJson($base.'/dnc-numbers?added_since=yesterday-ish')->assertUnprocessable();
    }
}
