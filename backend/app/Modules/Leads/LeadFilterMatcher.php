<?php

declare(strict_types=1);

namespace App\Modules\Leads;

/** Applies a filter's conditions to one lead's fields (the same operators as LeadFilterRules::count, without a query). */
final class LeadFilterMatcher
{
    public const OPERATORS = ['is any of', 'is none of', 'is exactly', 'is anything but', 'contains any of', 'contains none of', 'starts with'];

    /** @param array<string, mixed> $attributes @param list<array{field: string, operator: string, values: list<string>}> $rules */
    public static function matches(array $attributes, array $rules): bool
    {
        foreach ($rules as $rule) {
            $raw = $attributes[$rule['field']] ?? null;
            $negative = in_array($rule['operator'], ['is none of', 'is anything but', 'contains none of'], true);
            $value = is_scalar($raw) ? mb_strtolower((string) $raw) : null;
            $hit = false;
            foreach ($rule['values'] as $wanted) {
                $wanted = mb_strtolower((string) $wanted);
                $hit = $value !== null && match ($rule['operator']) {
                    'contains any of', 'contains none of' => str_contains($value, $wanted),
                    'starts with' => str_starts_with($value, $wanted),
                    default => $value === $wanted,
                };
                if ($hit) {
                    break;
                }
            }
            // A missing value is unknown and satisfies no condition, negative ones included.
            if ($value === null || $hit === $negative) {
                return false;
            }
        }

        return true;
    }
}
