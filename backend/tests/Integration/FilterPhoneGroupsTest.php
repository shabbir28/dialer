<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class FilterPhoneGroupsTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/inbound/filter-phone-groups'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['code' => 'VIP', 'name' => 'VIP callers', 'description' => 'Allowed callers', ...$more];
    }

    public function test_groups_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body())->assertCreated()->assertJsonPath('data.revision', 1)->assertJsonPath('data.phones_count', 0);
        $this->postJson($this->url(), $this->body())->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'bad id']))->assertStatus(422);
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));
        $edit = array_diff_key($this->body(['name' => 'Renamed', 'expected_revision' => 1]), ['code' => 1]);
        $this->putJson($this->url('/VIP'), $edit)->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($this->url('/VIP'), $edit)->assertStatus(409);
        $this->deleteJson($this->url('/VIP'))->assertOk();
        $this->getJson($this->url('/VIP'))->assertNotFound();
    }

    public function test_numbers_are_added_as_digits_without_duplicates_and_can_be_removed(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body())->assertCreated();
        $add = $this->postJson($this->url('/VIP/numbers'), ['numbers' => ['(555) 010-0001', '5550100001', '+1 555 010 0002', 'abc', '12']])->assertOk();
        $this->assertSame(2, $add->json('data.added'));
        $this->assertSame(1, $add->json('data.duplicates'));
        $this->assertSame(2, $add->json('data.invalid'));
        $this->assertSame(2, $this->getJson($this->url('/VIP'))->json('data.phones_count'));
        $this->assertSame(['5550100001'], array_column($this->getJson($this->url('/VIP/numbers?search=555'))->assertOk()->json('data'), 'number'));
        $del = $this->postJson($this->url('/VIP/numbers/delete'), ['numbers' => ['555-010-0001', '9990000000']])->assertOk();
        $this->assertSame(1, $del->json('data.deleted'));
        $this->assertSame(1, $del->json('data.not_found'));
        $this->postJson($this->url('/VIP/numbers'), ['numbers' => []])->assertStatus(422);
        $this->assertSame(1, DB::table('filter_phone_numbers')->count());
        $this->deleteJson($this->url('/VIP'))->assertOk();
        $this->assertSame(0, DB::table('filter_phone_numbers')->count(), 'numbers go with their group');
    }

    public function test_a_group_a_did_uses_cannot_be_deleted_and_a_did_needs_an_existing_group(): void
    {
        $this->boot();
        $did = DB::table('inbound_destinations')->insertGetId(['organization_id' => $this->org, 'name' => 'Line', 'code' => 'did_15551230000', 'kind' => 'did']);
        $didUrl = '/api/v1/organizations/'.$this->org.'/inbound/dids/'.$did;
        $set = fn (array $s, int $v) => $this->putJson($didUrl, ['expected_version' => $v, 'settings' => ['did_route' => 'EXTEN', 'extension' => '1', 'filter_inbound_number' => 'GROUP', 'filter_action' => 'EXTEN', 'filter_extension' => '2', ...$s]]);
        $set(['filter_phone_group_id' => 'VIP'], 0)->assertStatus(422);
        $this->postJson($this->url(), $this->body())->assertCreated();
        $set(['filter_phone_group_id' => 'VIP'], 0)->assertOk();
        $this->deleteJson($this->url('/VIP'))->assertStatus(422);
        $this->putJson($didUrl, ['expected_version' => 1, 'settings' => ['filter_inbound_number' => 'DISABLED', 'filter_phone_group_id' => '']])->assertOk();
        $this->deleteJson($this->url('/VIP'))->assertOk();
    }
}
