<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadCallSearchTest extends WorkspaceTestCase
{
    public function test_a_dialed_number_is_found_with_its_calls_and_live_state_even_without_a_lead(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/lead-search/calls';

        $softphone = fn (int $tenant, int $user, string $number) => DB::table('softphone_calls')->insert([
            'organization_id' => $tenant, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => $number,
            'outcome' => 'completed', 'duration_seconds' => 45, 'disposition' => 'sale', 'started_at' => '2026-12-04T10:00:00Z', 'created_at' => '2026-12-04T10:00:00Z']);
        $softphone($org->id, $owner->id, '+1 (209) 259-2594');
        $softphone($org->id, $owner->id, '+15550000000');
        $softphone($other->id, $outsider->id, '+12092592594'); // another organization
        $record = fn (int $tenant, string $state, string $number) => DB::table('call_records')->insert([
            'organization_id' => $tenant, 'correlation_id' => (string) Str::uuid(), 'direction' => 'outbound', 'state' => $state, 'has_gaps' => false,
            'leg_count' => 1, 'customer_number' => $number, 'started_at' => '2026-12-04T11:00:00Z', 'last_event_at' => '2026-12-04T11:00:00Z']);
        $record($org->id, 'active', '2092592594');
        $record($other->id, 'active', '2092592594');

        $found = $this->postJson($url, ['phone_number' => '2092592594'])->assertOk()->assertJsonPath('data.live', 1)->assertJsonCount(2, 'data.calls');
        $found->assertJsonPath('data.calls.0.source', 'observed')->assertJsonPath('data.calls.0.live', true)
            ->assertJsonPath('data.calls.1.source', 'softphone')->assertJsonPath('data.calls.1.agent', $owner->name)
            ->assertJsonPath('data.calls.1.disposition', 'sale')
            ->assertJsonPath('data.calls.1.disposition_label', 'Sale')
            ->assertJsonPath('data.calls.1.recording', null);
        $this->postJson($url, ['phone_number' => '999999'])->assertOk()->assertJsonCount(0, 'data.calls');
        $this->postJson($url, ['phone_number' => '12'])->assertUnprocessable();
        $this->postJson($url, [])->assertUnprocessable();

        $this->asMember($outsider);
        $this->postJson($url, ['phone_number' => '2092592594'])->assertNotFound();
    }
}
