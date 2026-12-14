<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallControl\OriginateGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StateCallTimesTest extends WorkspaceTestCase
{
    private function lead(int $org, string $state, string $phone): void
    {
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'List '.$state, 'fields' => '[]']);
        DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.$state.$phone, 'provenance' => 'import',
            'attributes' => json_encode(['phone_number' => $phone, 'state' => $state])]);
    }

    public function test_rules_are_validated_unique_and_scoped(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $this->asMember($admin);
        $url = '/api/v1/organizations/'.$org->id.'/state-call-times';
        $body = ['state' => 'fl', 'name' => 'Florida', 'zone' => 'America/New_York', 'opens' => '08:00', 'closes' => '21:00', 'days' => [1, 2, 3, 4, 5]];
        $id = $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.state', 'FL')->json('data.id');
        $this->postJson($url, $body)->assertStatus(409);
        $this->postJson($url, ['opens' => '25:00'] + $body)->assertUnprocessable();
        $this->postJson($url, ['state' => 'TX', 'zone' => 'Mars/Base'] + $body)->assertUnprocessable();
        $this->postJson($url, ['state' => 'TX', 'opens' => '21:00', 'closes' => '08:00'] + $body)->assertUnprocessable();
        $this->postJson($url, ['state' => 'TX', 'days' => [1, 1]] + $body)->assertUnprocessable();
        $this->patchJson($url.'/'.$id, ['closes' => '07:00'])->assertUnprocessable();
        $this->patchJson($url.'/'.$id, ['closes' => '20:00'])->assertOk()->assertJsonPath('data.closes', '20:00');
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1);
        [, $other] = $this->member('owner', 'admin');
        $this->patchJson('/api/v1/organizations/'.$other->id.'/state-call-times/'.$id, ['closes' => '19:00'])->assertNotFound(); // another workspace's rule id does not exist here
        $this->deleteJson($url.'/'.$id)->assertOk();
        $this->getJson($url)->assertJsonPath('meta.total', 0);
        self::assertSame(3, DB::table('identity_audit_events')->where('actor_id', $admin->id)->where('action', 'like', 'state-call-time.%')->count());
    }

    public function test_outbound_calls_are_refused_outside_the_leads_state_window_only(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $this->asMember($admin);
        DB::table('state_call_times')->insert(['organization_id' => $org->id, 'state' => 'FL', 'name' => 'Florida', 'zone' => 'America/New_York',
            'opens' => '08:00', 'closes' => '21:00', 'days' => json_encode([1, 2, 3, 4, 5]), 'created_at' => now(), 'updated_at' => now()]);
        $this->lead($org->id, 'FL', '+15550100001');
        $this->lead($org->id, 'TX', '+15550100002'); // no rule: unrestricted
        $guard = app(OriginateGuard::class);

        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC')); // Wednesday 10:00 in New York
        self::assertArrayHasKey('eligible', $guard->check($org->id, '+15550100001'));
        Carbon::setTestNow(Carbon::parse('2026-12-10 03:00:00', 'UTC')); // Wednesday 22:00 in New York
        try {
            $guard->check($org->id, '+15550100001');
            self::fail('Expected a refusal outside the window.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('permitted calling hours for FL', $e->errors()['destination'][0]);
        }
        self::assertArrayHasKey('eligible', $guard->check($org->id, '+15550100002'));
        Carbon::setTestNow(Carbon::parse('2026-12-12 15:00:00', 'UTC')); // Saturday
        $this->expectException(ValidationException::class);
        $guard->check($org->id, '+15550100001');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
