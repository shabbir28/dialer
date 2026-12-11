<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

final class HopperTest extends WorkspaceTestCase
{
    private Organization $org;
    private User $actor;
    private int $extension;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->actor, $this->org] = $this->member();
        $this->asMember($this->actor);
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'TEST', 'kind' => 'endpoint', 'name' => 'Training']);
        $this->extension = ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Training', 'version' => 1,
            'fields' => ['assigned_user_id' => $this->actor->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'TEST']])->id;
        $this->root = '/api/v1/organizations/'.$this->org->id.'/';
    }

    private function list(string $name): int
    {
        return DB::table('lead_lists')->insertGetId(['organization_id' => $this->org->id, 'name' => $name, 'fields' => '["phone_number"]']);
    }

    private function lead(int $list, string $phone, bool $consent = true): int
    {
        $subject = 'sub_'.$phone;
        $id = DB::table('lead_records')->insertGetId(['organization_id' => $this->org->id, 'list_id' => $list, 'subject_ref' => $subject,
            'attributes' => json_encode(['phone_number' => $phone]), 'provenance' => 'lab']);
        if ($consent) {
            DB::table('consent_records')->insert(['organization_id' => $this->org->id, 'subject_ref' => $subject, 'scope' => 'outbound', 'source' => 'lab',
                'evidence_ref' => uniqid('ev_'), 'granted_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'retention_review_at' => now()->addDay()]);
        }

        return $id;
    }

    private function next(int $after = 0): ?int
    {
        return $this->getJson($this->root.'softphone/auto-next?extension_id='.$this->extension.'&after_id='.$after)->assertOk()->json('data.lead.id');
    }

    public function test_settings_and_mix_are_validated_audited_and_scoped(): void
    {
        $a = $this->list('A');
        $this->putJson($this->root.'hopper/settings', [])->assertUnprocessable();
        $this->putJson($this->root.'hopper/settings', ['size' => 5])->assertUnprocessable();
        $this->putJson($this->root.'hopper/settings', ['enabled' => true, 'size' => 50])->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.size', 50);
        $foreign = DB::table('lead_lists')->insertGetId(['organization_id' => Organization::create(['name' => 'Other '.uniqid()])->id, 'name' => 'Theirs', 'fields' => '[]']);
        $this->putJson($this->root.'list-mix', ['items' => [['list_id' => $foreign, 'weight' => 1]]])->assertUnprocessable();
        $this->putJson($this->root.'list-mix', ['items' => [['list_id' => $a, 'weight' => 0]]])->assertUnprocessable();
        $this->putJson($this->root.'list-mix', ['items' => [['list_id' => $a, 'weight' => 2], ['list_id' => $a, 'weight' => 1]]])->assertUnprocessable();
        $this->putJson($this->root.'list-mix', ['items' => [['list_id' => $a, 'weight' => 2]]])->assertOk()->assertJsonPath('data.0.weight', 2);
        $this->getJson($this->root.'list-mix')->assertOk()->assertJsonCount(1, 'data');
        self::assertSame(2, DB::table('identity_audit_events')->whereIn('action', ['hopper.settings.updated', 'list-mix.replaced'])->count());
    }

    public function test_hopper_serves_in_list_mix_order_and_rechecks_every_offer(): void
    {
        $a = $this->list('A');
        $b = $this->list('B');
        $a1 = $this->lead($a, '2025550201');
        $a2 = $this->lead($a, '2025550202');
        $a3 = $this->lead($a, '2025550203');
        $b1 = $this->lead($b, '2025550211');
        $b2 = $this->lead($b, '2025550212');
        $this->lead($a, '2025550299', false); // no consent: never queued
        $this->putJson($this->root.'hopper/settings', ['enabled' => true, 'size' => 20])->assertOk();
        $this->putJson($this->root.'list-mix', ['items' => [['list_id' => $a, 'weight' => 2], ['list_id' => $b, 'weight' => 1]]])->assertOk();

        $this->postJson($this->root.'hopper/refill')->assertOk()->assertJsonPath('data.queued', 5);
        // Two from A for every one from B.
        $order = [];
        for ($lead = $this->next(); $lead !== null; $lead = $this->next($lead)) {
            $order[] = $lead;
        }
        self::assertSame([$a1, $a2, $b1, $a3, $b2], $order);

        // A queued lead that loses its consent is skipped at offer time, without a refill.
        DB::table('consent_records')->where('subject_ref', 'sub_2025550202')->update(['revoked_at' => now()]);
        self::assertSame($b1, $this->next($a1));
        // The queue is a snapshot, so a new lead only appears after a refill.
        $new = $this->lead($b, '2025550213');
        self::assertNotContains($new, $this->collect());
        $this->postJson($this->root.'hopper/refill')->assertOk()->assertJsonPath('data.queued', 5);
        self::assertContains($new, $this->collect());
    }

    private function collect(): array
    {
        $order = [];
        for ($lead = $this->next(); $lead !== null; $lead = $this->next($lead)) {
            $order[] = $lead;
        }

        return $order;
    }

    public function test_an_empty_hopper_fills_itself_and_a_disabled_one_changes_nothing(): void
    {
        $a = $this->list('A');
        $first = $this->lead($a, '2025550301');
        self::assertSame($first, $this->next()); // disabled: live selection as before
        self::assertSame(0, DB::table('lead_hopper_entries')->count());
        $this->putJson($this->root.'hopper/settings', ['enabled' => true])->assertOk();
        self::assertSame($first, $this->next());
        self::assertSame(1, DB::table('lead_hopper_entries')->where('organization_id', $this->org->id)->count());
    }
}
