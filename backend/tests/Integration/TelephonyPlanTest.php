<?php

declare(strict_types=1);

namespace Tests\Integration;

final class TelephonyPlanTest extends WorkspaceTestCase
{
    private string $base;

    private function setupOrganization(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $this->base = '/api/v1/organizations/'.$org->id;
    }

    private function asset(string $code, string $kind): void
    {
        $this->postJson($this->base.'/carrier-assets', ['name'=>$code, 'code'=>$code, 'kind'=>$kind])->assertCreated();
    }

    private function save(string $kind, array $fields, int $status = 201): int
    {
        $response = $this->postJson($this->base.'/configuration/'.$kind, [
            'name'=>$fields['asset_code'] ?? 'Office bridge', 'fields'=>$fields,
        ])->assertStatus($status);
        return (int) $response->json('data.id');
    }

    private function node(string $code, int $limit): array
    {
        return ['asset_code'=>$code, 'group_id'=>7, 'major'=>'22', 'driver'=>'PJSIP',
            'host'=>strtolower($code).'.example.test', 'port'=>5060, 'channel_limit'=>$limit,
            'used_channels'=>5, 'reserve'=>2, 'status'=>'ready'];
    }

    private function trunk(string $code, string $peer): array
    {
        return ['asset_code'=>$code, 'group_id'=>7, 'driver'=>'PJSIP', 'peer'=>$peer, 'host'=>'carrier.example.test',
            'port'=>5060, 'transport'=>'UDP', 'auth'=>'IP allowlist', 'codec'=>'PCMU', 'dtmf'=>'RFC4733',
            'media'=>'RTP', 'three_way'=>'enabled', 'channel_limit'=>8, 'used_channels'=>1, 'status'=>'ready'];
    }

    private function entry(): array
    {
        return ['context'=>'office', 'pattern'=>'_8NX', 'priority'=>1, 'group_id'=>7, 'bridge'=>'three-way', 'status'=>'enabled'];
    }

    public function test_preview_selects_capacity_rotates_compatible_peers_and_checks_opensips_dialogs(): void
    {
        $this->setupOrganization();
        foreach (['N1'=>12, 'N2'=>30] as $code=>$limit) {
            $this->asset($code, 'server');
            $this->save('load-balancing', $this->node($code, $limit));
        }
        foreach (['T1'=>'FreeSWITCH Sofia', 'T2'=>'Go SIP engine', 'T3'=>'Asterisk chan_sip'] as $code=>$peer) {
            $this->asset($code, 'carrier');
            $this->save('sip-profiles', $this->trunk($code, $peer));
        }
        $this->save('dialplan-entries', $this->entry());
        $this->save('dialplan-entries', array_replace($this->entry(), ['priority'=>2, 'bridge'=>'two-party']));
        $body = ['context'=>'office', 'extension'=>'820', 'sequence'=>0];
        $url = $this->base.'/telephony/preview';
        $sample = "Destination:: sip:n2.example.test:5060 id=1 enabled=yes auto-re=on\nResource:: dialogs max=40 load=39\n"
            ."Destination:: sip:n1.example.test:5060 id=2 enabled=yes auto-re=on\nResource:: dialogs max=8 load=6";
        $first = $this->postJson($url, $body)->assertOk()->assertJsonPath('data.source', 'simulation')
            ->assertJsonPath('data.decision', 'planned')->assertJsonPath('data.node', 'N2')->assertJsonPath('data.trunk', 'T1')
            ->assertJsonPath('data.node_channels', 3)->assertJsonPath('data.trunk_channels', 2)->assertJsonPath('data.free_after', 20)->json('data');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data', $first);
        $this->postJson($url, array_replace($body, ['sequence'=>1]))->assertOk()->assertJsonPath('data.peer', 'Go SIP engine');
        $this->postJson($url, array_replace($body, ['sequence'=>2]))->assertOk()->assertJsonPath('data.peer', 'Asterisk chan_sip')
            ->assertJsonPath('data.driver', 'PJSIP');
        $this->postJson($url, $body + ['opensips_sample'=>$sample])->assertOk()->assertJsonPath('data.node', 'N1')
            ->assertJsonPath('data.proxy_dialogs_free', 2)->assertJsonPath('data.trunk_free_after', 5);
        $this->postJson($url, $body + ['opensips_sample'=>str_replace('enabled=yes','enabled=no',$sample)])
            ->assertOk()->assertJsonPath('data.reason', 'no_eligible_node');
        $this->postJson($url, $body + ['opensips_sample'=>'not an OpenSIPS sample'])->assertUnprocessable();
        $this->postJson($url, $body + ['peer_offer'=>['codec'=>'Opus']])->assertOk()->assertJsonPath('data.reason','no_compatible_trunk');
        $this->postJson($url, $body + ['peer_offer'=>['transport'=>'UDP', 'media'=>'RTP']])->assertOk()->assertJsonPath('data.decision','planned');
        $this->postJson($url, array_replace($body, ['extension'=>'810']))->assertOk()->assertJsonPath('data.reason','no_matching_entry');
        [$outsider] = $this->member();
        $this->asMember($outsider);
        $this->postJson($url, $body)->assertNotFound();
    }

    public function test_profile_constraints_legacy_driver_missing_occupancy_and_bridge_limits(): void
    {
        $this->setupOrganization();
        $this->asset('N1', 'server');
        $this->asset('T1', 'carrier');
        $node = array_replace($this->node('N1', 12), ['driver'=>'chan_sip']);
        $this->save('load-balancing', $node, 422);
        $node['major'] = '20';
        $id = $this->save('load-balancing', $node);
        $this->save('load-balancing', $node, 422);
        $trunk = array_replace($this->trunk('T1', 'Asterisk chan_sip'), ['driver'=>'chan_sip', 'three_way'=>'disabled']);
        $this->save('sip-profiles', array_replace($trunk, ['media'=>'SRTP-SDES']), 422);
        $this->save('sip-profiles', $trunk);
        $entry = $this->entry();
        $entryId = $this->save('dialplan-entries', $entry);
        $this->save('dialplan-entries', array_replace($entry, ['pattern'=>'8NX']), 422);
        $this->save('dialplan-entries', array_replace($entry, ['pattern'=>'Dial(any)']), 422);
        $body = ['context'=>'office', 'extension'=>'820', 'sequence'=>0];
        $url = $this->base.'/telephony/preview';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.reason', 'no_compatible_trunk');
        $this->patchJson($this->base.'/configuration/dialplan-entries/'.$entryId, [
            'expected_version'=>1, 'name'=>'Two party', 'fields'=>array_replace($entry, ['bridge'=>'two-party']),
        ])->assertOk();
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.node_channels', 2)->assertJsonPath('data.free_after', 3);
        unset($node['used_channels']);
        $this->patchJson($this->base.'/configuration/load-balancing/'.$id, [
            'expected_version'=>1, 'name'=>'Legacy node', 'fields'=>$node,
        ])->assertOk();
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.reason', 'no_eligible_node');
    }

    public function test_trunk_preview_and_failover_use_saved_filters_and_lifecycle(): void
    {
        $this->setupOrganization();
        $this->asset('N1', 'server');
        $this->save('load-balancing', $this->node('N1', 20));
        $this->asset('T1', 'carrier');
        $this->asset('T2', 'carrier');
        $this->asset('E1', 'endpoint');
        $trunk = $this->trunk('T1', 'FreeSWITCH Sofia') + [
            'routing_prefix' => '82',
            'tech_prefix' => '7#',
            'routing_conditions' => [
                ['field' => 'state', 'operator' => 'is any of', 'values' => ['CA', 'TX']],
                ['field' => 'line_type', 'operator' => 'does not equal', 'values' => ['L']],
            ],
        ];
        $bad = $trunk;
        $bad['routing_conditions'][1]['values'] = ['L', 'V'];
        $this->save('sip-profiles', $bad, 422);
        $this->save('sip-profiles', $trunk);
        $this->save('sip-profiles', $this->trunk('T2', 'Go SIP engine'));
        $this->save('dialplan-entries', $this->entry());
        $inventory = $this->base.'/carrier-assets';
        $assets = collect($this->getJson($inventory)->assertOk()->json('data'))->keyBy('code');
        $selected = $inventory.'/'.$assets['T1']['id'];
        $preview = $selected.'/preview';
        $lead = ['state' => 'CA', 'line_type' => 'W'];
        $this->postJson($preview, ['digits' => '820', 'lead' => $lead])->assertOk()
            ->assertJsonPath('data.reason', 'eligible')->assertJsonPath('data.planned_digits', '7#820')
            ->assertJsonPath('data.free_channels', 7);
        $this->postJson($preview, ['digits' => '820', 'lead' => ['state' => 'CA']])->assertOk()->assertJsonPath('data.reason', 'routing_filter');
        $this->postJson($preview, ['digits' => '830', 'lead' => $lead])->assertOk()->assertJsonPath('data.reason', 'routing_filter');
        $this->postJson($preview, ['digits' => '820', 'lead' => ['area_code' => 202]])->assertUnprocessable();
        $this->postJson($inventory.'/'.$assets['E1']['id'].'/preview', ['digits' => '820'])->assertNotFound();
        $route = $this->base.'/telephony/preview';
        $input = ['context' => 'office', 'extension' => '820', 'sequence' => 0];
        $this->postJson($route, $input + ['lead' => $lead])->assertOk()->assertJsonPath('data.trunk', 'T1');
        $this->postJson($route, $input)->assertOk()->assertJsonPath('data.trunk', 'T2');
        unset($trunk['asset_code']);
        $trunk['status'] = 'draining';
        $body = ['expected_profile_version' => 1, 'profile' => $trunk];
        $this->patchJson($selected, $body)->assertOk();
        $this->patchJson($selected, $body)->assertConflict();
        $this->postJson($preview, ['digits' => '820', 'lead' => $lead])->assertOk()->assertJsonPath('data.reason', 'draining');
        $this->postJson($route, $input + ['lead' => $lead])->assertOk()->assertJsonPath('data.trunk', 'T2');
        [$outsider] = $this->member();
        $this->asMember($outsider);
        $this->postJson($preview, ['digits' => '820'])->assertNotFound();
    }

    public function test_campaign_routing_uses_published_role_and_explains_failover(): void
    {
        [$owner, $org] = $this->member();
        [$reviewer] = $this->member();
        $org->members()->attach($reviewer, ['role'=>'owner']);
        $this->asMember($owner);
        $this->base = '/api/v1/organizations/'.$org->id;
        $this->asset('N1', 'server');
        $this->save('load-balancing', $this->node('N1', 30));
        $this->asset('T1', 'carrier');
        $this->save('sip-profiles', $this->trunk('T1', 'Go SIP engine'));
        $this->asset('T2', 'carrier');
        $this->save('sip-profiles', $this->trunk('T2', 'FreeSWITCH Sofia') + ['routing_prefix'=>'82']);
        $this->save('dialplan-entries', $this->entry());
        $inventory = collect($this->getJson($this->base.'/carrier-assets')->assertOk()->json('data'))->keyBy('code');
        $options = ['dial_mode'=>'Ratio', 'requested_status'=>'Active',
            'manual_trunk'=>$inventory['T2']['id'], 'auto_trunk'=>$inventory['T1']['id']];
        $campaign = $this->postJson($this->base.'/campaigns', ['name'=>'Synthetic routing', 'code'=>'ROUTE',
            'kind'=>'outreach', 'options'=>$options])->assertCreated()->json('data.id');
        $url = $this->base.'/telephony/preview';
        $body = ['context'=>'office', 'extension'=>'820', 'sequence'=>0, 'campaign_id'=>$campaign, 'call_kind'=>'manual'];
        $draftOnly = $this->postJson($this->base.'/campaigns', ['name'=>'Synthetic draft', 'code'=>'DRAFT', 'kind'=>'outreach',
            'options'=>array_replace($options, ['requested_status'=>'Draft'])])->assertCreated()->json('data.id');
        $this->postJson($url, array_replace($body, ['campaign_id'=>$draftOnly]))->assertOk()->assertJsonPath('data.reason','campaign_not_active');
        $this->postJson($url, array_diff_key($body, ['call_kind'=>true]))->assertUnprocessable();
        // Saving as Active applies immediately; no separate approval step.
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.trunk','T2')
            ->assertJsonPath('data.selection','preferred')->assertJsonPath('data.campaign_revision',1)
            ->assertJsonPath('data.trace.3.reason','preferred');
        $this->postJson($url, array_replace($body, ['call_kind'=>'auto']))->assertOk()->assertJsonPath('data.trunk','T1');
        $this->postJson($url, array_replace($body, ['extension'=>'830']))->assertOk()->assertJsonPath('data.trunk','T1')
            ->assertJsonPath('data.selection','fallback')->assertJsonPath('data.preferred_trunk','T2');
        $this->patchJson($this->base.'/campaigns/'.$campaign, ['expected_revision'=>1, 'options'=>array_replace($options,
            ['manual_trunk'=>$inventory['T1']['id']])])->assertOk();
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.trunk','T1')->assertJsonPath('data.campaign_revision',2);
        $this->postJson($url, array_replace($body, ['campaign_id'=>PHP_INT_MAX]))->assertNotFound();
    }
}
