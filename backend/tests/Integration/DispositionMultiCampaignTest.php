<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DispositionMultiCampaignTest extends WorkspaceTestCase
{
    public function test_one_disposition_can_serve_several_campaigns_and_only_their_agents_see_it(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $campaign = fn (string $code) => DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => $code, 'name' => $code, 'kind' => 'outreach', 'current_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
        [$fe, $closer, $other] = [$campaign('FE'), $campaign('CLOSER'), $campaign('OTHER')];
        $agent = User::create(['name' => 'Agent', 'email' => Str::lower(Str::random(8)).'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'campaign_id' => $closer, 'created_at' => now()]);
        $base = '/api/v1/organizations/'.$org->id;

        $this->asMember($admin);
        $body = fn (string $name, array $fields) => ['name' => $name, 'fields' => ['category' => 'Contact', 'position' => 1] + $fields];
        $id = $this->postJson($base.'/configuration/disposition-codes', $body('Sale made', ['code' => 'SALE', 'campaign_id' => $fe, 'campaign_ids' => [$closer]]))
            ->assertCreated()->assertJsonPath('data.fields.campaign_id', $fe)->assertJsonPath('data.fields.campaign_ids', [$closer])->json('data.id');
        $this->postJson($base.'/configuration/disposition-codes', $body('Only other', ['code' => 'OTHR', 'campaign_id' => $other]))->assertCreated();
        // With no main campaign the first extra becomes the main one, so the disposition never turns into a shared one by accident.
        $this->postJson($base.'/configuration/disposition-codes', $body('Extras only', ['code' => 'EXTR', 'campaign_ids' => [$closer, $other]]))
            ->assertCreated()->assertJsonPath('data.fields.campaign_id', $closer)->assertJsonPath('data.fields.campaign_ids', [$other]);
        $this->postJson($base.'/configuration/disposition-codes', $body('Bad', ['code' => 'BAD', 'campaign_ids' => [999999]]))->assertUnprocessable();

        $this->asMember($agent);
        $labels = array_column($this->getJson($base.'/softphone/dispositions')->assertOk()->json('data'), 'label');
        sort($labels);
        self::assertSame(['Extras only', 'Sale made'], $labels, 'the agent of the extra campaign sees both dispositions that list it, and not the one of another campaign');

        $this->asMember($admin);
        $this->patchJson($base.'/configuration/disposition-codes/'.$id, ['expected_version' => 1, 'name' => 'Sale made', 'fields' => ['code' => 'SALE', 'category' => 'Contact', 'position' => 1, 'campaign_id' => $fe]])
            ->assertOk()->assertJsonMissingPath('data.fields.campaign_ids');
        $this->asMember($agent);
        self::assertSame(['Extras only'], array_column($this->getJson($base.'/softphone/dispositions')->assertOk()->json('data'), 'label'));
    }

    public function test_a_whole_campaign_disposition_reaches_every_group_and_a_group_disposition_only_that_group(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $campaign = fn (string $code, ?int $parent = null) => DB::table('campaigns')->insertGetId(['organization_id' => $org->id, 'code' => $code, 'name' => $code, 'kind' => 'outreach',
            'parent_id' => $parent, 'current_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $fe = $campaign('FE');
        [$closer, $setter] = [$campaign('CLOSER', $fe), $campaign('SETTER', $fe)];
        $agent = function (int $assigned) use ($org): User {
            $user = User::create(['name' => 'Agent', 'email' => Str::lower(Str::random(8)).'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer']);
            DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'campaign_id' => $assigned, 'created_at' => now()]);

            return $user;
        };
        [$whole, $inCloser, $inSetter] = [$agent($fe), $agent($closer), $agent($setter)];
        $base = '/api/v1/organizations/'.$org->id;
        $this->asMember($admin);
        $body = fn (string $name, string $code, int $campaign) => ['name' => $name, 'fields' => ['category' => 'Contact', 'position' => 1, 'code' => $code, 'campaign_id' => $campaign]];
        $this->postJson($base.'/configuration/disposition-codes', $body('For all of FE', 'ALLFE', $fe))->assertCreated();
        $this->postJson($base.'/configuration/disposition-codes', $body('Closer only', 'CLOSE', $closer))->assertCreated();
        $labels = function (User $who) use ($base): array {
            $this->asMember($who);
            $found = array_column($this->getJson($base.'/softphone/dispositions')->assertOk()->json('data'), 'label');
            sort($found);

            return $found;
        };

        self::assertSame(['For all of FE'], $labels($whole), 'a member of the whole campaign does not get the statuses of one group');
        self::assertSame(['Closer only', 'For all of FE'], $labels($inCloser), 'the group gets its own and the whole campaign statuses');
        self::assertSame(['For all of FE'], $labels($inSetter), 'another group does not see the first group\'s status');
    }
}
