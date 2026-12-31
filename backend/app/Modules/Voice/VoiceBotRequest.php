<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class VoiceBotRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->route()->getName() === 'bots.handover') {
            $number = $this->input('number');
            if (is_string($number)) {
                $this->merge(['number' => preg_replace('/[\s().-]/', '', $number)]);
            }

            return;
        }
        $did = $this->input('did');
        if (is_string($did)) {
            $this->merge(['did' => preg_replace('/\D/', '', $did) ?: null]);
        }
    }

    public function rules(): array
    {
        if ($this->route()->getName() === 'bots.handover') {
            return ['number' => ['required', 'string', 'regex:/^\+?[0-9]{7,15}$/D']];
        }
        if ($this->route()->getName() === 'bots.assign') {
            return ['bot_id' => ['present', 'nullable', 'integer:strict', 'min:1']];
        }
        if ($this->route()->getName() === 'bots.index') {
            // The period of the bots' results: today (the default), the last 7 or the last 30 days.
            return ['period' => ['sometimes', 'string', Rule::in(VoiceBotResults::PERIODS)]];
        }
        $write = in_array($this->route()->getName(), ['bots.store', 'bots.update'], true);
        if (! $write) {
            return [];
        }

        return [
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,58}[A-Za-z0-9]$|^[A-Za-z0-9]$/D'],
            'ip' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! VoiceBots::validAddress((string) $value)) {
                    $fail('The IP address must be an IPv4 or IPv6 address, or a range such as 203.0.113.0/24.');
                }
            }],
            'did' => ['present', 'nullable', 'string', 'regex:/^[0-9]{3,15}$/D'],
            'campaign_id' => ['present', 'nullable', 'integer:strict', 'min:1'],
            'active' => ['required', 'boolean:strict'],
            'mode' => ['sometimes', 'string', Rule::in(VoiceBots::MODES)],
        ];
    }
}
