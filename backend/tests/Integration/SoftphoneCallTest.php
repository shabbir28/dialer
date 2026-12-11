<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\SoftphoneCall;
use Illuminate\Support\Str;

final class SoftphoneCallTest extends WorkspaceTestCase
{
    public function test_super_admin_can_select_campaign_dispositions_without_storing_the_display_suffix(): void
    {
        [$super, $org] = $this->member();
        [$viewer] = $this->member('viewer', 'auditor');
        $org->members()->attach($viewer, ['role' => 'viewer']);
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $settings = $base.'/configuration/disposition-codes';
        $options = $base.'/softphone/dispositions';
        $calls = $base.'/softphone/calls';
        $campaignId = $this->postJson($base.'/campaigns', [
            'name' => 'Renewals', 'code' => 'RENEWALS', 'kind' => 'service',
        ])->assertCreated()->json('data.id');
        $fields = ['category' => 'Contact', 'position' => 2];
        $globalId = $this->postJson($settings, ['name' => 'Interested', 'fields' => $fields + ['code' => 'GENERAL']])
            ->assertCreated()->json('data.id');
        $specificId = $this->postJson($settings, ['name' => 'Interested', 'fields' => $fields + ['code' => 'RENEW', 'campaign_id' => $campaignId]])
            ->assertCreated()->json('data.id');
        $this->getJson($options)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', ['id' => $globalId, 'label' => 'Interested', 'campaign_name' => null, 'shortcut' => null, 'callback' => false])
            ->assertJsonPath('data.1', ['id' => $specificId, 'label' => 'Interested', 'campaign_name' => 'Renewals', 'shortcut' => null, 'callback' => false]);
        $call = ['client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'number' => '101', 'outcome' => 'completed',
            'duration_seconds' => 6, 'started_at' => '2026-12-08T09:00:00Z', 'disposition' => null,
            'disposition_id' => $specificId, 'notes' => null, 'transferred_to' => null];
        $saved = $this->postJson($calls, $call)->assertCreated()->assertJsonPath('data.disposition', 'RENEW')
            ->assertJsonPath('data.disposition_label', 'Interested')->json('data.id');
        $this->assertEquals(['id' => $specificId, 'code' => 'RENEW', 'label' => 'Interested', 'campaign_id' => $campaignId], SoftphoneCall::findOrFail($saved)->disposition_snapshot);
        $this->assertDatabaseHas('configuration_records', ['id' => $specificId, 'name' => 'Interested']);
        $this->getJson($calls)->assertOk()->assertJsonPath('data.0.disposition_label', 'Interested');

        $this->asMember($viewer);
        $this->getJson($options)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $globalId);
        $this->postJson($calls, $call)->assertUnprocessable()->assertJsonValidationErrors('disposition_id', 'error.details');
    }

    public function test_wrapup_uses_workspace_settings_and_keeps_the_saved_label(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $base = '/api/v1/organizations/'.$org->id;
        $settings = $base.'/configuration/disposition-codes';
        $options = $base.'/softphone/dispositions';
        $calls = $base.'/softphone/calls';
        $fields = ['code' => str_repeat('L', 64), 'category' => 'Contact', 'position' => 10];
        $this->asMember($outsider);
        $foreign = $this->postJson('/api/v1/organizations/'.$other->id.'/configuration/disposition-codes',
            ['name' => 'Foreign', 'fields' => $fields])->assertCreated()->json('data.id');
        $this->getJson($options)->assertNotFound();
        $this->asMember($owner);
        $this->getJson($options)->assertOk()->assertJsonCount(0, 'data');
        $id = $this->postJson($settings, ['name' => 'Demo booked', 'fields' => $fields])->assertCreated()->json('data.id');
        $earlier = $this->postJson($settings, ['name' => 'Try again', 'fields' => ['position' => 2, 'code' => 'RETRY'] + $fields])->assertCreated()->json('data.id');
        $this->getJson($options.'?per_page=1&page=1')->assertOk()->assertJsonPath('data.0.id', $earlier)->assertJsonPath('meta.total', 2);
        $this->getJson($options.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.label', 'Demo booked');
        $call = ['client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'number' => '101', 'outcome' => 'completed',
            'duration_seconds' => 12, 'started_at' => '2026-12-08T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null];
        $this->postJson($calls, $call + ['disposition_id' => $foreign])->assertUnprocessable();
        $this->postJson($calls, ['disposition' => 'wrong_number', 'disposition_id' => $id] + $call)->assertUnprocessable();
        $save = $call + ['disposition_id' => $id];
        $this->postJson($calls, $save)->assertCreated()->assertJsonPath('data.disposition', $fields['code'])
            ->assertJsonPath('data.disposition_label', 'Demo booked');
        $this->patchJson($settings.'/'.$id, ['name' => 'Renamed outcome', 'fields' => $fields, 'expected_version' => 1])->assertOk();
        $this->deleteJson($settings.'/'.$id, ['expected_version' => 2])->assertOk();
        $this->getJson($options)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($calls, $save)->assertOk()->assertJsonPath('data.disposition_label', 'Demo booked');
        $this->postJson($calls, ['client_ref' => (string) Str::uuid()] + $save)->assertUnprocessable();
        $this->getJson($calls)->assertOk()->assertJsonPath('data.0.disposition_label', 'Demo booked');
    }

    public function test_timestamp_offsets_and_fractional_seconds_are_normalized(): void
    {
        [$member, $organization] = $this->member();
        $this->asMember($member);
        $url = '/api/v1/organizations/'.$organization->id.'/softphone/calls';
        $call = [
            'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '1001', 'outcome' => 'completed',
            'duration_seconds' => 42, 'started_at' => '2026-12-05T14:30:00.125+05:00',
            'disposition' => null, 'notes' => null, 'transferred_to' => null,
        ];

        $this->postJson($url, $call)->assertCreated()->assertJsonPath('data.started_at', '2026-12-05T09:30:00Z');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.started_at', '2026-12-05T09:30:00Z');
        $this->getJson($url.'?from=2026-12-05T00:00:00Z&to=2026-12-06T00:00:00Z')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($url.'?from=2026-12-04T00:00:00Z&to=2026-12-05T09:30:00Z')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($url.'?from=2026-12-05T00:00:00Z')->assertUnprocessable();
        $this->postJson($url, [...$call, 'duration_seconds' => '42'])->assertUnprocessable();
        $this->postJson($url, [...$call, 'started_at' => '2026-02-30T09:30:00Z'])->assertUnprocessable();
    }

    public function test_members_save_and_read_only_their_own_rehearsal_calls(): void
    {
        [$admin, $org] = $this->member();
        [$other, $otherOrg] = $this->member();
        $this->asMember($admin);
        $url = '/api/v1/organizations/'.$org->id.'/softphone/calls';
        $call = [
            'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '1001', 'outcome' => 'completed',
            'duration_seconds' => 42, 'started_at' => '2026-12-05T09:30:00Z', 'disposition' => 'information_provided',
            'notes' => 'Synthetic rehearsal', 'transferred_to' => '1002',
        ];
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        $id = $this->postJson($url, $call)->assertCreated()->assertJsonPath('data.mode', 'simulation')
            ->assertJsonPath('data.extension', null)->assertJsonPath('data.duration_seconds', 42)->json('data.id');
        $this->postJson($url, $call)->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.disposition_label', 'Information provided');
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.number', '1001');

        $missed = [...$call, 'client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'outcome' => 'missed',
            'duration_seconds' => 0, 'disposition' => null, 'notes' => null, 'transferred_to' => null];
        unset($missed['transferred_to']);
        $this->postJson($url, $missed + ['transferred_to' => null])->assertCreated();
        $this->postJson($url, [...$missed, 'client_ref' => (string) Str::uuid(), 'transferred_to' => '1002'])->assertUnprocessable();
        $this->postJson($url, [...$call, 'client_ref' => (string) Str::uuid(), 'outcome' => 'busy', 'transferred_to' => null])->assertUnprocessable();
        $this->postJson($url, [...$call, 'number' => 'call me'])->assertUnprocessable();
        $this->postJson($url, $call + ['user_id' => $other->id])->assertUnprocessable();

        $this->asMember($other);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, $call)->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$otherOrg->id.'/softphone/calls')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
