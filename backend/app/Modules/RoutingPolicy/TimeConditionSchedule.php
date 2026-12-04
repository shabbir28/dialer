<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use Illuminate\Validation\ValidationException;

final class TimeConditionSchedule
{
    public static function validate(array $fields): void
    {
        if (!array_key_exists('schedule', $fields) && count(array_intersect(['days', 'opens', 'closes'], array_keys($fields))) !== 3) {
            throw ValidationException::withMessages(['fields.schedule' => ['Add a schedule rule or supply the existing hours.']]);
        }
        foreach ($fields['schedule'] ?? [] as $index => $rule) {
            $kind = $rule['kind'];
            $valid = match ($kind) {
                'Weekly' => isset($rule['days'], $rule['opens'], $rule['closes']) && !isset($rule['date']),
                'Holiday' => isset($rule['date']) && !isset($rule['days']) && !isset($rule['opens']) && !isset($rule['closes']),
                'Custom' => isset($rule['date'], $rule['opens'], $rule['closes']) && !isset($rule['days']),
            };
            if (!$valid || (isset($rule['opens'], $rule['closes']) && $rule['opens'] === $rule['closes'])) {
                throw ValidationException::withMessages([
                    'fields.schedule.'.$index => ['Complete the schedule rule with the appropriate dates, days and distinct times.'],
                ]);
            }
        }
        foreach (['open', 'closed'] as $period) {
            $type = $fields[$period.'_type'] ?? null;
            if ($type && $type !== 'None' && empty($fields[$period.'_destination'])) {
                throw ValidationException::withMessages([
                    'fields.'.$period.'_destination' => ['Enter a destination reference for this type.'],
                ]);
            }
        }
    }
}
