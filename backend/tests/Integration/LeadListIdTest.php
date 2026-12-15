<?php

declare(strict_types=1);

namespace Tests\Integration;

final class LeadListIdTest extends WorkspaceTestCase
{
    public function test_lists_get_vicidial_style_ids_from_1001_and_an_id_can_be_chosen(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $url = '/api/v1/organizations/'.$org->id.'/lead-lists';

        $first = $this->postJson($url, ['name' => 'First'])->assertCreated()->json('data.id');
        $this->assertGreaterThanOrEqual(1001, $first);
        $this->postJson($url, ['name' => 'Second'])->assertCreated()->assertJsonPath('data.id', $first + 1);
        $this->postJson($url, ['name' => 'Chosen', 'list_id' => $first + 50])->assertCreated()->assertJsonPath('data.id', $first + 50);
        $this->postJson($url, ['name' => 'After'])->assertCreated()->assertJsonPath('data.id', $first + 51);

        $this->postJson($url, ['name' => 'Taken', 'list_id' => $first])->assertUnprocessable();
        $this->postJson($url, ['name' => 'Low', 'list_id' => 999])->assertUnprocessable();
        $this->postJson($url, ['name' => 'Text', 'list_id' => 'abc'])->assertUnprocessable();
    }
}
