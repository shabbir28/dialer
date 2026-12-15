<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Hash;

final class InboundFlowTest extends WorkspaceTestCase
{
    public function test_conference_room_access_is_versioned_private_and_organization_scoped(): void
    {
        [$owner, $org] = $this->member();
        [$outsider] = $this->member();
        $this->asMember($owner);
        $base = "/api/v1/organizations/{$org->id}";
        $rooms = $base.'/configuration/conferences';
        $entry = ['name' => 'Local conference', 'fields' => (object) []];
        $this->postJson($rooms, $entry + ['access' => ['guest_pin' => 'abc']])
            ->assertUnprocessable()->assertJsonValidationErrors('access.guest_pin', 'error.details');
        $this->postJson($rooms, $entry + ['access' => ['guest_pin' => '001234', 'host_pin' => '001234']])
            ->assertUnprocessable();
        $this->getJson($rooms)->assertOk()->assertJsonCount(0, 'data');
        $created = $this->postJson($rooms, $entry + ['access' => ['guest_pin' => '001234', 'host_pin' => '987654']])
            ->assertCreated()->assertJsonPath('data.access.guest_pin_set', true)
            ->assertJsonPath('data.access.host_pin_set', true)->assertJsonMissingPath('data.access.guest_pin');
        $id = $created->json('data.id');
        $hashes = ConfigurationRecord::where('organization_id', $org->id)->where('kind', 'conference-access')
            ->where('name', (string) $id)->firstOrFail()->fields;
        self::assertTrue(Hash::check('001234', $hashes['guest_pin']));
        self::assertTrue(Hash::check('987654', $hashes['host_pin']));
        $this->getJson($rooms)->assertOk()->assertJsonPath('data.0.access.host_pin_set', true)
            ->assertJsonMissingPath('data.0.access.host_pin');
        $this->getJson($base.'/configuration/conference-access')->assertNotFound();
        $targets = $base.'/inbound/number-routing-options';
        $this->getJson($targets)->assertOk()->assertJsonPath('data.conference.0.id', $id);
        $closing = ['name' => 'Local conference', 'fields' => ['open' => 'No', 'seats' => 16], 'expected_version' => 1];
        $this->patchJson($rooms.'/'.$id, $closing + ['access' => ['guest_pin' => '987654']])->assertUnprocessable();
        $this->patchJson($rooms.'/'.$id, $closing)->assertOk()->assertJsonPath('data.access.guest_pin_set', true);
        $this->getJson($targets)->assertOk()->assertJsonCount(0, 'data.conference');
        $this->patchJson($rooms.'/'.$id, $closing + ['access' => ['clear_guest_pin' => true]])->assertConflict();
        $this->patchJson($rooms.'/'.$id, [...$closing, 'expected_version' => 2, 'access' => ['clear_guest_pin' => true]])
            ->assertOk()->assertJsonPath('data.access.guest_pin_set', false)->assertJsonPath('data.access.host_pin_set', true);
        $this->asMember($outsider);
        $this->getJson($rooms)->assertNotFound();
        $this->patchJson($rooms.'/'.$id, [...$closing, 'expected_version' => 3])->assertNotFound();
        $this->asMember($owner);
        $this->deleteJson($rooms.'/'.$id, ['expected_version' => 3])->assertOk();
        $this->getJson($rooms)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_typed_number_destinations_screening_and_capture_are_scoped_and_versioned(): void
    {
        [$actor, $org] = $this->member();
        [$otherActor, $other] = $this->member();
        $this->asMember($otherActor);
        $foreign = $this->postJson("/api/v1/organizations/{$other->id}/configuration/conferences", [
            'name' => 'Foreign room', 'fields' => ['extension'=>'2001', 'seats'=>8, 'open'=>'Yes'],
        ])->assertCreated()->json('data.id');
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}";
        $room = $this->postJson($base.'/configuration/conferences', [
            'name' => 'Rehearsal room', 'fields' => ['extension'=>'2002', 'seats'=>8, 'open'=>'Yes'],
        ])->assertCreated()->json('data.id');
        $extension = $this->postJson($base.'/carrier-assets', [
            'name'=>'Mailbox station','code'=>'EXT2003','kind'=>'endpoint',
            'profile'=>['number'=>'2003','status'=>'Active','voicemail'=>'Yes'],
        ])->assertCreated()->json('data.id');
        $options = $this->getJson($base.'/inbound/number-routing-options')->assertOk()
            ->assertJsonPath('data.conference.0.id',$room)->assertJsonCount(1,'data.conference');
        $options->assertJsonPath('data.voicemail.0.name','Mailbox station')->assertJsonPath('data.extension.0.name','Mailbox station');
        $fields = ['active'=>true,'route_type'=>'conference','route_id'=>$room,
            'screening_rules'=>[['field'=>'area-code','decision'=>'Block','enabled'=>true,'value'=>'202, 212']],
            'capture_headers'=>[['header'=>'X-Source','kind'=>'custom','field'=>'source_code']]];
        $body = ['code'=>'did_12025550123','kind'=>'did','name'=>'Local number','settings'=>$fields];
        $url = $base.'/inbound/destinations';
        $this->postJson($url, [...$body,'settings'=>[...$fields,'route_id'=>$foreign]])->assertUnprocessable();
        $this->postJson($url, [...$body,'settings'=>[...$fields,'screening_rules'=>[['field'=>'state','decision'=>'Block','enabled'=>true,'value'=>'123']]]])
            ->assertUnprocessable();
        $this->postJson($url, [...$body,'settings'=>[...$fields,'capture_headers'=>[['header'=>'Authorization','kind'=>'custom','field'=>'source']]]])
            ->assertUnprocessable();
        $id = $this->postJson($url,$body)->assertCreated()->assertJsonPath('data.status','draft')->json('data.id');
        $this->getJson($url.'/'.$id.'/settings')->assertOk()->assertJsonPath('data.settings.capture_headers.0.header','X-Source');
        $this->postJson($url.'/'.$id.'/approval')->assertOk();
        // An approved number can be taken back to a draft, and a draft can be approved again.
        $this->deleteJson($url.'/'.$id.'/approval')->assertOk()->assertJsonPath('data.status','draft');
        $this->getJson($url.'?with_settings=1')->assertOk()->assertJsonPath('data.0.status','draft');
        $this->postJson($url.'/'.$id.'/approval')->assertOk()->assertJsonPath('data.status','approved');
        $update = ['expected_version'=>1,'settings'=>[...$fields,'active'=>false]];
        $this->putJson($url.'/'.$id.'/settings',$update)->assertOk()->assertJsonPath('data.settings.active',false);
        $this->putJson($url.'/'.$id.'/settings',$update)->assertConflict();
        $this->getJson($url.'?with_settings=1')->assertOk()->assertJsonPath('data.0.status','approved')
            ->assertJsonPath('data.0.settings.active',false);
        $mailbox = $options->json('data.voicemail.0.id');
        $mailboxFields = [...$fields,'route_type'=>'voicemail','route_id'=>$mailbox];
        $this->putJson($url.'/'.$id.'/settings',['expected_version'=>2,'settings'=>$mailboxFields])->assertOk();
        $this->deleteJson($base.'/carrier-assets/'.$extension)->assertOk();
        $this->getJson($base.'/inbound/number-routing-options')->assertOk()->assertJsonCount(0,'data.voicemail');
        $this->putJson($url.'/'.$id.'/settings',['expected_version'=>3,'settings'=>[...$mailboxFields,'active'=>false]])->assertOk();
        $this->putJson($url.'/'.$id.'/settings',['expected_version'=>4,'settings'=>$mailboxFields])->assertUnprocessable();
        $this->asMember($otherActor);
        $this->getJson($base.'/inbound/number-routing-options')->assertNotFound();
    }

    public function test_number_import_previews_normalizes_and_keeps_new_numbers_as_scoped_drafts(): void
    {
        [$actor, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/inbound/destinations";
        $csv = "Number,Description\n+1 (202) 555-0100,Local support\n12025550100,Duplicate\n12025550101,Second line";
        $this->postJson($base.'/number-import', ['csv'=>$csv,'apply'=>false])->assertOk()
            ->assertJsonPath('data.accepted',2)->assertJsonPath('data.rows.0.number','+12025550100')
            ->assertJsonPath('data.rows.1.status','duplicate');
        $this->getJson($base)->assertOk()->assertJsonCount(0,'data');
        $this->postJson($base.'/number-import', ['csv'=>"12025550103\ninvalid",'apply'=>true])->assertUnprocessable();
        $this->getJson($base)->assertOk()->assertJsonCount(0,'data');
        $this->postJson($base.'/number-import', ['csv'=>$csv,'apply'=>true])->assertOk()->assertJsonPath('data.accepted',2);
        $this->postJson($base.'/number-import', ['csv'=>$csv,'apply'=>true])->assertOk()->assertJsonPath('data.accepted',0);
        $destinations = $this->getJson($base.'?with_settings=1')->assertOk()->assertJsonCount(2,'data')
            ->assertJsonPath('data.0.settings.description','Local support')->assertJsonPath('data.0.status','draft');
        $id = $destinations->json('data.0.id');
        $this->putJson($base.'/'.$id.'/settings',['expected_version'=>1,'name'=>'Renamed support','settings'=>['description'=>'Updated']])->assertOk();
        $this->putJson($base.'/'.$id.'/settings',['expected_version'=>1,'name'=>'Stale name','settings'=>[]])->assertConflict();
        $this->getJson($base.'?with_settings=1')->assertOk()->assertJsonPath('data.0.name','Renamed support');
        $this->asMember($outsider);
        $this->postJson($base.'/number-import', ['csv'=>$csv,'apply'=>false])->assertNotFound();
        $this->postJson("/api/v1/organizations/{$other->id}/inbound/destinations/number-import", ['csv'=>$csv,'apply'=>false])
            ->assertOk()->assertJsonPath('data.accepted',2);
    }

    public function test_only_approved_tenant_destinations_and_acyclic_reachable_graphs_can_be_saved(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}/inbound";
        $did = $this->postJson("$base/destinations", [
            "code" => "support-line",
            "name" => "Support line",
            "kind" => "did",
        ])
            ->assertCreated()
            ->json("data.id");
        $queue = $this->postJson("$base/destinations", [
            "code" => "service-desk",
            "name" => "Desk",
            "kind" => "queue",
        ])
            ->assertCreated()
            ->json("data.id");
        $graph = [
            "entry" => "menu",
            "nodes" => [
                [
                    "key" => "menu",
                    "type" => "menu",
                    "choices" => [["digit" => "1", "to" => "desk"]],
                    "fallback" => "finish",
                ],
                ["key" => "desk", "type" => "queue", "destination_id" => $queue],
                ["key" => "finish", "type" => "stop"],
            ],
        ];
        $input = ["name" => "Support draft", "did_id" => $did, "graph" => $graph];
        $this->postJson("$base/flows", $input)->assertUnprocessable();
        $this->postJson("$base/destinations/$did/approval")->assertOk();
        $this->postJson("$base/flows", $input)->assertUnprocessable();
        $this->postJson("$base/destinations/$queue/approval")->assertOk();
        $this->getJson("$base/destinations")->assertOk()->assertJsonPath("meta.total", 2)
            ->assertJsonFragment(["code"=>"service-desk", "status"=>"approved"]);
        $id = $this->postJson("$base/flows", $input)
            ->assertCreated()
            ->assertJsonPath("data.version", 1)
            ->json("data.id");
        $this->patchJson("$base/flows/$id", [...$input, "expected_version" => 1])
            ->assertOk()
            ->assertJsonPath("data.version", 2);
        $this->getJson("$base/flows")->assertOk()->assertJsonPath("data.0.id", $id)->assertJsonPath("data.0.version", 2);
        $this->patchJson("$base/flows/$id", [...$input, "expected_version" => 1])->assertConflict();
        foreach (["missing", "menu"] as $bad) {
            $copy = $graph;
            $copy["nodes"][0]["fallback"] = $bad;
            $this->postJson("$base/flows", [...$input, "graph" => $copy])->assertUnprocessable();
        }
        $copy = $graph;
        unset($copy["nodes"][0]["fallback"]);
        $this->postJson("$base/flows", [...$input, "graph" => $copy])->assertUnprocessable();
        [$outsider, $other] = $this->member();
        $this->asMember($outsider);
        $this->getJson("$base/flows")->assertNotFound();
        $this->getJson("$base/destinations")->assertNotFound();
        $this->postJson("/api/v1/organizations/{$other->id}/inbound/flows", $input)->assertUnprocessable();
    }

    public function test_inbound_history_is_scoped_and_labelled_stale_against_observation_time(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $base = "/api/v1/organizations/{$org->id}";
        $this->postJson("$base/calls/fixture-replays", ["scenario" => "complete"])->assertOk();
        $this->postJson("$base/calls/fixture-replays", ["scenario" => "partial"])->assertOk();
        $this->getJson("$base/inbound/history")
            ->assertOk()
            ->assertJsonCount(1, "data")
            ->assertJsonPath("data.0.queue_code", "service-desk")
            ->assertJsonPath("data.0.source", "synthetic")
            ->assertJsonPath("data.0.stale", true);
    }
}
