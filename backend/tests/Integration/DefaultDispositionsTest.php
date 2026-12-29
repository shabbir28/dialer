<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Callbacks\DefaultDispositions;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

final class DefaultDispositionsTest extends WorkspaceTestCase
{
    private function disposition(int $org, string $name, string $code, array $extra = []): int
    {
        return DB::table('configuration_records')->insertGetId(['organization_id' => $org, 'kind' => 'disposition-codes', 'name' => $name, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['code' => $code, 'category' => 'Other', 'position' => 3] + $extra)]);
    }

    public function test_the_standard_dispositions_are_added_once_and_existing_ones_are_never_edited(): void
    {
        [, $organization] = $this->member();
        $org = $organization->id;
        // The workspace already has Call Back, Transfer and Answering machine under other names or codes.
        $callback = $this->disposition($org, 'Call Back', 'cb', ['category' => 'Callback', 'campaign_id' => 1]);
        $transfer = $this->disposition($org, 'Transfer', 'xfer');
        $machine = $this->disposition($org, 'Answering machine', 'am', ['campaign_id' => 2, 'campaign_ids' => [3, 6]]);
        $before = DB::table('configuration_records')->whereIn('id', [$callback, $transfer, $machine])->orderBy('id')->get(['id', 'name', 'fields', 'version', 'updated_at'])->toArray();

        self::assertSame(['Not Interested', 'Customer Hangup'], DefaultDispositions::ensure($org));
        self::assertEquals($before, DB::table('configuration_records')->whereIn('id', [$callback, $transfer, $machine])->orderBy('id')->get(['id', 'name', 'fields', 'version', 'updated_at'])->toArray(), 'the existing ones were not touched');

        $new = ConfigurationRecord::where('organization_id', $org)->where('kind', 'disposition-codes')->where('name', 'Not Interested')->firstOrFail();
        self::assertSame('Not_Interested', $new->fields['code']);
        self::assertSame('No contact', $new->fields['category']);
        self::assertSame('Yes', $new->fields['declined']);
        self::assertArrayNotHasKey('campaign_id', $new->fields, 'shared by every campaign until narrowed');
        self::assertSame(4, $new->fields['position']);

        // A second run adds nothing; a different workspace is unaffected until it runs the command itself.
        self::assertSame([], DefaultDispositions::ensure($org));
        self::assertSame(5, ConfigurationRecord::where('organization_id', $org)->where('kind', 'disposition-codes')->count());
        $this->artisan('dialer:add-default-dispositions', ['organization' => $org])->expectsOutputToContain('Nothing to add')->assertSuccessful();
    }

    public function test_an_empty_workspace_gets_all_five(): void
    {
        [, $organization] = $this->member();
        self::assertSame(['Not Interested', 'Transferred', 'Callback', 'Customer Hangup', 'Answering Machine'], DefaultDispositions::ensure($organization->id));
        $positions = ConfigurationRecord::where('organization_id', $organization->id)->where('kind', 'disposition-codes')->orderBy('id')->get()->map(fn ($r) => $r->fields['position'])->all();
        self::assertSame([1, 2, 3, 4, 5], $positions);
    }

    public function test_a_disposition_saved_without_a_position_goes_to_the_end_of_the_menu(): void
    {
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $url = '/api/v1/organizations/'.$organization->id.'/configuration/disposition-codes';
        $first = $this->postJson($url, ['name' => 'Not Interested', 'fields' => ['code' => 'nd', 'category' => 'Not interested']])->assertCreated();
        $second = $this->postJson($url, ['name' => 'Wrong Number', 'fields' => ['code' => 'wr', 'category' => 'Wrong number']])->assertCreated();
        self::assertSame(1, $first->json('data.fields.position'));
        self::assertSame(2, $second->json('data.fields.position'));
    }

    public function test_editing_a_disposition_keeps_its_position_and_hot_key(): void
    {
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $url = '/api/v1/organizations/'.$organization->id.'/configuration/disposition-codes';
        $this->postJson($url, ['name' => 'Sale Made', 'fields' => ['code' => 'se', 'category' => 'Sale']])->assertCreated();
        $id = $this->postJson($url, ['name' => 'Callback', 'fields' => ['code' => 'ck', 'category' => 'Callback', 'position' => 7, 'shortcut' => '5']])->assertCreated()->json('data.id');
        $saved = $this->patchJson($url.'/'.$id, ['expected_version' => 1, 'name' => 'Call back', 'fields' => ['code' => 'ck', 'category' => 'Callback']])->assertOk();
        self::assertSame(7, $saved->json('data.fields.position'));
        self::assertSame('5', $saved->json('data.fields.shortcut'));
    }
}
