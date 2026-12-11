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
}
