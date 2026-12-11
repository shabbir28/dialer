<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The single place that turns a set of scores into a new evaluation revision. */
final class QaEvaluationWriter
{
    /** @param array<string, int|string> $scores Call inside a transaction. */
    public function write(int $organization, int $recording, object $template, int $reviewer, array $scores, int $baseRevision): int
    {
        $keys = json_decode($template->criteria, true, flags: JSON_THROW_ON_ERROR);
        if (array_diff($keys, array_keys($scores)) || array_diff(array_keys($scores), $keys)) {
            throw ValidationException::withMessages(['scores' => ['Score every criterion in the selected template.']]);
        }
        $key = ['organization_id' => $organization, 'recording_id' => $recording, 'template_id' => $template->id, 'reviewer_id' => $reviewer];
        $current = (int) DB::table('qa_evaluations')->where($key)->max('revision');
        abort_if($current !== $baseRevision, 409);

        return DB::table('qa_evaluations')->insertGetId($key + [
            'scores' => json_encode(array_map('intval', $scores), JSON_THROW_ON_ERROR),
            'revision' => $current + 1,
            'created_at' => now(),
        ]);
    }
}
