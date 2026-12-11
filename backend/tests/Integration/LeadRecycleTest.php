<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\DialPolicy\LeadRecycle;
use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadRecycleTest extends WorkspaceTestCase
{
    private Organization $org;
    private User $actor;
    private int $extension;
    private int $list;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->actor, $this->org] = $this->member();
        $this->asMember($this->actor);
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'TEST', 'kind' => 'endpoint', 'name' => 'Training']);
        $this->extension = ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Training', 'version' => 1,
            'fields' => ['assigned_user_id' => $this->actor->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'TEST']])->id;
        $this->list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org->id, 'name' => 'First', 'fields' => '["phone_number"]']);
    }

    private function lead(string $subject, string $phone): int
    {
        $id = DB::table('lead_records')->insertGetId(['organization_id' => $this->org->id, 'list_id' => $this->list, 'subject_ref' => $subject,
            'attributes' => json_encode(['phone_number' => $phone]), 'provenance' => 'lab']);
        DB::table('consent_records')->insert(['organization_id' => $this->org->id, 'subject_ref' => $subject, 'scope' => 'outbound', 'source' => 'lab',
            'evidence_ref' => uniqid('ev_'), 'granted_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'retention_review_at' => now()->addDay()]);

        return $id;
    }

    private function called(string $number, string $outcome, ?string $disposition, string $when): void
    {
        DB::table('softphone_calls')->insert(['organization_id' => $this->org->id, 'user_id' => $this->actor->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => $number, 'outcome' => $outcome, 'duration_seconds' => 0, 'disposition' => $disposition, 'started_at' => $when, 'created_at' => $when]);
    }

    private function next(): mixed
    {
        return $this->getJson('/api/v1/organizations/'.$this->org->id.'/softphone/auto-next?extension_id='.$this->extension.'&after_id=0')->assertOk()->json('data.lead.number');
    }

    public function test_rules_are_validated_unique_and_audited(): void
    {
        $url = '/api/v1/organizations/'.$this->org->id.'/lead-recycle-rules';
        $id = $this->postJson($url, ['status' => 'no_answer', 'delay_minutes' => 60, 'max_attempts' => 3])->assertCreated()->json('data.id');
        $this->postJson($url, ['status' => 'no_answer', 'delay_minutes' => 5, 'max_attempts' => 2])->assertStatus(409);
        $this->postJson($url, ['status' => 'sale', 'delay_minutes' => 5, 'max_attempts' => 2])->assertUnprocessable();
        $this->postJson($url, ['status' => 'busy', 'delay_minutes' => -1, 'max_attempts' => 2])->assertUnprocessable();
        $this->postJson($url, ['status' => 'busy', 'delay_minutes' => 5, 'max_attempts' => 0])->assertUnprocessable();
        $this->patchJson($url.'/'.$id, ['max_attempts' => 5])->assertOk()->assertJsonPath('data.max_attempts', 5);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1);
        $this->deleteJson($url.'/'.$id)->assertOk();
        self::assertSame(3, DB::table('identity_audit_events')->where('action', 'like', 'lead-recycle.%')->count());
    }

    public function test_active_mode_skips_leads_that_must_wait_or_are_exhausted(): void
    {
        $this->lead('sub_wait', '2025550101');
        $this->lead('sub_done', '2025550102');
        $this->lead('sub_free', '2025550103');
        $this->called('+1 202 555 0101', 'no_answer', null, now()->subMinutes(10)->toDateTimeString());
        $this->called('2025550102', 'no_answer', null, now()->subDays(2)->toDateTimeString());
        $this->called('12025550102', 'no_answer', null, now()->subDays(1)->toDateTimeString());
        self::assertSame('12025550101', $this->next()); // no rule yet: nothing is restricted

        DB::table('lead_recycle_rules')->insert(['organization_id' => $this->org->id, 'status' => 'no_answer', 'delay_minutes' => 60, 'max_attempts' => 2, 'created_at' => now(), 'updated_at' => now()]);
        self::assertSame('12025550103', $this->next()); // 0101 waits 60 minutes, 0102 used both attempts

        DB::table('softphone_calls')->where('number', '+1 202 555 0101')->update(['started_at' => now()->subMinutes(61)]);
        self::assertSame('12025550101', $this->next()); // the wait is over and one of two attempts is used
        $this->called('2025550101', 'no_answer', null, now()->subMinutes(61)->toDateTimeString());
        self::assertSame('12025550103', $this->next()); // a second attempt exhausts it
    }

    public function test_rules_only_restrict_the_matching_result_and_the_delay_is_exact(): void
    {
        DB::table('lead_recycle_rules')->insert(['organization_id' => $this->org->id, 'status' => 'busy', 'delay_minutes' => 30, 'max_attempts' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $recycle = app(LeadRecycle::class);
        $this->called('2025550104', 'busy', null, '2026-12-11 10:00:00');
        $this->called('2025550105', 'no_answer', null, '2026-12-11 10:00:00');
        $this->called('2025550106', 'completed', 'callback_requested', '2026-12-11 10:00:00');
        $at = fn (string $time) => CarbonImmutable::parse('2026-12-11 '.$time);
        self::assertFalse($recycle->allows($this->org->id, '12025550104', $at('10:29:59')));
        self::assertTrue($recycle->allows($this->org->id, '12025550104', $at('10:30:00')));
        self::assertTrue($recycle->allows($this->org->id, '12025550105', $at('10:00:01'))); // different result: no rule
        self::assertTrue($recycle->allows($this->org->id, '12025550106', $at('10:00:01')));
        self::assertTrue($recycle->allows($this->org->id, '12025550199', $at('10:00:01'))); // never called
    }
}
