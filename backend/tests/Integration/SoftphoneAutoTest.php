<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

final class SoftphoneAutoTest extends WorkspaceTestCase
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
        DB::table('carrier_assets')->insert(['organization_id'=>$this->org->id, 'code'=>'TEST', 'kind'=>'endpoint', 'name'=>'Training']);
        $this->extension = $this->record('extension-profiles', 'Training', ['assigned_user_id'=>$this->actor->id,
            'softphone'=>'Yes', 'status'=>'Active', 'number'=>'1001', 'asset_code'=>'TEST']);
        $this->list = $this->makeList('First');
    }

    private function record(string $kind, string $name, array $fields): int
    {
        return ConfigurationRecord::forceCreate(['organization_id'=>$this->org->id, 'kind'=>$kind, 'name'=>$name,
            'fields'=>$fields, 'version'=>1])->id;
    }

    private function makeList(string $name): int
    {
        return DB::table('lead_lists')->insertGetId(['organization_id'=>$this->org->id, 'name'=>$name, 'fields'=>'["phone_number"]']);
    }

    private function add(string $subject, string $phone, ?int $list = null, string $source = 'lab'): int
    {
        return DB::table('lead_records')->insertGetId(['organization_id'=>$this->org->id, 'list_id'=>$list ?? $this->list,
            'subject_ref'=>$subject, 'attributes'=>json_encode(['phone_number'=>$phone], JSON_THROW_ON_ERROR), 'provenance'=>$source]);
    }

    private function grant(string $subject, array $changes = []): void
    {
        DB::table('consent_records')->insert($changes + ['organization_id'=>$this->org->id, 'subject_ref'=>$subject,
            'scope'=>'outbound', 'source'=>'lab', 'evidence_ref'=>uniqid('ev_'), 'granted_at'=>now()->subHour(),
            'expires_at'=>now()->addDay(), 'retention_review_at'=>now()->addDay()]);
    }

    private function url(int $after = 0): string
    {
        return '/api/v1/organizations/'.$this->org->id.'/softphone/auto-next?extension_id='.$this->extension.'&after_id='.$after;
    }

    public function test_each_read_checks_current_consent_suppressions_lists_and_number_ownership(): void
    {
        $first = $this->add('sub_a', '202-555-0111');
        $this->add('sub_a', '+1 202 555 0111', $this->makeList('Duplicate'));
        $this->grant('sub_a');
        $this->add('sub_missing', '2025550112');
        $this->add('sub_black', '2025550113');
        $this->grant('sub_black');
        $this->record('blacklist', 'Blacklisted', ['subject_ref'=>'sub_black']);
        $this->add('sub_revoked', '2025550114');
        $this->grant('sub_revoked');
        $this->grant('sub_revoked', ['granted_at'=>now()->subMinute(), 'revoked_at'=>now()]);
        $this->add('sub_expired', '2025550115');
        $this->grant('sub_expired', ['expires_at'=>now()->subMinute()]);
        $this->add('sub_other', '2025550116', source: 'operator');
        $this->grant('sub_other');
        $inactive = $this->makeList('Inactive');
        $this->record('list-preferences', (string) $inactive, ['active'=>false]);
        $this->add('sub_disabled', '2025550117', $inactive);
        $this->grant('sub_disabled');
        $this->add('sub_shared', '2025550118');
        $this->add('sub_unknown', '+12025550118');
        $this->grant('sub_shared');
        $last = $this->add('sub_last', '2025550119');
        $this->grant('sub_last');

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.mode','simulation')
            ->assertJsonPath('data.lead.id',$first)->assertJsonPath('data.lead.number','12025550111');
        $this->getJson($this->url($first))->assertOk()->assertJsonPath('data.lead.id',$last);
        DB::table('contact_suppressions')->insert(['organization_id'=>$this->org->id,
            'subject_ref'=>'sub_last','source'=>'lab','recorded_at'=>now()]);
        $this->getJson($this->url($first))->assertOk()->assertJsonPath('data.lead',null);
        $this->assertDatabaseMissing('call_control_actions',['organization_id'=>$this->org->id]);
    }

    public function test_queue_requires_current_line_ready_membership_and_lead_access(): void
    {
        $this->getJson($this->url().'&unexpected=1')->assertUnprocessable();
        $this->getJson($this->url(-1))->assertUnprocessable();
        $this->getJson(str_replace('extension_id='.$this->extension, 'extension_id='.($this->extension+1), $this->url()))->assertConflict();
        DB::table('organization_memberships')->where('organization_id',$this->org->id)->update(['agent_paused'=>true]);
        $this->getJson($this->url())->assertConflict();
        [$outsider] = $this->member();
        $this->asMember($outsider);
        $this->getJson($this->url())->assertNotFound();
        [$limited] = $this->member('viewer', 'agent');
        $this->org->members()->attach($limited->id, ['role'=>'viewer']);
        $this->asMember($limited);
        // Agents rehearse without lead-list access, but only from their own extension.
        $this->getJson($this->url())->assertConflict();
        $line = $this->record('extension-profiles', 'Agent desk', ['assigned_user_id'=>$limited->id, 'softphone'=>'Yes', 'status'=>'Active', 'number'=>'1002', 'asset_code'=>'TEST']);
        $this->add('agent-subject', '12025550177');
        $this->grant('agent-subject');
        $this->getJson('/api/v1/organizations/'.$this->org->id.'/softphone/auto-next?extension_id='.$line.'&after_id=0')
            ->assertOk()->assertJsonPath('data.mode', 'simulation');
    }

    public function test_scoped_campaign_lists_and_shared_numbers_in_the_auto_queue(): void
    {
        $first = $this->makeList('First campaign');
        $second = $this->makeList('Second campaign');
        $this->record('list-preferences', (string) $first, ['campaign_id' => 101]);
        $this->record('list-preferences', (string) $second, ['campaign_id' => 202]);
        $hidden = $this->add('sub_hidden', '2025550131', $second);
        $allowed = $this->add('sub_ok', '2025550132', $first);
        $this->add('sub_collision', '2025550133', $first);
        $this->add('sub_otherowner', '2025550133', $second);
        $shared = $this->add('sub_shared', '2025550134');
        foreach (['sub_hidden', 'sub_ok', 'sub_collision', 'sub_otherowner', 'sub_shared'] as $subject) {
            $this->grant($subject);
        }
        $queue = app(\App\Modules\Agents\SoftphoneAutoLead::class);
        $this->assertEquals($hidden, $queue->next($this->org->id, 0, null)?->id);
        $this->assertEquals($allowed, $queue->next($this->org->id, 0, [101])?->id);
        $this->assertEquals($shared, $queue->next($this->org->id, $allowed, [101])?->id);
        $this->assertEquals($shared, $queue->next($this->org->id, 0, [])?->id);
        $this->actor->platform_role = 'auditor';
        $this->actor->save();
        $this->asMember($this->actor);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.lead.id', $shared);
        if (class_exists(\App\Modules\Campaigns\CampaignAccess::class)) {
            $campaign = ['organization_id' => $this->org->id, 'kind' => 'outreach'];
            $parent = DB::table('campaigns')->insertGetId($campaign + ['code' => 'PARENT', 'name' => 'Parent']);
            $child = DB::table('campaigns')->insertGetId($campaign + ['code' => 'CHILD', 'name' => 'Child', 'parent_id' => $parent]);
            ConfigurationRecord::where('organization_id', $this->org->id)->where('kind', 'list-preferences')
                ->where('name', (string) $first)->firstOrFail()->update(['fields' => ['campaign_id' => $child]]);
            $grant = ['organization_id' => $this->org->id, 'user_id' => $this->actor->id, 'campaign_id' => $parent];
            DB::table('campaign_assignments')->insert($grant);
            $this->getJson($this->url())->assertOk()->assertJsonPath('data.lead.id', $allowed);
            DB::table('campaign_assignments')->where($grant)->delete();
            $this->getJson($this->url())->assertOk()->assertJsonPath('data.lead.id', $shared);
        }
    }

    public function test_a_campaign_saved_on_the_vicidial_screens_orders_the_auto_queue_by_its_lead_order(): void
    {
        $campaign = $this->postJson('/api/v1/organizations/'.$this->org->id.'/campaigns', ['code' => 'ORD', 'name' => 'Ordered', 'kind' => 'outreach',
            'options' => ['vicidial' => ['dial_statuses' => 'NEW -', 'lead_order' => 'UP']]])->assertCreated()->json('data.id');
        $list = $this->makeList('Ordered list');
        $this->record('list-preferences', (string) $list, ['campaign_id' => $campaign]);
        $oldest = $this->add('sub_old', '2025550141', $list);
        $newest = $this->add('sub_new', '2025550142', $list);
        $this->grant('sub_old');
        $this->grant('sub_new');
        DB::table('campaign_assignments')->updateOrInsert(['organization_id' => $this->org->id, 'user_id' => $this->actor->id, 'campaign_id' => $campaign], ['created_at' => now()]);
        $this->actor->platform_role = 'auditor';
        $this->actor->save();
        $this->asMember($this->actor);

        // UP: the newest lead first, then on to the oldest, then the queue is empty (the cursor is a position, not an id).
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.lead.id', $newest);
        $this->getJson($this->url($newest))->assertOk()->assertJsonPath('data.lead.id', $oldest);
        $this->getJson($this->url($oldest))->assertOk()->assertJsonPath('data.lead', null);
    }
}
