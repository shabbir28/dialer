<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignTransferTest extends WorkspaceTestCase
{
    public function test_a_campaign_gets_one_transfer_destination_and_a_destination_can_serve_several_sources(): void
    {
        [$super, $organization] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$organization->id;
        $id = [];
        foreach (['alpha', 'beta', 'gamma'] as $name) {
            $id[$name] = $this->postJson($base.'/campaigns', ['code' => 'T'.Str::upper(Str::random(5)), 'name' => $name, 'kind' => 'outreach'])->assertCreated()->json('data.id');
        }

        $this->getJson($base.'/campaign-transfers')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($base.'/campaign-transfers/'.$id['alpha'], ['target_campaign_id' => $id['beta']])->assertOk()
            ->assertJsonPath('data.source_campaign_id', $id['alpha'])->assertJsonPath('data.target_campaign_id', $id['beta']);
        // Changing the destination of the same source replaces it.
        $this->putJson($base.'/campaign-transfers/'.$id['alpha'], ['target_campaign_id' => $id['gamma']])->assertOk()->assertJsonPath('data.target_campaign_id', $id['gamma']);
        $this->getJson($base.'/campaign-transfers')->assertOk()->assertJsonCount(1, 'data');

        // gamma already receives alpha's transfers, and beta can send there too (Validators, say, serve several groups).
        $this->putJson($base.'/campaign-transfers/'.$id['beta'], ['target_campaign_id' => $id['gamma']])->assertOk()->assertJsonPath('data.target_campaign_id', $id['gamma']);
        self::assertSame(2, DB::table('campaign_transfer_routes')->where('organization_id', $organization->id)->where('target_campaign_id', $id['gamma'])->count());
        // Nothing can transfer to itself, nor to a campaign that does not exist.
        $this->putJson($base.'/campaign-transfers/'.$id['beta'], ['target_campaign_id' => $id['beta']])->assertUnprocessable();
        $this->putJson($base.'/campaign-transfers/'.$id['beta'], ['target_campaign_id' => 99999999])->assertUnprocessable();
        $this->putJson($base.'/campaign-transfers/'.$id['beta'], ['target_campaign_id' => 'x'])->assertUnprocessable();
        $this->putJson($base.'/campaign-transfers/'.$id['beta'], ['target_campaign_id' => $id['alpha']])->assertOk();

        $this->deleteJson($base.'/campaign-transfers/'.$id['alpha'])->assertOk()->assertJsonPath('data.target_campaign_id', null);
        $this->deleteJson($base.'/campaign-transfers/'.$id['alpha'])->assertNotFound();
        // A removed route can be set again.
        $this->putJson($base.'/campaign-transfers/'.$id['alpha'], ['target_campaign_id' => $id['gamma']])->assertOk();
        self::assertSame(2, DB::table('campaign_transfer_routes')->where('organization_id', $organization->id)->count());
    }

    public function test_an_agent_cannot_read_or_change_transfer_routes_and_another_organization_is_isolated(): void
    {
        [$super, $organization] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$organization->id;
        $a = $this->postJson($base.'/campaigns', ['code' => 'T'.Str::upper(Str::random(5)), 'name' => 'a', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $b = $this->postJson($base.'/campaigns', ['code' => 'T'.Str::upper(Str::random(5)), 'name' => 'b', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $agent = $this->postJson('/api/v1/identity/users', ['name' => 'Agent T', 'email' => 'xfer.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $organization->id])->assertCreated()->json('data.id');
        $this->putJson($base.'/campaign-assignments/'.$agent, ['campaign_ids' => [$a, $b]])->assertOk();

        $this->asMember(\App\Modules\Identity\User::findOrFail($agent));
        $this->putJson($base.'/campaign-transfers/'.$a, ['target_campaign_id' => $b])->assertForbidden();
        $this->deleteJson($base.'/campaign-transfers/'.$a)->assertForbidden();

        [$other, $otherOrganization] = $this->member();
        $this->asMember($other);
        $this->getJson('/api/v1/organizations/'.$otherOrganization->id.'/campaign-transfers')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson('/api/v1/organizations/'.$otherOrganization->id.'/campaign-transfers/'.$a, ['target_campaign_id' => $b])->assertUnprocessable();
    }
}
