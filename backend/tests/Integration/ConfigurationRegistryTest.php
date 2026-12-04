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
