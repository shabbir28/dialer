<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use Illuminate\Validation\ValidationException;

final class TrunkRoutingRules
{
    public static function factRules(): array
    {
        return [
            'lead' => ['sometimes', 'required', 'array:state,area_code,line_type'],
            'lead.state' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{2}$/D'],
            'lead.area_code' => ['sometimes', 'required', 'string', 'regex:/^[0-9]{3}$/D'],
            'lead.line_type' => ['sometimes', 'required', 'string', 'in:W,L,V'],
        ];
    }

    public static function validate(array $fields): void
    {
        foreach ($fields['routing_conditions'] ?? [] as $index => $rule) {
            $operator = $rule['operator'];
            if (in_array($operator, ['equals', 'does not equal'], true) && count($rule['values']) !== 1) {
                self::invalid($index, 'This comparison takes one value.');
            }
            $partial = in_array($operator, ['contains', 'does not contain'], true);
            $pattern = match ($rule['field']) {
                'state' => $partial ? '/^[A-Z]{1,2}$/iD' : '/^[A-Z]{2}$/iD',
                'area_code' => $partial ? '/^[0-9]{1,3}$/D' : '/^[0-9]{3}$/D',
                'line_type' => '/^[WLV]$/iD',
            };
            foreach ($rule['values'] as $value) {
                if (preg_match($pattern, $value) !== 1) {
                    self::invalid($index, 'Use a state code, area code or W, L, V as appropriate for this condition.');
                }
            }
        }
    }

    public static function allows(array $fields, string $digits, array $lead): bool
    {
        if (!str_starts_with($digits, $fields['routing_prefix'] ?? '')) {
            return false;
        }
        foreach ($fields['routing_conditions'] ?? [] as $rule) {
            $candidate = $lead[$rule['field']] ?? null;
            if ($candidate === null) {
                return false;
            }
            $operator = $rule['operator'];
            $values = array_map(strtoupper(...), $rule['values']);
            $matches = match ($operator) {
                'contains', 'does not contain' => array_any($values, fn (string $value) => str_contains($candidate, $value)),
                default => in_array($candidate, $values, true),
            };
            $negative = in_array($operator, ['is none of', 'does not equal', 'does not contain'], true);
            if ($matches === $negative) {
                return false;
            }
        }
        return true;
    }

    private static function invalid(int $index, string $message): never
    {
        throw ValidationException::withMessages(['fields.routing_conditions.'.$index.'.values' => [$message]]);
    }
}
