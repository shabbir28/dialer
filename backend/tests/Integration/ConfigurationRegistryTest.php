<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ConfigurationRegistryTest extends TestCase
{
    use DatabaseTransactions;

    public static function registries(): array
    {
        return [
            ['campaigns','campaigns','service','service-desk','paused','active'],
            ['carrier-assets','carrier_assets','carrier','lab-trunk','online','offline'],
        ];
    }

    public function test_sub_campaigns_belong_to_one_live_top_level_campaign_in_the_same_organization(): void
    {
        $org = Organization::create(['name'=>(string) Str::uuid()]);
        $other = Organization::create(['name'=>(string) Str::uuid()]);
        $writer = $this->actor();
        $org->members()->attach($writer, ['role'=>'owner']);
        $other->members()->attach($writer, ['role'=>'owner']);
        $this->signIn($writer);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $parent = $this->postJson($base, ['code'=>'PARENT', 'name'=>'Parent campaign', 'kind'=>'outreach'])
            ->assertCreated()->assertJsonPath('data.parent_id', null)->json('data.id');
        $child = $this->postJson($base, ['code'=>'PARENT-A', 'name'=>'Sub-campaign', 'kind'=>'outreach', 'parent_id'=>$parent])
            ->assertCreated()->assertJsonPath('data.parent_id', $parent)->json('data.id');
        $this->getJson($base)->assertOk()->assertJsonPath('data.1.id', $child)->assertJsonPath('data.1.parent_id', $parent);
        // One level only, same organization only, live parents only, and an integer reference.
        $this->postJson($base, ['code'=>'NESTED', 'name'=>'Nested', 'kind'=>'outreach', 'parent_id'=>$child])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id', 'error.details');
        $foreign = $this->postJson('/api/v1/organizations/'.$other->id.'/campaigns', ['code'=>'FOREIGN', 'name'=>'Foreign', 'kind'=>'service'])->json('data.id');
        $this->postJson($base, ['code'=>'CROSS', 'name'=>'Cross', 'kind'=>'outreach', 'parent_id'=>$foreign])->assertUnprocessable();
        $this->postJson($base, ['code'=>'TEXT', 'name'=>'Text', 'kind'=>'outreach', 'parent_id'=>(string) $parent])->assertUnprocessable();
        $this->deleteJson($base.'/'.$parent)->assertOk();
        $this->postJson($base, ['code'=>'LATE', 'name'=>'Late', 'kind'=>'outreach', 'parent_id'=>$parent])->assertUnprocessable();
        $this->assertDatabaseHas('campaigns', ['id'=>$child, 'parent_id'=>$parent]);
        $this->assertDatabaseMissing('campaigns', ['organization_id'=>$org->id, 'code'=>'NESTED']);
        // Other registries are unaffected by the campaign-only field.
        $this->postJson('/api/v1/organizations/'.$org->id.'/carrier-assets', ['code'=>'TRUNK', 'name'=>'Trunk', 'kind'=>'carrier'])
            ->assertCreated()->assertJsonMissingPath('data.parent_id');
    }

    #[DataProvider('registries')]
    public function test_registry_and_local_review(string $path, string $table, string $kind, string $key, string $desired, string $observation): void
    {
        $org = Organization::create(['name'=>(string) Str::uuid()]);
        $other = Organization::create(['name'=>(string) Str::uuid()]);
        $writer = $this->actor();
        $reviewer = $this->actor();
        $viewer = $this->actor();
        foreach ([$writer, $reviewer] as $actor) {
            $org->members()->attach($actor, ['role'=>'owner']);
        }
        $org->members()->attach($viewer, ['role'=>'viewer']);
        $this->signIn($writer);
        $base = '/api/v1/organizations/'.$org->id.'/'.$path;
        $body = ['code'=>'LAB-01', 'name'=>'Inventory fixture', 'kind'=>$kind, 'provider_key'=>$key];
        $id = $this->postJson($base, $body)->assertCreated()->json('data.id');
        $url = $base.'/'.$id;
        $this->postJson($base, $body)->assertConflict();
        $this->getJson('/api/v1/organizations/'.$other->id.'/'.$path)->assertNotFound();
        $this->getJson($base.'?per_page=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson($url, ['name'=>'Updated local registry'])->assertOk()->assertJsonPath('data.name','Updated local registry');
        $other->members()->attach($writer, ['role'=>'owner']);
        $this->patchJson('/api/v1/organizations/'.$other->id.'/'.$path.'/'.$id, ['name'=>'Wrong organization'])->assertNotFound();
        $this->assertDatabaseHas($table, ['id'=>$id, 'organization_id'=>$org->id, 'name'=>'Updated local registry']);
        if ($table === 'carrier_assets') {
            DB::table($table)->where('id', $id)->update(['secret_reference'=>'synthetic-vault-locator']);
            $this->getJson($base)->assertOk()->assertJsonMissingPath('data.0.secret_reference')->assertDontSee('synthetic-vault-locator');
            $this->patchJson($url, ['provider_key'=>null])->assertOk();
            $this->getJson($url.'/comparison')->assertOk()->assertJsonPath('data.observed_state','unknown')->assertJsonPath('data.observed_at',null);
            $this->patchJson($url, ['provider_key'=>$key])->assertOk();
        }
        $this->getJson($url.'/comparison')->assertOk()->assertJsonPath('data.observed_state',$observation)->assertJsonPath('data.native_status','unverified');
        $draft = ['desired_state'=>$desired,'rollback_plan'=>'Restore the previous reviewed configuration'];
        $this->postJson($url.'/versions', ['desired_state'=>'invalid','rollback_plan'=>'invalid'])->assertUnprocessable();
        $this->postJson($url.'/versions', $draft)->assertCreated()->assertJsonPath('data.review_state','draft')->assertJsonPath('data.version',1);
        $this->postJson($url.'/versions', $draft)->assertCreated()->assertJsonPath('data.version',2);
        $this->postJson($url.'/versions/1/publish')->assertConflict();
        $this->postJson($url.'/versions/1/approve')->assertForbidden();
        $this->signIn($viewer);
        $this->deleteJson($url)->assertForbidden();
        $this->postJson($url.'/versions/1/approve')->assertForbidden();
        if ($table === 'campaigns') {
            // Admins see only assigned campaigns; the creator was assigned automatically, the reviewer is assigned here.
            DB::table('campaign_assignments')->insert(['organization_id'=>$org->id, 'user_id'=>$reviewer->id, 'campaign_id'=>$id, 'created_at'=>now()]);
        }
        $this->signIn($reviewer);
        $this->postJson($url.'/versions/1/approve')->assertOk()->assertJsonPath('data.reviewer_id',$reviewer->id);
        $this->postJson($url.'/versions/1/publish')->assertOk()->assertJsonPath('data.review_state','published');
        $this->postJson($url.'/versions/2/approve')->assertConflict();
        $this->getJson($url.'/versions')->assertOk()->assertJsonPath('meta.total',2);
        $this->getJson($url.'/comparison')->assertOk()->assertJsonPath('data.desired_state',$desired)->assertJsonPath('data.comparison','different');
        $this->deleteJson($url)->assertOk();
        $this->postJson($url.'/versions', $draft)->assertConflict();
    }

    private function actor(): User
    {
        return User::create(['name'=>'Synthetic reviewer', 'email'=>Str::uuid().'@workspace.test', 'platform_role'=>'operator', 'password'=>Str::random(40)])->refresh();
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')->withSession(['identity.version'=>$user->session_version, 'identity.expires_at'=>now()->addHour()->timestamp]);
    }
}
