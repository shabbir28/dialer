<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\TransferConnect;

final class TransferConnectTest extends WorkspaceTestCase
{
    public function test_a_campaign_group_decides_ringing_or_direct_between_junior_and_senior_groups(): void
    {
        [$user, $organization] = $this->member('owner');
        $this->asMember($user);
        $base = '/api/v1/organizations/'.$organization->id.'/admin/campaign-groups';
        $this->postJson($base, ['code' => 'SALES', 'settings' => ['campaign_group_name' => 'Sales', 'campaigns' => '10,11', 'junior_groups' => '1', 'senior_groups' => '2',
            'transfer_connect' => 'DIRECT', 'campaign_modes' => '11=RINGING']])->assertCreated();
        $connect = app(TransferConnect::class);

        $this->assertSame('DIRECT', $connect->resolve($organization->id, 10, 1, 2));
        $this->assertSame('RINGING', $connect->resolve($organization->id, 11, 1, 2), 'the campaign override wins over the group default');
        $this->assertSame('RINGING', $connect->resolve($organization->id, 10, 2, 1), 'senior to junior is not covered by the rule');
        $this->assertSame('RINGING', $connect->resolve($organization->id, 10, null, 2));
        $this->assertSame('RINGING', $connect->resolve($organization->id, 99, 1, 2), 'a campaign outside every group keeps ringing');

        // An omitted field keeps its value; a field sent empty is cleared.
        $this->putJson($base.'/SALES', ['expected_revision' => 1, 'settings' => ['active' => 'N']])->assertOk()->assertJsonPath('data.settings.campaigns', '10,11');
        $this->putJson($base.'/SALES', ['expected_revision' => 2, 'settings' => ['campaign_modes' => '']])->assertOk()->assertJsonPath('data.settings.campaign_modes', '')->assertJsonPath('data.settings.campaigns', '10,11');
        $this->putJson($base.'/SALES', ['expected_revision' => 3, 'settings' => ['active' => 'Y']])->assertOk();
        $this->assertSame('DIRECT', $connect->resolve($organization->id, 11, 1, 2), 'with the override cleared the group default applies');
        $this->putJson($base.'/SALES', ['expected_revision' => 4, 'settings' => ['active' => 'N']])->assertOk();
        $this->assertSame('RINGING', $connect->resolve($organization->id, 10, 1, 2), 'an inactive group is ignored');
    }
}
