<?php

declare(strict_types=1);

namespace App\Modules\QualityControl;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class QualityControlRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $note = ['sometimes', 'nullable', 'string', 'max:1000', 'regex:/\S/'];

        return match ($this->route()->getName()) {
            'qc-codes.index' => self::paginationRules(),
            'qc-codes.store' => [
                'code' => ['required', 'string', 'max:24', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                'name' => ['required', 'string', 'max:100', 'regex:/\S/'],
                'outcome' => ['required', Rule::in(['pass', 'fail', 'review'])],
            ],
            'qc-codes.update' => [
                'code' => ['sometimes', 'string', 'max:24', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                'name' => ['sometimes', 'string', 'max:100', 'regex:/\S/'],
                'outcome' => ['sometimes', Rule::in(['pass', 'fail', 'review'])],
            ],
            'qa-reviews.index' => self::paginationRules() + [
                'state' => ['sometimes', Rule::in(QaReviewStates::ALL)],
                'mine' => ['sometimes', Rule::in(['1', '0'])],
            ],
            'qa-reviews.mine' => self::paginationRules(),
            'qa-reviews.store' => [
                'recording_id' => ['required', 'integer:strict', 'min:1'],
                'template_id' => ['required', 'integer:strict', 'min:1'],
                'assigned_to' => ['required', 'integer:strict', 'min:1'],
                'agent_user_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            ],
            'qa-reviews.submit' => [
                'base_revision' => ['required', 'integer:strict', 'min:0'],
                'scores' => ['required', 'array', 'min:1', 'max:12'],
                'scores.*' => ['required', 'integer:strict', 'between:0,5'],
            ],
            'qa-reviews.return' => ['note' => ['required', 'string', 'max:1000', 'regex:/\S/']],
            'qa-reviews.approve' => ['qc_code_id' => ['required', 'integer:strict', 'min:1'], 'note' => $note],
            'qa-reviews.note' => ['note' => ['required', 'string', 'max:1000', 'regex:/\S/'], 'shared' => ['sometimes', 'boolean:strict']],
            'qa-reviews.dispute' => ['reason' => ['required', 'string', 'max:1000', 'regex:/\S/']],
            'qa-reviews.resolve' => ['resolution' => ['required', Rule::in(['upheld', 'overturned'])], 'note' => $note],
            default => [],
        };
    }
}
