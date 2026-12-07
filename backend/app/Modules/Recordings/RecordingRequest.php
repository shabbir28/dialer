<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Compliance\ComplianceRequest;
use App\Modules\Foundation\Http\ApiRequest;

final class RecordingRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $method = $this->route()->getActionMethod();
        $user = $this->user();
        if (in_array($method, ['grant', 'play', 'templates', 'assess', 'evaluations'], true)) {
            return $user?->hasPermission('recordings.read') && in_array($user->platform_role, ['admin', 'auditor'], true);
        }
        return $user?->hasPermission('recordings.' . ($this->isMethod('GET') ? 'read' : 'manage')) === true;
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index', 'templates' => self::paginationRules(),
            'evaluations' => self::paginationRules() + self::windowRules(),
            'store' => [
                'call_id' => ['required', 'integer', 'min:1'],
                'subject_ref' => ['required', 'regex:' . ComplianceRequest::SUBJECT_PATTERN],
                'label' => ['required', 'string', 'max:100'],
                'retain_until' => ['required', 'date', 'after:now'],
            ],
            'play' => ['grant' => ['required', 'uuid']],
            'newTemplate' => [
                'name' => ['required', 'string', 'max:80'],
                'criteria' => ['required', 'array', 'list', 'min:1', 'max:12'],
                'criteria.*' => ['required', 'regex:/\A[a-z][a-z0-9_]{0,30}\z/', 'distinct'],
            ],
            'assess' => [
                'template_id' => ['required', 'integer', 'min:1'],
                'base_revision' => ['required', 'integer', 'min:0'],
                'scores' => ['required', 'array', 'min:1', 'max:12'],
                'scores.*' => ['required', 'integer', 'between:0,5'],
            ],
            default => [],
        };
    }
}
