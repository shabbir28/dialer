<?php

declare(strict_types=1);

namespace Tests\Integration;

final class LeadListIdTest extends WorkspaceTestCase
{
    public function test_lists_get_vicidial_style_ids_from_1001_and_an_id_can_be_chosen(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $url = '/api/v1/organizations/'.$org->id.'/lead-lists';

        $first = $this->postJson($url, ['name' => 'First'])->assertCreated()->json('data.id');
        $this->assertGreaterThanOrEqual(1001, $first);
        $this->postJson($url, ['name' => 'Second'])->assertCreated()->assertJsonPath('data.id', $first + 1);
        $this->postJson($url, ['name' => 'Chosen', 'list_id' => $first + 50])->assertCreated()->assertJsonPath('data.id', $first + 50);
        $this->postJson($url, ['name' => 'After'])->assertCreated()->assertJsonPath('data.id', $first + 51);

        $this->postJson($url, ['name' => 'Taken', 'list_id' => $first])->assertUnprocessable();
        $this->postJson($url, ['name' => 'Low', 'list_id' => 999])->assertUnprocessable();
        $this->postJson($url, ['name' => 'Text', 'list_id' => 'abc'])->assertUnprocessable();
    }

    public function test_the_new_list_form_is_offered_the_id_the_list_would_get_and_only_list_managers_see_it(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $url = '/api/v1/organizations/'.$org->id.'/lead-lists';

        $last = $this->postJson($url, ['name' => 'Last'])->assertCreated()->json('data.id');
        $this->getJson($url.'/next-id')->assertOk()->assertJsonPath('data.list_id', $last + 1)->assertJsonStructure(['meta' => ['request_id']]);
        $this->postJson($url, ['name' => 'Typed', 'list_id' => $last + 10])->assertCreated();
        $next = $this->getJson($url.'/next-id')->assertOk()->json('data.list_id');
        $this->assertSame($last + 11, $next);
        $this->postJson($url, ['name' => 'Offered'])->assertCreated()->assertJsonPath('data.id', $next);

        // A member of the same organization who may read lists but not make them.
        [$viewer] = $this->member('viewer', 'auditor');
        \Illuminate\Support\Facades\DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $this->asMember($viewer);
        $this->getJson($url)->assertOk();
        $this->postJson($url, ['name' => 'Blocked'])->assertForbidden();
        $this->getJson($url.'/next-id')->assertForbidden();
    }
}
