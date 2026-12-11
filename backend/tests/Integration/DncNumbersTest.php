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
        $this->getJson($url.'/download')->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.numbers.1', '13105550002');
        $this->postJson($url, ['mode' => 'delete', 'numbers' => ['2145550001', '2125550009']])->assertOk()->assertJsonPath('data.deleted', 1)->assertJsonPath('data.not_listed', 1);
        $this->getJson($url)->assertJsonCount(1, 'data');
        $this->postJson($url, ['mode' => 'nope', 'numbers' => ['2145550001']])->assertStatus(422);
        $this->postJson($url, ['mode' => 'add', 'numbers' => []])->assertStatus(422);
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
}
