<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Reports\BuildReportExport;
use App\Modules\Reports\DailyReport;
use App\Modules\Reports\OperationalReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class ReportTest extends WorkspaceTestCase
{
    public function test_operational_reports_use_scoped_dates_and_measured_outcomes(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05T00:00:00Z'));
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/reports/operations';
        $base = '/api/v1/organizations/'.$org->id.'/';
        $range = ['from'=>'2026-12-04','to'=>'2026-12-04','timezone'=>'Asia/Karachi'];
        $call = fn (int $tenant, string $name, string $start): int => DB::table('call_records')->insertGetId([
            'organization_id'=>$tenant,'correlation_id'=>$name,'direction'=>'inbound','queue_code'=>'service',
            'state'=>'completed','has_gaps'=>false,'leg_count'=>1,'started_at'=>$start,
            'ended_at'=>'2026-12-04T18:59:00Z','last_event_at'=>'2026-12-04T18:59:00Z',
        ]);
        $first = $call($org->id, 'lab_101', '2026-12-04T18:58:00Z');
        DB::table('call_legs')->insert(['call_id'=>$first,'leg_ref'=>'lab','state'=>'completed','started_at'=>'2026-12-04T18:58:00Z',
            'answered_at'=>'2026-12-04T18:58:18Z','ended_at'=>'2026-12-04T18:59:00Z']);
        $call($org->id, 'other fixture', '2026-12-04T18:57:00Z');
        $call($org->id, 'following day', '2026-12-04T19:00:00Z');
        $call($other->id, 'foreign fixture', '2026-12-04T18:58:00Z');
        $list = $this->postJson($base.'lead-lists', ['name'=>'Report fixtures'])->assertCreated()->json('data.id');
        $lead = $this->postJson($base.'lead-lists/'.$list.'/records', ['subject_ref'=>'sub_report','provenance'=>'lab'])
            ->assertCreated()->json('data.id');
        $category = $this->postJson($base.'disposition-categories',['name'=>'Resolved','effect'=>'none'])->assertCreated()->json('data.id');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04T18:59:00Z'));
        $this->postJson($base.'dispositions',['lead_id'=>$lead,'call_id'=>$first,'category_id'=>$category])->assertCreated();
        $this->postJson($base.'recordings',['call_id'=>$first,'label'=>'Local calibration','subject_ref'=>'sub_report','retain_until'=>'2026-12-06T00:00:00Z'])
            ->assertCreated();
        foreach (['lab-a' => 200, 'lab-b' => 100] as $code => $amount) {
            $carrier = DB::table('carrier_assets')->insertGetId([
                'organization_id' => $org->id, 'code' => $code, 'name' => 'Lab carrier', 'kind' => 'carrier',
            ]);
            DB::table('billing_reconciliations')->insert([
                'organization_id' => $org->id, 'carrier_id' => $carrier, 'call_id' => $first,
                'reference' => 'usage-'.$code, 'currency' => 'USD', 'reported_minor' => $amount,
                'reported_seconds' => 60, 'status' => 'unrated', 'created_at' => now(),
            ]);
        }

        foreach (array_keys(OperationalReport::PERMISSIONS) as $report) {
            $result = $this->postJson($url, $range+['report'=>$report])->assertOk()->assertJsonPath('data.source','workspace');
            self::assertStringNotContainsString('foreign fixture', $result->getContent());
            self::assertStringNotContainsString('sub_report', $result->getContent());
            self::assertStringNotContainsString('calibration-tone', $result->getContent());
        }
        $this->postJson($url,$range+['report'=>'inbound-sla','filter'=>['queue'=>'service','target'=>20]])
            ->assertOk()->assertJsonPath('data.metrics.0.value',2)->assertJsonPath('data.metrics.2.value',1)
            ->assertJsonPath('data.rows.0.4',50);
        $this->postJson($url,$range+['report'=>'inbound-sla','filter'=>['target'=>10]])
            ->assertOk()->assertJsonPath('data.metrics.2.value',0);
        $this->postJson($url,$range+['report'=>'inbound-calls','filter'=>['search'=>'lab_101'],'per_page'=>1])
            ->assertOk()->assertJsonPath('data.total',1)->assertJsonPath('data.rows.0.0',$first)
            ->assertJsonPath('data.rows.0.5',18);
        $this->postJson($url,$range+['report'=>'disposition-summary','filter'=>['category'=>$category]])
            ->assertOk()->assertJsonPath('data.rows.0.0','Resolved')->assertJsonPath('data.rows.0.3',100);
        $this->postJson($url,$range+['report'=>'billing-usage','filter'=>['group'=>'carrier','currency'=>'USD']])
            ->assertOk()->assertJsonPath('data.total',2)->assertJsonPath('data.rows.0.0','Lab carrier (lab-a)')
            ->assertJsonPath('data.rows.0.4',200)->assertJsonPath('data.rows.1.4',100);
        $this->postJson($url,$range+['report'=>'callbacks','filter'=>['target'=>20]])->assertUnprocessable();
        $this->postJson($url,[...$range,'to'=>'2027-02-01','report'=>'call-history'])->assertUnprocessable();
        $this->asMember($outsider);
        $this->postJson($url,$range+['report'=>'inbound-calls'])->assertNotFound();
    }

    public function test_metrics_timezone_pagination_and_private_expiring_csv(): void
    {
        [$owner,$org]=$this->member();
        [$other,$outside]=$this->member();
        config(['queue.default'=>'sync']);
        $this->travelTo(now()->setDate(2026,12,3)->setTime(12,0));
        $this->asMember($owner);
        foreach([[$org,'completed'],[$org,'incomplete'],[$outside,'completed']] as [$scope,$state]){
            DB::table('call_records')->insert(['organization_id'=>$scope->id,'correlation_id'=>(string)Str::uuid(),'state'=>$state,'last_event_at'=>'2026-12-01T21:00:00Z']);
        }
        $range=['from'=>'2026-12-01','to'=>'2026-12-02','timezone'=>'Asia/Karachi'];
        $url='/api/v1/organizations/'.$org->id.'/reports/';
        $this->postJson($url.'daily',$range+['per_page'=>1])->assertOk()->assertJsonPath('data.rows.0.calls',0)->assertJsonPath('data.rows.0.completion_percent',null);
        $this->postJson($url.'daily',$range+['per_page'=>1,'page'=>2])->assertOk()->assertJsonPath('data.rows.0.calls',2)->assertJsonPath('data.rows.0.completion_percent',50);
        $this->postJson($url.'daily',[...$range,'to'=>'2027-01-31'])->assertUnprocessable();
        $rid=(string)Str::uuid();
        $id=$this->withHeader('X-Request-ID',$rid)->postJson($url.'exports',$range)->assertAccepted()->json('data.id');
        $this->withHeader('X-Request-ID',$rid)->postJson($url.'exports',$range)->assertAccepted()->assertJsonPath('data.id',$id);
        $this->getJson($url.'exports')->assertJsonPath('meta.total',1);
        // Laravel may defer after-commit dispatch to the outer testing transaction; exercise the same idempotent handler.
        (new BuildReportExport($id))->handle(app(DailyReport::class));
        $csv=$this->postJson($url.'exports/'.$id.'/download')->assertOk()->json('data.csv');
        self::assertStringContainsString('2026-12-02,2,1,1,50,0,0',$csv);
        self::assertStringNotContainsString($owner->email,$csv);
        $this->assertDatabaseHas('identity_audit_events',['action'=>'reports.export.downloaded','actor_id'=>$owner->id]);
        $this->asMember($other);
        $this->postJson($url.'exports/'.$id.'/download')->assertNotFound();
        $this->asMember($owner);
        DB::table('report_exports')->where('id',$id)->update(['expires_at'=>now()->subMinute()]);
        $this->postJson($url.'exports/'.$id.'/download')->assertGone()->assertJsonPath('error.code', 'gone');
        $this->travelBack();
    }

    public function test_worker_rechecks_membership_before_generating_aggregates(): void
    {
        [$user,$org]=$this->member();
        $this->asMember($user);
        Queue::fake();
        $url='/api/v1/organizations/'.$org->id.'/reports/exports';
        $id=$this->postJson($url,['from'=>'2026-12-01','to'=>'2026-12-01','timezone'=>'UTC'])->assertAccepted()->json('data.id');
        Queue::assertPushed(BuildReportExport::class,fn($job)=>$job->exportId===$id);
        DB::table('organization_memberships')->where('organization_id',$org->id)->where('user_id',$user->id)->update(['role'=>'viewer']);
        (new BuildReportExport($id))->handle(app(DailyReport::class));
        $this->assertDatabaseHas('report_exports',['id'=>$id,'state'=>'denied','aggregate_csv'=>null]);
        $this->postJson($url.'/'.$id.'/download')->assertForbidden();
    }
}
