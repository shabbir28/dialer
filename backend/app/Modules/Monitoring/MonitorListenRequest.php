<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use Illuminate\Foundation\Http\FormRequest;

final class MonitorListenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['agent_id' => ['required', 'integer', 'min:1']];
    }
}
