<?php

declare(strict_types=1);

namespace Tests\Integration;

final class SettingsWorkflowTest extends WorkspaceTestCase
{
    public function test_lead_filters_count_all_conditions_and_reject_foreign_resources(): void
    {
        [$owner, $organization] = $this->member();
        [$otherOwner, $other] = $this->member();
        $this->asMember($otherOwner);
        $foreignBase = '/api/v1/organizations/'.$other->id;
        $foreignList = $this->postJson($foreignBase.'/lead-lists', ['name' => 'Other list'])->assertCreated()->json('data.id');
        $foreignCampaign = $this->postJson($foreignBase.'/campaigns', [
            'name' => 'Other campaign', 'code' => 'OTHER', 'kind' => 'service',
        ])->assertCreated()->json('data.id');
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $campaign = $this->postJson($base.'/campaigns', [
            'name' => 'Service', 'code' => 'SERVICE', 'kind' => 'service',
        ])->assertCreated()->json('data.id');
        $list = $this->postJson($base.'/lead-lists', [
            'name' => 'Synthetic leads', 'fields' => ['first_name', 'city'],
        ])->assertCreated()->json('data.id');
        foreach ([
            ['first_name' => 'Morgan', 'city' => 'Testville'],
            ['first_name' => 'Taylor', 'city' => 'Testville'],
            ['first_name' => 'Morgan', 'city' => 'Grove'],
            ['first_name' => 'Morgan'],
        ] as $index => $attributes) {
            $this->postJson($base.'/lead-lists/'.$list.'/records', [
                'subject_ref' => 'sub_filter_'.$index, 'provenance' => 'lab', 'attributes' => $attributes,
            ])->assertCreated();
        }
        $rules = [
            ['field' => 'first_name', 'operator' => 'is any of', 'values' => ['MORGAN', 'Alex']],
            ['field' => 'city', 'operator' => 'contains none of', 'values' => ['Grove']],
        ];
        $preview = $base.'/lead-filters/preview';
        $this->postJson($preview, ['list_id' => $list, 'rules' => $rules])->assertOk()->assertJsonPath('data.matched', 1);
        $this->postJson($preview, ['list_id' => $foreignList, 'rules' => $rules])->assertNotFound();
        $invalid = [['field' => 'city', 'operator' => 'is exactly', 'values' => ['one', 'two']]];
        $this->postJson($preview, ['list_id' => $list, 'rules' => $invalid])->assertUnprocessable();
        $catalog = $base.'/configuration/lead-filters';
        $body = ['name' => 'Callback review', 'fields' => ['rules' => $rules, 'campaign_ids' => [$campaign]]];
        $id = $this->postJson($catalog, $body)->assertCreated()->assertJsonPath('data.fields.rules', $rules)->json('data.id');
        $body['fields']['campaign_ids'] = [$foreignCampaign];
        $this->patchJson($catalog.'/'.$id, $body + ['expected_version' => 1])->assertUnprocessable();
        $this->asMember($otherOwner);
        $this->postJson($preview, ['list_id' => $list, 'rules' => $rules])->assertNotFound();
    }

    public function test_schedules_validate_rule_shapes_and_restore_legacy_hours(): void
    {
        [$owner, $organization] = $this->member();
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$organization->id.'/configuration/time-conditions';
        $legacy = ['zone' => 'UTC', 'days' => 'Weekdays', 'opens' => '09:00', 'closes' => '17:00'];
        $id = $this->postJson($url, ['name' => 'Business hours', 'fields' => $legacy])->assertCreated()->json('data.id');
        $new = ['name' => 'Revised hours', 'expected_version' => 1, 'fields' => [
            'zone' => 'Asia/Karachi', 'open_type' => 'Extension', 'open_destination' => '110', 'closed_type' => 'None',
            'schedule' => [
                ['kind' => 'Weekly', 'days' => [1, 2], 'opens' => '22:00', 'closes' => '04:00'],
                ['kind' => 'Holiday', 'date' => '2026-12-25'],
            ],
        ]];
        $this->patchJson($url.'/'.$id, $new)->assertOk()->assertJsonPath('data.fields.schedule.1.kind', 'Holiday');
        $new['expected_version'] = 2;
        $new['fields']['schedule'][1]['date'] = '2026-02-31';
        $this->patchJson($url.'/'.$id, $new)->assertUnprocessable();
        $new['fields']['schedule'][1] = ['kind' => 'Weekly', 'opens' => '09:00', 'closes' => '17:00'];
        $this->patchJson($url.'/'.$id, $new)->assertUnprocessable();
    }

    public function test_upload_and_metadata_are_atomic_and_soundboard_group_order_is_persisted(): void
    {
        [$owner, $organization] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $library = $base.'/configuration/audio-library';
        $body = ['name' => 'Hold sample', 'fields' => ['purpose' => 'Music on Hold']];
        $this->postJson($library, $body + ['audio' => base64_encode('bad')])->assertUnprocessable();
        $this->getJson($library)->assertOk()->assertJsonPath('meta.total', 0);
        $samples = str_repeat(chr(128), 80);
        $pcm = 'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', strlen($samples)).$samples;
        $audio = base64_encode('RIFF'.pack('V', strlen($pcm)).$pcm);
        $clip = $this->postJson($library, $body + ['audio' => $audio])->assertCreated()->json('data.id');
        $this->getJson($base.'/audio-library/'.$clip.'/clip')->assertOk()->assertJsonPath('data.audio', $audio);
        $board = $this->postJson($base.'/configuration/soundboards', [
            'name' => 'Board', 'fields' => ['columns' => 4, 'description' => 'Rehearsal', 'layout' => 'Auto'],
        ])->assertCreated()->json('data.id');
        $slots = $base.'/soundboards/'.$board.'/slots';
        $groups = [['name' => 'Greetings', 'clip_ids' => [$clip]], ['name' => 'Wrap-up', 'clip_ids' => []]];
        $this->putJson($slots, ['expected_version' => 1, 'clip_ids' => [], 'groups' => $groups])->assertUnprocessable();
        $this->putJson($slots, ['expected_version' => 1, 'clip_ids' => [$clip], 'groups' => $groups])->assertOk();
        $this->getJson($slots)->assertOk()->assertJsonPath('data.groups', $groups);
    }
}
