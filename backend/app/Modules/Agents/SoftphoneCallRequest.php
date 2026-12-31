<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneCallRequest extends ApiRequest
{
    private const NUMBER = 'regex:/^(?:\+?[0-9*#]{1,24}|ext_[A-Za-z0-9_]{1,32})$/D';

    private const TIMESTAMP = 'regex:/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

    public function authorize(): bool
    {
        return $this->user()->hasPermission('softphone.read');
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return self::paginationRules() + self::windowRules();
        }
        $completed = $this->input('outcome') === 'completed';

        return [
            'client_ref' => ['required', 'uuid'],
            'direction' => ['required', 'in:inbound,outbound'],
            'number' => ['required', 'string', self::NUMBER],
            'outcome' => ['required', 'in:completed,missed,declined,cancelled,busy,no_answer'],
            'duration_seconds' => ['required', 'integer:strict', $completed ? 'between:0,86400' : 'in:0'],
            'started_at' => ['bail', 'required', 'string', self::TIMESTAMP, 'date'],
            'disposition' => ['present', 'nullable', 'in:information_provided,callback_requested,not_interested,wrong_number,voicemail_left'],
            'disposition_id' => ['sometimes', 'required', 'integer:strict', 'min:1', 'prohibits:disposition'],
            // A status set by the campaign (Dispo Call Max Status or Disable Dispo Status) when the agent did not choose one.
            'auto_status' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,6}$/D', 'prohibits:disposition_id'],
            'hangup_party' => ['sometimes', 'nullable', 'in:agent,customer'],
            'notes' => ['present', 'nullable', 'string', 'max:500'],
            // An extension or number, or the name of a transfer number or preset the agent picked ("D1"): the agent never sees its number.
            'transferred_to' => $completed ? ['present', 'nullable', 'string', 'regex:/^[^\x00-\x1F\x7F]{1,60}$/u'] : ['present', 'prohibited'],
        ];
    }
}
