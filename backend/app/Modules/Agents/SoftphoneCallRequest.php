<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneCallRequest extends ApiRequest
{
    private const NUMBER = 'regex:/^(?:\+?[0-9*#]{1,24}|ext_[A-Za-z0-9_]{1,32})$/D';

    public function authorize(): bool
    {
        return $this->user()->hasPermission('agents.read');
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return self::paginationRules();
        }
        $completed = $this->input('outcome') === 'completed';

        return [
            'client_ref' => ['required', 'uuid'],
            'direction' => ['required', 'in:inbound,outbound'],
            'number' => ['required', 'string', self::NUMBER],
            'outcome' => ['required', 'in:completed,missed,declined,cancelled,busy,no_answer'],
            'duration_seconds' => ['required', 'integer', $completed ? 'between:0,86400' : 'in:0'],
            'started_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'disposition' => ['present', 'nullable', 'in:information_provided,callback_requested,not_interested,wrong_number,voicemail_left'],
            'notes' => ['present', 'nullable', 'string', 'max:500'],
            'transferred_to' => $completed ? ['present', 'nullable', 'string', self::NUMBER] : ['present', 'prohibited'],
        ];
    }
}
