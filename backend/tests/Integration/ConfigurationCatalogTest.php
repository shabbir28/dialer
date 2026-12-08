<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\File;

final class ConfigurationCatalogTest extends WorkspaceTestCase
{
    public function test_transfer_rehearsal_persists_only_valid_extension_headers(): void
    {
        [$owner, $organization] = $this->member();
        $this->asMember($owner);
        $path = '/api/v1/organizations/'.$organization->id.'/configuration/transfer-destinations';
        $fields = ['target'=>'desk_101','priority'=>1,'codec'=>'ulaw'];
        $headers = "X-Route: Support\nX-Desk: Tier 2";
        $this->postJson($path, ['name'=>'Support transfer','fields'=>$fields + ['sip_headers'=>$headers]])
            ->assertCreated()->assertJsonPath('data.fields.sip_headers', $headers);
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.fields.sip_headers', $headers);
        foreach (["Via: internal", "X-Route: Support\r\nContact: bogus", implode("\n", array_fill(0, 9, 'X-Desk: Test'))] as $invalid) {
            $this->postJson($path, ['name'=>'Rejected transfer','fields'=>$fields + ['sip_headers'=>$invalid]])
                ->assertUnprocessable();
        }
    }

    public function test_caller_id_strategy_requires_an_organization_owned_mapping(): void
    {
        [$operator, $org] = $this->member();
        [$other, $foreign] = $this->member();
        $path = '/api/v1/organizations/'.$org->id.'/configuration/';
        $this->asMember($operator);
        $mapping = $this->postJson($path.'cid-apis', ['name'=>'Synthetic lookup', 'fields'=>[
            'status'=>'Active','endpoint_url'=>'https://fixture.example.test/lookup', 'method'=>'GET',
            'number_path'=>'caller.number', 'timeout'=>500,
        ]])->assertCreated()->json('data.id');
        $source = ['name'=>'Test source', 'fields'=>['pool'=>'fixture','daily_limit'=>1,'strategy'=>'CID API']];
        $this->postJson($path.'caller-id-sources',$source)->assertUnprocessable();
        $source['fields']['cid_api_id'] = $mapping;
        $this->asMember($other);
        $this->postJson('/api/v1/organizations/'.$foreign->id.'/configuration/caller-id-sources',$source)->assertUnprocessable();
        $this->asMember($operator);
        $id = $this->postJson($path.'caller-id-sources',$source)->assertCreated()->json('data.id');
        $this->deleteJson($path.'cid-apis/'.$mapping,['expected_version'=>1])->assertUnprocessable();
        $this->deleteJson($path.'caller-id-sources/'.$id,['expected_version'=>1])->assertOk();
        $this->deleteJson($path.'cid-apis/'.$mapping,['expected_version'=>1])->assertOk();
    }

    public function test_softphone_resolves_only_the_current_members_active_enabled_endpoint(): void
    {
        [$admin, $org] = $this->member();
        [$other, $otherOrg] = $this->member();
        $this->asMember($admin);
        $base = '/api/v1/organizations/'.$org->id;
        $profiles = $base.'/configuration/extension-profiles';
        $endpoint = $base.'/softphone/extension';
        $body = ['name'=>'Training station', 'fields'=>['asset_code'=>'DESK','number'=>'101','status'=>'Active','softphone'=>'Yes','assigned_user_id'=>$admin->id]];
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.extension', null);
        $this->postJson($base.'/carrier-assets',['code'=>'DESK','kind'=>'endpoint','name'=>'Training endpoint'])->assertCreated();
        $foreign = $body;
        $foreign['fields']['assigned_user_id'] = $other->id;
        $this->postJson($profiles,$foreign)->assertUnprocessable();
        $record = $this->postJson($profiles,$body)->assertCreated()->json('data.id');
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.extension.number','101')->assertJsonPath('data.mode','simulation');
        $this->asMember($other);
        $this->getJson($endpoint)->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$otherOrg->id.'/softphone/extension')->assertOk()->assertJsonPath('data.extension',null);
        $this->asMember($admin);
        $body['fields']['softphone'] = 'No';
        $this->patchJson($profiles.'/'.$record, $body + ['expected_version'=>1])->assertOk();
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.extension.number','101');
        $admin->update(['platform_role' => 'agent']);
        $this->asMember($admin->refresh());
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.extension',null);
    }

    public function test_caller_id_csv_normalizes_numbers_and_rejects_duplicates_without_mutating_the_pool(): void
    {
        [$owner, $org] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$org->id.'/configuration/caller-id-sources';
        $fields = ['pool'=>'local','daily_limit'=>5,'strategy'=>'By state'];
        $csv = "number,state,weight,name\r\n(202) 555-0100,dc,2,\"Test, desk\"";
        $normalized = "number,state,areacode,weight,name,provider,linetype,dno\n\"2025550100\",\"DC\",\"202\",\"2\",\"Test, desk\",\"\",\"\",\"\"";
        $id = $this->postJson($base, ['name'=>'Local numbers','fields'=>$fields+['numbers_csv'=>$csv]])
            ->assertCreated()->assertJsonPath('data.fields.numbers_csv',$normalized)->json('data.id');
        $this->patchJson($base.'/'.$id, ['name'=>'Duplicate numbers','expected_version'=>1,
            'fields'=>$fields+['numbers_csv'=>"number\n202-555-0100\n2025550100"],
        ])->assertUnprocessable();
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.version',1)->assertJsonPath('data.0.fields.numbers_csv',$normalized);
    }

    public function test_remote_agent_only_links_to_an_available_destination_in_its_organization(): void
    {
        [$owner, $org] = $this->member();
        [$other, $otherOrg] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$org->id.'/configuration/';
        $transfer = $this->postJson($base.'transfer-destinations', ['name'=>'Local desk',
            'fields'=>['target'=>'desk_100','priority'=>1,'codec'=>'ulaw'],
        ])->assertCreated()->json('data.id');
        $body = ['name'=>'Remote desk', 'fields'=>['answer_target'=>'transfer:'.$transfer,'lines'=>2]];
        $id = $this->postJson($base.'remote-agents',$body)->assertCreated()
            ->assertJsonPath('data.fields.endpoint','desk_100')->json('data.id');
        $this->asMember($other);
        $this->postJson('/api/v1/organizations/'.$otherOrg->id.'/configuration/remote-agents',$body)->assertUnprocessable();
        $this->asMember($owner);
        $this->deleteJson($base.'transfer-destinations/'.$transfer,['expected_version'=>1])->assertOk();
        $this->patchJson($base.'remote-agents/'.$id,$body+['expected_version'=>1])->assertUnprocessable();
        $this->postJson($base.'remote-agents',['name'=>'No target','fields'=>['lines'=>1]])->assertUnprocessable();
    }

    public function test_trunk_inventory_and_profile_save_together_and_reject_a_stale_profile_version(): void
    {
        [$owner, $org] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$org->id;
        $profile = ['group_id'=>1,'driver'=>'PJSIP','peer'=>'Other SIP peer','host'=>'fixture.example.test',
            'port'=>5060,'transport'=>'UDP','auth'=>'IP allowlist','codec'=>'PCMU','dtmf'=>'RFC4733',
            'media'=>'RTP','three_way'=>'disabled','channel_limit'=>3,'status'=>'ready','rate_micros'=>12000];
        $body = ['name'=>'Fixture trunk','code'=>'TRNK1','kind'=>'carrier'];
        $this->postJson($base.'/carrier-assets',$body+['profile'=>array_replace($profile,['port'=>0])])->assertUnprocessable();
        $this->getJson($base.'/carrier-assets')->assertOk()->assertJsonPath('meta.total',0);
        $id = $this->postJson($base.'/carrier-assets',$body+['profile'=>$profile])->assertCreated()->json('data.id');
        $this->getJson($base.'/configuration/sip-profiles')->assertOk()->assertJsonPath('data.0.fields.asset_code','TRNK1')
            ->assertJsonPath('data.0.fields.rate_micros',12000);
        $this->patchJson($base.'/carrier-assets/'.$id,['name'=>'Renamed trunk','profile'=>$profile,'expected_profile_version'=>1])->assertOk();
        $this->patchJson($base.'/carrier-assets/'.$id,['name'=>'Stale trunk','profile'=>$profile,'expected_profile_version'=>1])->assertConflict();
        $this->getJson($base.'/carrier-assets')->assertOk()->assertJsonPath('data.0.name','Renamed trunk');
        $this->getJson($base.'/configuration/sip-profiles')->assertOk()->assertJsonPath('data.0.version',2);
    }

    public function test_catalog_records_are_typed_scoped_versioned_and_archived(): void
    {
        [$owner, $org] = $this->member();
        [$viewer, $other] = $this->member('viewer');
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$org->id.'/configuration/';
        $campaignId = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', [
            'code'=>'CATALOG', 'name'=>'Configuration fixture', 'kind'=>'service',
        ])->assertCreated()->json('data.id');
        foreach (['TRUNK1'=>'carrier', 'NODE1'=>'server','EXT1'=>'endpoint'] as $code => $assetKind) {
            $this->postJson('/api/v1/organizations/'.$org->id.'/carrier-assets', [
                'code'=>$code, 'name'=>$code, 'kind'=>$assetKind,
            ])->assertCreated();
        }
        foreach (File::json(resource_path('configuration-catalog.json')) as $kind => $definition) {
            $fields = [];
            foreach ($definition['fields'] as $field) {
                if (($field['type'] ?? null) === 'list' || in_array($field['key'],['cid_api_id','choices','answer_target'],true)) {
                    continue; // Dedicated workflow tests cover structured lists and conditional options.
                }
                $fields[$field['key']] = match (true) {
                    $field['key'] === 'campaign_id' => $campaignId,
                    $field['key'] === 'assigned_user_id' => $owner->id,
                    $field['key'] === 'trunk_code' => 'TRUNK1',
                    $field['key'] === 'sip_headers' => 'X-Route: Support',
                    $field['key'] === 'numbers_csv' => "number,state\n2025550100,DC",
                    $field['key'] === 'shortcut' => 'C',
                    $field['key'] === 'endpoint_url' => 'https://caller.example.test/lookup',
                    $field['key'] === 'asset_code' => match ($kind) {'load-balancing'=>'NODE1', 'extension-profiles'=>'EXT1', default=>'TRUNK1'},
                    $kind === 'extension-profiles' && in_array($field['key'], ['number','caller_id','forward_always','forward_busy','forward_timeout'], true) => '101',
                    in_array($field['key'], ['host','trunk_host','from_domain'], true) => 'node.example.test',
                    $kind === 'sip-profiles' && in_array($field['key'], ['tech_prefix','caller_override','routing_prefix'], true) => '1202',
                    $field['key'] === 'language' => 'en',
                    $kind === 'dialplan-entries' && $field['key'] === 'pattern' => '_8XX',
                    in_array($field['key'], ['email','voicemail_email'], true) => 'vendor@example.test',
                    $field['key'] === 'phone' => '555-0100',
                    $field['key'] === 'website' => 'https://example.test',
                    isset($field['options']) => $field['options'][0],
                    ($field['type'] ?? '') === 'integer' => $field['min'],
                    ($field['type'] ?? '') === 'timezone' => 'UTC',
                    in_array($field['key'], ['opens', 'closes'], true) => '09:00',
                    default => 'sub_lab',
                };
            }
            $uri = $base.$kind;
            $body = ['name' => 'Synthetic rehearsal', 'fields' => $fields];
            $id = $this->postJson($uri, $body)->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
            if ($kind === 'global-defaults') {
                $this->postJson($uri, $body)->assertConflict();
            }
            $this->getJson($uri)->assertOk()->assertJsonPath('data.0.id', $id);
            $this->patchJson($uri.'/'.$id, $body + ['expected_version' => 1])->assertOk()->assertJsonPath('data.version', 2);
            $this->deleteJson($uri.'/'.$id, ['expected_version'=>1])->assertConflict();
            $this->asMember($viewer);
            $this->getJson($uri)->assertNotFound();
            $otherUri = '/api/v1/organizations/'.$other->id.'/configuration/'.$kind;
            $this->getJson($otherUri)->assertOk()->assertJsonPath('meta.total', 0);
            $this->postJson($otherUri, $body)->assertForbidden();
            $this->asMember($owner);
            if ($kind === 'blacklist') {
                $this->postJson('/api/v1/organizations/'.$org->id.'/compliance/eligibility',
                    ['scope'=>'outbound','subject_ref'=>'sub_lab'])->assertOk()->assertJsonPath('data.reason','suppressed');
                $lists = '/api/v1/organizations/'.$org->id.'/lead-lists';
                $list = $this->postJson($lists, ['name'=>'Synthetic import'])->assertCreated()->json('data.id');
                $this->postJson($lists.'/'.$list.'/records', ['subject_ref'=>'sub_lab','provenance'=>'lab'])->assertUnprocessable();
                $this->postJson($lists.'/'.$list.'/imports', ['mode'=>'preview','provenance'=>'lab','csv'=>"subject_ref\nsub_lab"])
                    ->assertOk()->assertJsonPath('data.quarantined.0.reason', 'suppressed');
            }
            $this->deleteJson($uri.'/'.$id, ['expected_version'=>2])->assertOk();
            $this->getJson($uri)->assertOk()->assertJsonPath('meta.total', 0);
        }
        $this->postJson($base.'pause-codes', ['name'=>'Test','fields'=>['position'=>'bad','code'=>'ok']])->assertUnprocessable();
        $this->postJson($base.'pause-codes', ['name'=>'Test','fields'=>['unknown'=>'field']])->assertUnprocessable();
        $this->getJson($base.'unknown')->assertNotFound();
    }
}
