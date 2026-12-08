<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Str;

final class SoftphoneCallTest extends WorkspaceTestCase
{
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
