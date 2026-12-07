<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

final class ConfigurationRequest extends ApiRequest
{
    private const SETTINGS_KINDS = [
        'dial-patterns', 'audio-library', 'soundboards', 'time-conditions', 'agent-scripts',
        'pause-codes', 'custom-fields', 'lead-filters', 'global-defaults',
    ];

    private function definition(): array
    {
        $catalog = File::json(resource_path('configuration-catalog.json'));
        return $catalog[$this->route('kind')] ?? abort(404);
    }

    public function authorize(): bool
    {
        $domain = $this->definition()['domain'];
        $operation = $this->isMethodSafe() ? 'read' : 'manage';
        $permission = $domain.'.'.$operation;
        $user = $this->user();
        return $user->hasPermission($permission) && (!$user->currentAccessToken() || $user->tokenCan($permission))
            && (!in_array($this->route('kind'), self::SETTINGS_KINDS, true) || $user->hasPermission('settings.'.$operation));
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return self::paginationRules();
        }
        $version = ['expected_version' => 'required|integer|min:1'];
        if ($this->isMethod('delete')) {
            return $version;
        }
        $fields = $this->definition()['fields'];
        $rules = ['name' => 'required|string|max:100'] + self::fieldRules($fields, 'fields');
        if ($this->route('kind') === 'conferences') {
            $rules['fields'] = str_replace('required|', 'present|', $rules['fields']);
            $rules += [
                'access' => ['sometimes', 'array:guest_pin,host_pin,clear_guest_pin,clear_host_pin'],
                'access.guest_pin' => ['sometimes', 'string', 'regex:/^[0-9]{4,12}$/D'],
                'access.host_pin' => ['sometimes', 'string', 'regex:/^[0-9]{4,12}$/D'],
                'access.clear_guest_pin' => ['sometimes', 'boolean:strict'],
                'access.clear_host_pin' => ['sometimes', 'boolean:strict'],
            ];
        }
        if ($this->isMethod('post') && $this->route('kind') === 'audio-library') {
            $rules['audio'] = ['sometimes', 'required', 'string', 'max:349528'];
        }
        return $this->isMethod('patch') ? $rules + $version : $rules;
    }

    public static function fieldRules(array $fields, string $key): array
    {
        $rules = [$key => 'required|array:'.implode(',', array_column($fields, 'key'))];
        foreach ($fields as $field) {
            $rules += self::valueRules($field, $key.'.'.$field['key'], !($field['optional'] ?? false));
        }
        return $rules;
    }

    public static function valueRules(array $field, string $path, bool $required): array
    {
        $type = $field['type'] ?? 'text';
        $checks = match ($type) {
            'integer' => ['integer:strict', 'between:'.$field['min'].','.$field['max']],
            'timezone' => ['string', 'timezone'],
            'list' => ['array', 'list', 'min:'.($field['min'] ?? 0), 'max:'.$field['max']],
            'object' => ['array:'.implode(',', array_keys($field['properties']))],
            default => ['string', 'max:'.($field['max'] ?? 160)],
        };
        if (isset($field['pattern'])) {
            $checks[] = 'regex:~'.$field['pattern'].'~D';
        }
        if (isset($field['options'])) {
            $checks[] = Rule::in($field['options']);
        }
        $checks = [...$checks, ...match ($field['format'] ?? null) {
            'email' => ['email:rfc'],
            'date' => ['date_format:Y-m-d'],
            default => [],
        }];
        // An explicit empty list clears optional assignments.
        $presence = $required ? 'required' : 'sometimes';
        $rules = [$path => [$presence, ...$checks]];
        if ($type === 'list') {
            $rules += self::valueRules($field['items'], $path.'.*', true);
        }
        foreach ($field['properties'] ?? [] as $key => $property) {
            $rules += self::valueRules($property, $path.'.'.$key, in_array($key, $field['required'] ?? [], true));
        }
        return $rules;
    }
}
