<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class ComplianceRequest extends ApiRequest
{
    public const SUBJECT_PATTERN = '/\Asub_[a-z0-9][a-z0-9_-]{0,74}\z/';
    public const SCOPES = ['outbound', 'callback', 'recording'];

    public function authorize(): bool
    {
        $mode = in_array(
            $this->route()->getActionMethod(),
            ['consents', 'suppressions', 'eligibility', 'retention', 'removals'],
            true,
        )
            ? 'read'
            : 'manage';

        return $this->user()?->hasPermission('compliance.' . $mode) === true;
    }

    public function rules(): array
    {
        $subject = ['required', 'string', 'regex:' . self::SUBJECT_PATTERN];
        $scope = ['required', Rule::in(self::SCOPES)];

        return match ($this->route()->getActionMethod()) {
            'suppressions', 'removals' => self::paginationRules(),
            'consents', 'retention' => self::paginationRules() + self::windowRules(),
            'grant' => [
                'subject_ref' => $subject,
                'scope' => $scope,
                'source' => ['required', Rule::in(['request', 'import', 'lab'])],
                'evidence_ref' => ['required', 'string', 'regex:/\Aev_[a-z0-9][a-z0-9_-]{0,75}\z/'],
                'expires_at' => ['required', 'date', 'after:now'],
                'retention_review_at' => ['required', 'date', 'after:now'],
            ],
            'import','importBlacklist' => [
                'subjects' => ['required', 'array', 'list', 'min:1', 'max:250'],
                'subjects.*' => $subject,
                'reason' => [$this->route()->getActionMethod()==='importBlacklist'?'required':'sometimes','string','max:160'],
                'source' => 'sometimes|in:operator,import',
            ],
            'remove' => [
                'entries' => 'required|array|list|min:1|max:250',
                'entries.*' => 'required|array:id,subject,recorded_at',
                'entries.*.id' => 'required|integer:strict|min:1|distinct',
                'entries.*.subject' => $subject,
                'entries.*.recorded_at' => 'required|string|max:48',
                'reason' => 'required|string|max:160',
            ],
            'eligibility' => ['subject_ref' => $subject, 'scope' => $scope],
            'revoke' => [],
        };
    }
}
