<?php

declare(strict_types=1);

namespace App\Modules\TimeClock;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class TimeClockRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $time = ['required', 'string', 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D'];

        return match ($this->route()->getName()) {
            'shifts.index', 'time-clock.entries' => self::paginationRules(),
            'shifts.store' => $this->shiftRules($time, true),
            'shifts.update' => $this->shiftRules($time, false) + ['name' => ['sometimes', 'string', 'max:100', 'regex:/\S/']],
            default => [],
        };
    }

    private function shiftRules(array $time, bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'max:100', 'regex:/\S/'],
            'days' => [$presence, 'array', 'min:1', 'max:7'],
            'days.*' => ['integer:strict', 'between:1,7', 'distinct'],
            'starts' => [$presence === 'required' ? 'required' : 'sometimes', ...array_slice($time, 1)],
            'ends' => [$presence === 'required' ? 'required' : 'sometimes', ...array_slice($time, 1)],
            'zone' => [$presence, 'string', 'timezone'],
            'team_ids' => ['sometimes', 'array', 'max:50'],
            'team_ids.*' => ['integer:strict', 'min:1', 'distinct'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        $validator->after(function (Validator $validator): void {
            $data = $validator->getData();
            if (isset($data['starts'], $data['ends']) && $data['starts'] === $data['ends']) {
                $validator->errors()->add('ends', 'The shift must start and end at different times.');
            }
            $teams = $data['team_ids'] ?? [];
            if (is_array($teams) && $teams !== [] && ! $validator->errors()->has('team_ids.*')) {
                $found = DB::table('organization_teams')->where('organization_id', (int) $this->route('organization'))
                    ->whereIn('id', array_map('intval', $teams))->count();
                if ($found !== count(array_unique($teams))) {
                    $validator->errors()->add('team_ids', 'Choose groups that belong to this organization.');
                }
            }
        });
    }
}
