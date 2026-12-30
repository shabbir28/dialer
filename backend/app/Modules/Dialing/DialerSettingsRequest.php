<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Leads\UsStates;
use App\Modules\Leads\UsTimeZones;
use Illuminate\Validation\Rule;

final class DialerSettingsRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'dialer-settings.update' => [
                'dial_level' => ['required', 'integer:strict', 'between:'.CampaignDialerSettings::MIN_LEVEL.','.CampaignDialerSettings::MAX_LEVEL],
                'amd_enabled' => ['sometimes', 'boolean:strict'],
                'vicidial_rules' => ['sometimes', 'boolean:strict'],
                'calls_per_round' => ['sometimes', 'integer:strict', 'between:'.CampaignDialerSettings::MIN_PER_ROUND.','.CampaignDialerSettings::MAX_PER_ROUND],
                'dial_timeout' => ['required', 'integer:strict', 'between:'.CampaignDialerSettings::MIN_TIMEOUT.','.CampaignDialerSettings::MAX_TIMEOUT],
                'time_zones' => ['present', 'array', 'max:'.count(UsTimeZones::keys())],
                'time_zones.*' => ['string', 'distinct', Rule::in(UsTimeZones::keys())],
                'states' => ['present', 'array', 'max:'.count(UsStates::codes())],
                'states.*' => ['string', 'distinct', Rule::in(UsStates::codes())],
            ],
            default => [],
        };
    }
}
