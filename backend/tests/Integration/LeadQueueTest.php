<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\LeadQueue;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadQueueTest extends WorkspaceTestCase
{
    private int $org;
    private int $campaign;
    private User $agent;
    private User $super;

    private function boot(array $vicidial = [], array $tables = []): void
    {
        [$this->super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($this->super);
        $this->campaign = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'Q'.Str::upper(Str::random(5)), 'name' => 'Queue', 'kind' => 'outreach',
            'options' => ['vicidial' => $vicidial] + ($tables === [] ? [] : ['vicidial_tables' => $tables])])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Queuer', 'email' => 'queuer.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$id, ['campaign_ids' => [$this->campaign]])->assertOk();
        $this->agent = User::find($id);
    }

    private function change(array $vicidial, ?array $tables = null): void
    {
        $this->asMember($this->super);
        $row = collect($this->getJson('/api/v1/organizations/'.$this->org.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $this->campaign);
        $options = $row['configuration']['options'];
        $options['vicidial'] = $vicidial + $options['vicidial'];
        if ($tables !== null) {
            $options['vicidial_tables'] = $tables;
        }
        $this->patchJson('/api/v1/organizations/'.$this->org.'/campaigns/'.$this->campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
    }

    private function list(string $name): int
    {
        $id = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => $name, 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-preferences', 'name' => (string) $id,
            'fields' => json_encode(['campaign_id' => $this->campaign]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function lead(int $list, string $phone, string $last, array $more = []): int
    {
        $subject = 'sub_'.Str::lower(Str::random(8));
        $id = DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => $subject,
            'attributes' => json_encode(['phone_number' => $phone, 'last_name' => $last] + $more), 'provenance' => 'lab']);
        DB::table('consent_records')->insert(['organization_id' => $this->org, 'subject_ref' => $subject, 'scope' => 'outbound', 'source' => 'lab', 'evidence_ref' => 'ev_'.Str::random(6),
            'granted_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'retention_review_at' => now()->addDay()]);

        return $id;
    }

    private function savedCall(string $phone, string $status, string $ago = '-10 minutes'): void
    {
        DB::table('softphone_calls')->insert(['organization_id' => $this->org, 'user_id' => $this->agent->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => $phone, 'outcome' => 'completed', 'duration_seconds' => 5, 'started_at' => now()->modify($ago), 'created_at' => now(),
            'disposition_snapshot' => json_encode(['id' => null, 'code' => $status, 'label' => $status])]);
    }

    private function ids(): array
    {
        return array_column(app(LeadQueue::class)->queue($this->agent->refresh(), $this->org, [$this->campaign]), 'id');
    }

    public function test_dial_statuses_order_call_limits_recycle_and_the_position_in_the_queue(): void
    {
        $this->boot(['dial_statuses' => 'NEW -', 'lead_order' => 'DOWN', 'lead_order_secondary' => 'LEAD_ASCEND']);
        $list = $this->list('Main');
        $a = $this->lead($list, '3055550001', 'Zed');
        $b = $this->lead($list, '3055550002', 'Abe');
        $c = $this->lead($list, '3055550003', 'Moe');
        $queue = app(LeadQueue::class);
        $this->assertTrue($queue->applies($this->agent, $this->org));
        $this->assertSame([$a, $b, $c], $this->ids());

        foreach ([['UP', [$c, $b, $a]], ['DOWN LAST NAME', [$b, $c, $a]], ['UP LAST NAME', [$a, $c, $b]], ['UP PHONE', [$c, $b, $a]]] as [$order, $expected]) {
            $this->change(['lead_order' => $order]);
            $this->assertSame($expected, $this->ids(), $order);
        }
        $this->change(['lead_order' => 'RANDOM']);
        $random = $this->ids();
        $this->assertEqualsCanonicalizing([$a, $b, $c], $random);
        $this->assertSame($random, $this->ids(), 'RANDOM is stable for an agent on a day');

        // The queue position: the next lead, the head for an unknown one, nothing after the last.
        $this->change(['lead_order' => 'DOWN']);
        $this->assertSame($b, $queue->next($this->agent->refresh(), $this->org, [$this->campaign], $a)->id);
        $this->assertSame($a, $queue->next($this->agent, $this->org, [$this->campaign], 0)->id);
        $this->assertSame($a, $queue->next($this->agent, $this->org, [$this->campaign], 999999)->id);
        $this->assertNull($queue->next($this->agent, $this->org, [$this->campaign], $c));
        $this->assertSame(3, $queue->dialable($this->agent, $this->org, [$this->campaign]));

        // A called lead leaves the queue unless its status is a Dial Status.
        $this->savedCall('3055550001', 'NA');
        $this->assertSame([$b, $c], $this->ids());
        $this->change(['dial_statuses' => 'NEW NA -']);
        $this->assertSame([$a, $b, $c], $this->ids());
        $this->change(['call_count_limit' => '1']);
        $this->assertSame([$b, $c], $this->ids(), 'Call Count Limit 1: a lead called once is done');
        $this->change(['call_count_limit' => '0', 'daily_call_count_limit' => '1']);
        $this->assertSame([$b, $c], $this->ids(), 'Daily Call Count Limit 1: called today');

        // Lead Recycle: NA is not a Dial Status, but after its attempt delay the lead is dialed again, up to its attempt maximum.
        $this->change(['dial_statuses' => 'NEW -', 'daily_call_count_limit' => '0'], ['recycle' => [['status' => 'NA', 'attempt_delay' => '1800', 'attempt_maximum' => '1', 'active' => 'Y']]]);
        $this->assertSame([$b, $c], $this->ids(), 'called 10 minutes ago, the 30 minute delay has not passed');
        DB::table('softphone_calls')->where('number', '3055550001')->update(['started_at' => now()->subHour()]);
        $this->assertSame([$a, $b, $c], $this->ids(), 'after the delay it is dialable again');
        $this->savedCall('3055550001', 'NA', '-45 minutes');
        $this->assertSame([$b, $c], $this->ids(), 'two NA calls exceed the attempt maximum of 1');
    }

    public function test_the_campaign_lead_filter_limits_the_leads_that_are_dialed(): void
    {
        $this->boot(['dial_statuses' => 'NEW -']);
        $list = $this->list('Filtered');
        $tx = $this->lead($list, '2145550001', 'Aa', ['state' => 'TX']);
        $this->lead($list, '2125550002', 'Bb', ['state' => 'NY']);
        DB::table('lead_filters')->insert(['organization_id' => $this->org, 'code' => 'TXONLY', 'name' => 'TX', 'rules' => json_encode([['field' => 'state', 'operator' => 'is exactly', 'values' => ['TX']]]),
            'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertCount(2, $this->ids());
        $this->change(['lead_filter_id' => 'TXONLY']);
        $this->assertSame([$tx], $this->ids());
        $this->change(['lead_filter_id' => 'GONE']);
        $this->assertCount(2, $this->ids(), 'a filter that no longer exists filters nothing');
    }

    public function test_a_number_on_the_dnc_list_is_never_queued(): void
    {
        $this->boot(['dial_statuses' => 'NEW -']);
        $list = $this->list('Dnc');
        $a = $this->lead($list, '2145550001', 'Aa');
        $b = $this->lead($list, '2125550002', 'Bb');
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids());
        $this->postJson('/api/v1/organizations/'.$this->org.'/dnc-numbers', ['mode' => 'add', 'numbers' => ['214-555-0001']])->assertOk();
        $this->assertSame([$b], $this->ids());
        $this->postJson('/api/v1/organizations/'.$this->org.'/dnc-numbers', ['mode' => 'delete', 'numbers' => ['2145550001']])->assertOk();
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids());
    }

    public function test_the_campaign_dnc_list_keeps_its_numbers_out_of_the_queue_and_manual_dials(): void
    {
        $this->boot(['dial_statuses' => 'NEW -', 'use_campaign_dnc' => 'Y']);
        $list = $this->list('CampDnc');
        $a = $this->lead($list, '2145550001', 'Aa');
        $b = $this->lead($list, '2125550002', 'Bb');
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids());
        $this->postJson('/api/v1/organizations/'.$this->org.'/dnc-numbers', ['mode' => 'add', 'campaign_id' => $this->campaign, 'numbers' => ['214-555-0001']])->assertOk();
        $this->assertSame([$b], $this->ids());
        $this->assertNotNull(app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($this->agent, $this->org, '2145550001'));
        $this->assertNull(app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($this->agent, $this->org, '2125550002'));
        $this->change(['use_campaign_dnc' => 'N']);
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids(), 'Use Campaign DNC List N');
    }

    public function test_an_expired_list_is_no_longer_dialed(): void
    {
        $this->boot(['dial_statuses' => 'NEW -']);
        $old = $this->list('Old');
        $fresh = $this->list('Fresh');
        $a = $this->lead($old, '2145550001', 'Aa');
        $b = $this->lead($fresh, '2125550002', 'Bb');
        $this->assertEqualsCanonicalizing([$a, $b], $this->ids());
        foreach ([[$old, now()->subDay()->toDateString()], [$fresh, now()->addDay()->toDateString()]] as [$list, $date]) {
            DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-vicidial', 'name' => (string) $list,
                'fields' => json_encode(['expiration_date' => $date]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame([$b], $this->ids(), 'the list that expired yesterday is skipped');
    }

    public function test_list_order_randomize_shuffles_leads_that_tie_on_the_order(): void
    {
        $this->boot(['dial_statuses' => 'NEW -', 'lead_order' => 'DOWN COUNT']);
        $list = $this->list('Shuffle');
        $ids = [];
        foreach (range(1, 12) as $n) {
            $ids[] = $this->lead($list, '21455500'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'Same'.$n);
        }
        $plain = $this->ids();
        $this->assertSame($ids, $plain, 'by id when nothing is randomized');
        $this->change(['lead_order_randomize' => 'Y']);
        $this->assertEqualsCanonicalizing($ids, $this->ids());
        $this->assertNotSame($ids, $this->ids(), 'a random order for leads that tie');
    }

    public function test_the_campaign_call_time_keeps_leads_out_of_the_queue_outside_their_local_hours(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-14 15:00:00 UTC');   // 09:00 Central, 07:00 Pacific (consent is created relative to this clock too)
        try {
            $this->boot(['dial_statuses' => 'NEW -', 'local_call_time' => 'OFFICE']);
            $list = $this->list('Timed');
            $tx = $this->lead($list, '2145550001', 'Aa', ['state' => 'TX']);
            $ca = $this->lead($list, '3105550002', 'Bb', ['state' => 'CA']);
            $plain = $this->lead($list, '2125550003', 'Cc');
            $this->assertEqualsCanonicalizing([$tx, $ca, $plain], $this->ids(), 'no call time named OFFICE exists yet, so nothing is restricted');
            DB::table('call_times')->insert(['organization_id' => $this->org, 'kind' => 'call', 'code' => 'OFFICE', 'name' => 'Office', 'default_start' => 900, 'default_stop' => 1700,
                'days' => '{}', 'state_rules' => '[]', 'holiday_rules' => '[]', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $ids = $this->ids();
            $this->assertContains($tx, $ids);
            $this->assertNotContains($ca, $ids, 'it is 07:00 in California');
            \Illuminate\Support\Carbon::setTestNow('2026-12-14 17:30:00 UTC');
            $ids = $this->ids();
            $this->assertContains($tx, $ids);
            $this->assertContains($ca, $ids, 'it is 09:30 in California');
            \Illuminate\Support\Carbon::setTestNow('2026-12-15 03:00:00 UTC');
            $this->assertNotContains($tx, $this->ids(), 'it is 21:00 in Texas');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_resetting_the_called_status_of_a_list_puts_its_leads_back_in_the_queue(): void
    {
        $this->boot(['dial_statuses' => 'NEW -']);
        $list = $this->list('Reset');
        $a = $this->lead($list, '3055550001', 'Zed');
        $this->savedCall('3055550001', 'NI', '-30 minutes');
        $this->assertSame([], $this->ids(), 'called with a status that is not a Dial Status');
        $this->postJson('/api/v1/organizations/'.$this->org.'/lead-lists/'.$list.'/vicidial/reset')->assertOk();
        $this->assertSame([$a], $this->ids(), 'after the reset the lead counts as new');
        $this->savedCall('3055550001', 'NI', '+1 minute');
        $this->assertSame([], $this->ids(), 'a call made after the reset counts again');
    }

    public function test_auto_alt_dial_offers_the_alternate_number_and_list_mix_interleaves_lists(): void
    {
        $this->boot(['dial_statuses' => 'NEW -', 'lead_order' => 'DOWN', 'auto_alt_dial' => 'ALT_ONLY'], ['auto_alt' => [['status' => 'NA']]]);
        $list = $this->list('Alt');
        $b = $this->lead($list, '3055550002', 'Abe', ['alt_phone' => '(305) 555-0099']);
        $queue = app(LeadQueue::class);
        $this->assertSame('13055550002', $queue->queue($this->agent, $this->org, [$this->campaign])[0]['number']);

        $this->savedCall('3055550002', 'NA');
        $item = $queue->queue($this->agent->refresh(), $this->org, [$this->campaign])[0];
        $this->assertSame([$b, '13055550099'], [$item['id'], $item['number']], 'after NA the alternate number is dialed first');
        $this->savedCall('3055550099', 'NA');
        $this->assertSame([], $this->ids(), 'both numbers tried and NA is not a Dial Status');

        // List Mix: two lists, taken round robin (EVEN_MIX), list by list (IN_ORDER) or as one random set.
        $this->boot(['dial_statuses' => 'NEW -', 'lead_order' => 'DOWN', 'list_order_mix' => 'MIX1']);
        $one = $this->list('One');
        $two = $this->list('Two');
        $o1 = $this->lead($one, '3055551001', 'A');
        $o2 = $this->lead($one, '3055551002', 'B');
        $t1 = $this->lead($two, '3055552001', 'C');
        $t2 = $this->lead($two, '3055552002', 'D');
        $mix = fn (string $method, string $status = 'ACTIVE') => ['list_mix' => [['vcl_id' => 'MIX1', 'vcl_name' => 'Mix', 'mix_method' => $method, 'status' => $status,
            'list_mix_container' => $one.'|1|50|NEW'."\n".$two.'|2|50|NEW']]];
        $this->change([], $mix('EVEN_MIX'));
        $this->assertSame([$o1, $t1, $o2, $t2], $this->ids());
        $this->change([], $mix('IN_ORDER'));
        $this->assertSame([$o1, $o2, $t1, $t2], $this->ids());
        $this->change([], $mix('RANDOM'));
        $this->assertEqualsCanonicalizing([$o1, $o2, $t1, $t2], $this->ids());
        $this->change([], $mix('EVEN_MIX', 'INACTIVE'));
        $this->assertSame([$o1, $o2, $t1, $t2], $this->ids(), 'an inactive mix is ignored');
    }

    public function test_a_campaign_never_saved_on_the_vicidial_screens_keeps_the_plain_order(): void
    {
        [$super, $organization] = $this->member();
        $this->asMember($super);
        $campaign = $this->postJson('/api/v1/organizations/'.$organization->id.'/campaigns', ['code' => 'PLN', 'name' => 'Plain', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Plain', 'email' => 'plain.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $organization->id])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$organization->id.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        $this->assertFalse(app(LeadQueue::class)->applies(User::find($id), $organization->id));
    }
}
