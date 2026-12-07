<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class CallbackRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('callbacks.' . ($this->isMethod('GET') ? 'read' : 'manage')) ===
            true;
    }
    public function rules(): array
    {
        $id = ['required', 'integer', 'min:1'];
        return match ($this->route()->getActionMethod()) {
            'categories' => self::paginationRules(),
            'callbacks', 'outcomes' => self::paginationRules() + self::windowRules(),
            'requestCallback' => [
                'lead_id' => $id,
                'requested_at' => ['required', 'date', 'after:now'],
                'timezone' => ['required', 'timezone'],
            ],
            'newCategory' => [
                'name' => ['required', 'string', 'max:80'],
                'effect' => ['required', Rule::in(['none', 'opt_out'])],
            ],
            'record' => ['lead_id' => $id, 'call_id' => $id, 'category_id' => $id],
            default => [],
        };
    }
}
