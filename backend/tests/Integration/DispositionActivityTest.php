<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DispositionActivityTest extends WorkspaceTestCase
{
    public function test_saved_outcomes_are_filtered_by_save_time_workspace_and_campaign_and_exported_across_pages(): void
    {
        [$actor, $org] = $this->member();
        [$other, $foreign] = $this->member();
        $this->asMember($actor);
        $root = '/api/v1/organizations/'.$org->id;
        $url = $root.'/disposition-activity';
        $period = '?from=2026-12-09T00:00:00Z&to=2026-12-10T00:00:00Z';
        $fe = $this->postJson($root.'/campaigns', ['name'=>'FE','code'=>'FE','kind'=>'service'])->assertCreated()->json('data.id');
        $med = $this->postJson($root.'/campaigns', ['name'=>'Medicare','code'=>'MED','kind'=>'service'])->assertCreated()->json('data.id');
        $settings = $root.'/configuration/disposition-codes';
        $rule = $this->postJson($settings, ['name'=>'Call back','fields'=>['category'=>'Contact','code'=>'CB','position'=>1,'campaign_id'=>$fe]])
            ->assertCreated()->json('data.id');
        $base = ['organization_id'=>$org->id,'user_id'=>$actor->id,'direction'=>'inbound','number'=>'1001',
            'duration_seconds'=>10,'outcome'=>'completed','started_at'=>'2026-12-07 08:00:00+00','created_at'=>'2026-12-09 00:00:00+00'];
        $save = static function (array $fields) use ($base): void {
            DB::table('softphone_calls')->insert($fields + ['client_ref'=>(string) Str::uuid()] + $base);
        };
        $snapshot = ['id'=>$rule,'code'=>'CB','label'=>'Call back'];
        $save(['disposition_snapshot'=>json_encode($snapshot)]); // Older saved disposition resolves its catalog link.
        $save(['disposition_snapshot'=>json_encode(['campaign_id'=>$med,'label'=>'=unsafe'] + $snapshot)]);
        $save(['disposition'=>'wrong_number']);
        $save(['disposition_snapshot'=>json_encode(['campaign_id'=>null] + $snapshot)]);
        $save([]); // No disposition was recorded.
        $save(['disposition'=>'after','created_at'=>'2026-12-10 00:00:00+00']);
        $save(['disposition'=>'outside','organization_id'=>$foreign->id,'user_id'=>$other->id]);
        $call = DB::table('call_records')->insertGetId(['organization_id'=>$org->id,'correlation_id'=>'mock-report','last_event_at'=>now()]);
        $list = $this->postJson($root.'/lead-lists',['name'=>'Test list'])->assertCreated()->json('data.id');
        $lead = $this->postJson($root.'/lead-lists/'.$list.'/records',['subject_ref'=>'sub_report','provenance'=>'lab'])->assertCreated()->json('data.id');
        $category = $this->postJson($root.'/disposition-categories',['name'=>'Follow up','effect'=>'none'])->assertCreated()->json('data.id');
        $record = $this->postJson($root.'/dispositions',['lead_id'=>$lead,'call_id'=>$call,'category_id'=>$category])->assertCreated()->json('data.id');
        DB::table('call_dispositions')->where('id',$record)->update(['recorded_at'=>'2026-12-09 13:00:00+00']);

        $this->getJson($url.$period.'&per_page=1')->assertOk()->assertJsonPath('meta.total',5)
            ->assertJsonPath('data.0.source','Call record')->assertJsonPath('data.0.disposition','Follow up');
        $this->getJson($url.$period.'&campaign='.$fe)->assertOk()->assertJsonCount(1,'data')
            ->assertJsonPath('data.0.campaign','FE')->assertJsonPath('data.0.disposition','Call back');
        $this->getJson($url.$period.'&campaign=global')->assertOk()->assertJsonCount(3,'data');
        $this->getJson($url.$period.'&campaign='.$med)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.campaign','Medicare');
        $csv = $this->get($url.'/export'.$period)->assertOk()->assertDownload('call-dispositions.csv')->streamedContent();
        self::assertCount(6, explode("\n", trim($csv)));
        self::assertStringContainsString("'=unsafe", $csv);
        self::assertStringNotContainsString('outside', $csv);
        $selected = $this->get($url.'/export'.$period.'&campaign='.$fe)->assertOk()->streamedContent();
        self::assertCount(2, explode("\n", trim($selected)));
        $this->getJson($url)->assertUnprocessable();
        $this->getJson($url.'?from=2026-12-10T00:00:00Z&to=2026-12-09T00:00:00Z')->assertUnprocessable();
        $this->getJson($url.$period.'&campaign=invalid')->assertUnprocessable();
        $this->asMember($other);
        $this->getJson($url.$period)->assertNotFound();
        $this->getJson($url.'/export'.$period)->assertNotFound();
    }

    public function test_admin_can_view_the_report_and_softphone_only_roles_cannot_read_or_export_it(): void
    {
        [$admin, $org] = $this->member('manager', User::ROLES['admin']);
        [$agent] = $this->member('viewer', User::ROLES['agent']);
        $org->members()->attach($agent, ['role'=>'viewer']);
        $url = '/api/v1/organizations/'.$org->id.'/disposition-activity';
        $period = '?from=2026-12-08T00:00:00Z&to=2026-12-09T00:00:00Z';
        $this->getJson($url.$period)->assertUnauthorized();
        $this->asMember($admin);
        $this->getJson($url.$period)->assertOk()->assertJsonPath('meta.total',0);
        $this->asMember($agent);
        $this->getJson($url.$period)->assertForbidden();
        $this->getJson($url.'/export'.$period)->assertForbidden();
    }
}
