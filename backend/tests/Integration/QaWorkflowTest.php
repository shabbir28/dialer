<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class QaWorkflowTest extends WorkspaceTestCase
{
    private function join(int $org, string $platformRole, string $orgRole): User
    {
        $user = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Synthetic '.$platformRole, 'password' => Str::random(36), 'platform_role' => $platformRole])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'role' => $orgRole]);

        return $user;
    }

    /** @return array{0: User, 1: User, 2: User, 3: User, 4: object, 5: string, 6: int, 7: int} */
    private function setup_(): array
    {
        [$approver, $org] = $this->member('owner', 'admin');
        $evaluator = $this->join($org->id, 'admin', 'owner');
        $agent = $this->join($org->id, 'agent', 'viewer');
        $call = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'mock-local', 'last_event_at' => now()]);
        $recording = DB::table('recording_metadata')->insertGetId(['organization_id' => $org->id, 'call_id' => $call, 'label' => 'Call', 'subject_ref' => 'sub_x', 'storage_ref' => 'ref', 'retain_until' => now()->addDay()]);
        $template = DB::table('qa_templates')->insertGetId(['organization_id' => $org->id, 'name' => 'Review', 'criteria' => json_encode(['clarity', 'accuracy']),
            'weights' => json_encode(['clarity' => 40, 'accuracy' => 60]), 'critical' => json_encode(['accuracy'])]);

        return [$approver, $evaluator, $agent, $approver, $org, '/api/v1/organizations/'.$org->id.'/', $recording, $template];
    }

    public function test_review_moves_through_every_state_with_separate_people(): void
    {
        [$approver, $evaluator, $agent, , $org, $base, $recording, $template] = $this->setup_();
        $this->asMember($approver);
        $code = $this->postJson($base.'qc-codes', ['code' => 'qcpass', 'name' => 'Passed', 'outcome' => 'pass'])->assertCreated()->assertJsonPath('data.code', 'QCPASS')->json('data.id');
        $this->postJson($base.'qc-codes', ['code' => 'QCPASS', 'name' => 'Duplicate', 'outcome' => 'pass'])->assertStatus(409);
        $review = $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id, 'agent_user_id' => $agent->id])
            ->assertCreated()->assertJsonPath('data.state', 'assigned')->json('data.id');
        $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id])->assertStatus(409); // one open review

        // Only the assigned evaluator can submit; incomplete scores are refused.
        $this->postJson($base.'qa-reviews/'.$review.'/submit', ['base_revision' => 0, 'scores' => ['clarity' => 5, 'accuracy' => 5]])->assertForbidden();
        $this->asMember($evaluator);
        $this->postJson($base.'qa-reviews/'.$review.'/submit', ['base_revision' => 0, 'scores' => ['clarity' => 5]])->assertUnprocessable();
        $this->postJson($base.'qa-reviews/'.$review.'/approve', ['qc_code_id' => $code])->assertStatus(409); // not submitted yet
        $this->postJson($base.'qa-reviews/'.$review.'/submit', ['base_revision' => 0, 'scores' => ['clarity' => 5, 'accuracy' => 0]])
            ->assertOk()->assertJsonPath('data.state', 'submitted')->assertJsonPath('data.score.critical_failed', true);
        $this->postJson($base.'qa-reviews/'.$review.'/note', ['note' => 'Internal: watch the opening.'])->assertCreated();
        $this->postJson($base.'qa-reviews/'.$review.'/note', ['note' => 'Shared: great tone.', 'shared' => true])->assertCreated();

        // Segregation: the evaluator cannot approve or return their own work.
        $this->postJson($base.'qa-reviews/'.$review.'/approve', ['qc_code_id' => $code])->assertStatus(409);
        $this->postJson($base.'qa-reviews/'.$review.'/return', ['note' => 'self'])->assertStatus(409);

        // The agent sees nothing until approval.
        $this->asMember($agent);
        $this->getJson($base.'qa-reviews/mine')->assertOk()->assertJsonPath('meta.total', 0);

        // Supervisor returns it, the evaluator revises and resubmits, then it is approved.
        $this->asMember($approver);
        $this->postJson($base.'qa-reviews/'.$review.'/return', ['note' => 'Re-check accuracy.'])->assertOk()->assertJsonPath('data.state', 'assigned');
        $this->asMember($evaluator);
        $this->postJson($base.'qa-reviews/'.$review.'/submit', ['base_revision' => 1, 'scores' => ['clarity' => 4, 'accuracy' => 4]])->assertOk()->assertJsonPath('data.state', 'submitted');
        $this->asMember($approver);
        $this->postJson($base.'qa-reviews/'.$review.'/approve', ['qc_code_id' => 999999])->assertUnprocessable();
        $this->postJson($base.'qa-reviews/'.$review.'/approve', ['qc_code_id' => $code, 'note' => 'Good.'])->assertOk()->assertJsonPath('data.state', 'approved')
            ->assertJsonPath('data.qc_code.code', 'QCPASS')->assertJsonPath('data.score.critical_failed', false);
        $this->deleteJson($base.'qc-codes/'.$code)->assertStatus(409); // still used by an open review

        // The agent now sees the result and only the shared note, and can dispute.
        $this->asMember($agent);
        $mine = $this->getJson($base.'qa-reviews/mine')->assertOk()->assertJsonPath('meta.total', 1);
        self::assertStringContainsString('Shared: great tone.', $mine->getContent());
        self::assertStringNotContainsString('Internal: watch the opening.', $mine->getContent());
        $this->postJson($base.'qa-reviews/'.$review.'/dispute', ['reason' => 'I asked for the account number twice.'])->assertOk()->assertJsonPath('data.state', 'disputed');
        $this->postJson($base.'qa-reviews/'.$review.'/acknowledge')->assertStatus(409);

        // The evaluator cannot resolve a dispute about their own score; the supervisor can.
        $this->asMember($evaluator);
        $this->postJson($base.'qa-reviews/'.$review.'/resolve', ['resolution' => 'upheld'])->assertStatus(409);
        $this->asMember($approver);
        $this->postJson($base.'qa-reviews/'.$review.'/resolve', ['resolution' => 'upheld', 'note' => 'Score stands.'])->assertOk()
            ->assertJsonPath('data.state', 'closed')->assertJsonPath('data.resolution', 'upheld');
        $detail = $this->getJson($base.'qa-reviews/'.$review)->assertOk();
        self::assertSame(['created', 'submit', 'coaching_note', 'coaching_note', 'return', 'submit', 'approve', 'dispute', 'resolve'], array_column($detail->json('data.events'), 'action'));
        foreach (['qa.review.created', 'qa.review.submit', 'qa.review.approve', 'qa.review.dispute', 'qa.review.resolve'] as $action) {
            $this->assertDatabaseHas('identity_audit_events', ['action' => $action]);
        }
        // A finished review does not block a new one for the same recording.
        $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id])->assertCreated();
    }

    public function test_agent_acknowledges_and_only_the_named_agent_can(): void
    {
        [$approver, $evaluator, $agent, , $org, $base, $recording, $template] = $this->setup_();
        $other = $this->join($org->id, 'agent', 'viewer');
        $code = DB::table('qc_codes')->insertGetId(['organization_id' => $org->id, 'code' => 'OK', 'name' => 'Ok', 'outcome' => 'pass', 'created_at' => now(), 'updated_at' => now()]);
        $this->asMember($approver);
        $review = $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id, 'agent_user_id' => $agent->id])->json('data.id');
        $this->asMember($evaluator);
        $this->postJson($base.'qa-reviews/'.$review.'/submit', ['base_revision' => 0, 'scores' => ['clarity' => 5, 'accuracy' => 5]])->assertOk();
        $this->asMember($approver);
        $this->postJson($base.'qa-reviews/'.$review.'/approve', ['qc_code_id' => $code])->assertOk();
        $this->asMember($other);
        $this->postJson($base.'qa-reviews/'.$review.'/acknowledge')->assertNotFound();
        $this->postJson($base.'qa-reviews/'.$review.'/dispute', ['reason' => 'not mine'])->assertNotFound();
        $this->asMember($agent);
        $this->postJson($base.'qa-reviews/'.$review.'/acknowledge')->assertOk()->assertJsonPath('data.state', 'acknowledged');
        $this->postJson($base.'qa-reviews/'.$review.'/dispute', ['reason' => 'too late'])->assertStatus(409);
    }

    public function test_reviews_and_codes_are_scoped_to_the_organization_and_validated(): void
    {
        [$approver, $evaluator, $agent, , $org, $base, $recording, $template] = $this->setup_();
        [$outsider, $foreign] = $this->member('owner', 'admin');
        $this->asMember($approver);
        $review = $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id])->assertCreated()->json('data.id');
        $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $outsider->id])->assertUnprocessable(); // not a member
        $this->postJson($base.'qa-reviews', ['recording_id' => 999999, 'template_id' => $template, 'assigned_to' => $evaluator->id])->assertUnprocessable();
        $this->postJson($base.'qa-reviews', ['recording_id' => $recording, 'template_id' => $template, 'assigned_to' => $evaluator->id, 'state' => 'approved'])->assertUnprocessable();
        $this->postJson($base.'qc-codes', ['code' => 'bad code', 'name' => 'x', 'outcome' => 'pass'])->assertUnprocessable();
        $this->postJson($base.'qc-codes', ['code' => 'X', 'name' => 'x', 'outcome' => 'maybe'])->assertUnprocessable();
        $this->getJson($base.'qa-reviews?state=bogus')->assertUnprocessable();

        $this->asMember($outsider);
        $this->getJson($base.'qa-reviews')->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$foreign->id.'/qa-reviews/'.$review)->assertNotFound();
        $this->postJson('/api/v1/organizations/'.$foreign->id.'/qa-reviews/'.$review.'/return', ['note' => 'x'])->assertNotFound();
    }
}
