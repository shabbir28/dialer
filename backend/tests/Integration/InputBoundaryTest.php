<?php

declare(strict_types=1);

namespace Tests\Integration;

final class InputBoundaryTest extends WorkspaceTestCase
{
    public function test_pagination_bounds_apply_to_collection_queries_and_report_bodies(): void
    {
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $this->getJson('/api/v1/organizations?page=1000000&per_page=1')->assertOk()
            ->assertJsonPath('meta.page', 1000000);
        $this->getJson('/api/v1/organizations?page=1000001')->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $this->postJson('/api/v1/organizations/'.$organization->id.'/reports/daily', [
            'from' => '2026-12-01', 'to' => '2026-12-02', 'timezone' => 'UTC', 'page' => 1000001,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_writes_reject_both_query_fields_and_duplicate_body_query_fields(): void
    {
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $path = '/api/v1/organizations/'.$organization->id;
        $this->patchJson($path.'?name=Query')->assertUnprocessable();
        $this->patchJson($path.'?name=Query', ['name' => 'Body'])->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
        self::assertSame($organization->name, $organization->fresh()->name);
        $this->patchJson($path, ['name' => 'Body'])->assertOk()->assertJsonPath('data.name', 'Body');
    }

    public function test_database_identifiers_are_validated_before_dispatch(): void
    {
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $path = '/api/v1/organizations/';
        $this->getJson($path.'00'.$organization->id)->assertOk()->assertJsonPath('data.id', $organization->id);
        foreach (['0', '9223372036854775807', '9223372036854775808', str_repeat('9', 48)] as $id) {
            $this->getJson($path.$id)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        }
        $this->getJson($path.$organization->id.'/branches/9223372036854775808')->assertNotFound();
    }
}
