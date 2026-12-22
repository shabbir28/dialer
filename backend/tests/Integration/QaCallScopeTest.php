<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use App\Modules\Identity\TeamRoles;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class QaCallScopeTest extends WorkspaceTestCase
{
    private function agent(int $org, string $name): int
    {
        return (int) $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');
    }

    private function dialed(int $org, int $user, string $number): void
    {
        DB::table('softphone_calls')->insert(['organization_id' => $org, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => 'out',
            'number' => $number, 'outcome' => 'answered', 'duration_seconds' => 30, 'started_at' => now(), 'created_at' => now()]);
    }

    private function numbers(int $org): array
    {
        return collect($this->getJson('/api/v1/organizations/'.$org.'/call-history?per_page=100')->assertOk()->json('data'))->pluck('number')->sort()->values()->all();
    }

    public function test_qa_sees_the_calls_of_the_whole_campaign_or_only_of_the_user_groups_given(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $fe = $this->postJson($base.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $med = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $closer = $this->postJson($base.'/campaigns', ['code' => 'JR', 'name' => 'Jr Closer', 'kind' => 'outreach', 'parent_id' => $fe])->assertCreated()->json('data.id');
        $valid = $this->postJson($base.'/campaigns', ['code' => 'VAL', 'name' => 'Validators', 'kind' => 'outreach', 'parent_id' => $fe])->assertCreated()->json('data.id');
        $inCloser = $this->agent($org->id, 'Closer');
        $inValid = $this->agent($org->id, 'Valid');
        $inMed = $this->agent($org->id, 'Med');
        foreach ([[$inCloser, $closer], [$inValid, $valid], [$inMed, $med]] as [$user, $campaign]) {
            $this->putJson($base.'/campaign-assignments/'.$user, ['campaign_ids' => [$campaign]])->assertOk();
        }
        $this->dialed($org->id, $inCloser, '15550000001');
        $this->dialed($org->id, $inValid, '15550000002');
        $this->dialed($org->id, $inMed, '15550000003');

        $role = PlatformRole::create(['name' => 'QA', 'name_key' => Str::random(12)]);
        $role->permissions = TeamRoles::PERMISSIONS['QA'];
        $role->save();
        $qa = User::create(['email' => 'qa-'.Str::random(6).'@goconnectivo.com', 'name' => 'QA', 'password' => Str::random(30), 'platform_role' => 'custom', 'platform_role_id' => $role->getKey()])->refresh();
        $org->members()->attach($qa->id, ['role' => 'viewer']);

        // The whole FE campaign: both user groups, not Medicare.
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $qa->id, 'campaign_id' => $fe, 'created_at' => now()]);
        $this->asMember($qa);
        self::assertSame(['15550000001', '15550000002'], $this->numbers($org->id));

        // Only the Jr Closer group: that group's calls and nothing else.
        DB::table('campaign_assignments')->where('user_id', $qa->id)->delete();
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $qa->id, 'campaign_id' => $closer, 'created_at' => now()]);
        self::assertSame(['15550000001'], $this->numbers($org->id));
        // The dashboard overview counts only the agents of that group and shows no workspace-wide call figures.
        $overview = $this->getJson($base.'/overview')->assertOk()->json('data');
        self::assertSame(1, $overview['metrics']['agents']);
        self::assertNull($overview['metrics']['calls']);
        self::assertNull($overview['recent_calls']);

        // No assignment, no calls.
        DB::table('campaign_assignments')->where('user_id', $qa->id)->delete();
        self::assertSame([], $this->numbers($org->id));
    }

    public function test_an_agent_reports_to_a_team_lead_chosen_on_creation_or_on_manage_agents(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $lead = (int) $this->postJson('/api/v1/identity/users', ['name' => 'Lead One', 'email' => 'lead.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $made = $this->postJson('/api/v1/identity/users', ['name' => 'Reports', 'email' => 'rep.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id, 'team_lead_id' => $lead])->assertCreated()->json('data.id');
        $row = collect($this->getJson($base.'/agents')->assertOk()->json('data'))->firstWhere('user_id', $made);
        self::assertSame([$lead, 'Lead One'], [$row['team_lead_id'], $row['team_lead']]);

        // Change it on the Manage Agents table, clear it, and refuse somebody who is not a Team Lead.
        $other = (int) $this->postJson('/api/v1/identity/users', ['name' => 'Lead Two', 'email' => 'lead2.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Lead-12345678', 'role' => 'team_lead', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $this->patchJson($base.'/agents/'.$row['id'], ['team_lead_id' => $other])->assertOk()->assertJsonPath('data.team_lead_id', $other);
        $this->patchJson($base.'/agents/'.$row['id'], ['team_lead_id' => $made])->assertUnprocessable();
        $this->patchJson($base.'/agents/'.$row['id'], ['team_lead_id' => null])->assertOk()->assertJsonPath('data.team_lead_id', null);
        $this->patchJson($base.'/agents/'.$row['id'], ['name' => 'Reports Renamed'])->assertOk();
        $this->postJson('/api/v1/identity/users', ['name' => 'Bad', 'email' => 'bad.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org->id, 'team_lead_id' => $made])->assertUnprocessable();
    }
}
