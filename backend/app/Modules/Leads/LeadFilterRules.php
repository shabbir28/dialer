<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Validation\ValidationException;

final class LeadFilterRules
{
    public static function validate(array $rules, string $path): void
    {
        foreach ($rules as $index => $rule) {
            if (in_array($rule['operator'], ['is exactly', 'is anything but', 'starts with'], true)
                && count($rule['values']) !== 1) {
                throw ValidationException::withMessages([
                    $path.'.'.$index.'.values' => ['This comparison needs one value.'],
                ]);
            }
        }
    }

    public function count(int $organization, LeadList $list, array $rules): int
    {
        $query = LeadRecord::where('organization_id', $organization)->where('list_id', $list->id);
        foreach ($rules as $rule) {
            $isReference = $rule['field'] === 'subject_ref';
            $valueSql = $isReference ? 'lower(subject_ref)' : 'lower(attributes ->> CAST(? AS text))';
            $fieldBindings = $isReference ? [] : [$rule['field']];
            $conditions = [];
            $bindings = [];
            foreach ($rule['values'] as $value) {
                $conditions[] = match ($rule['operator']) {
                    'contains any of', 'contains none of' => 'strpos('.$valueSql.', lower(?)) > 0',
                    'starts with' => 'starts_with('.$valueSql.', lower(?))',
                    default => $valueSql.' = lower(?)',
                };
                $bindings = [...$bindings, ...$fieldBindings, $value];
            }
            $negative = in_array($rule['operator'], ['is none of', 'is anything but', 'contains none of'], true);
            // A missing value is unknown and does not satisfy a negative match.
            $query->whereRaw(($negative ? 'NOT ' : '').'('.implode(' OR ', $conditions).')', $bindings);
        }
        return $query->count();
    }
}
