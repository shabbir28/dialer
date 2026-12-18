<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Support\Facades\DB;

/**
 * Leads that were loaded with a state that is not a state (a column heading such as "State" in every row) never had their calling
 * hours applied. This puts the state of the number's area code in its place, or removes the false value when the number gives none.
 * Repeating it changes nothing.
 */
final class LeadStateRepair
{
    /** @return array{fixed: int, removed: int} */
    public static function run(int $chunk = 1000): array
    {
        $valid = [...UsStates::codes(), ...UsStates::names()];
        $marks = implode(',', array_fill(0, count($valid), '?'));
        $fixed = 0;
        $removed = 0;
        $last = 0;
        while (true) {
            $rows = DB::table('lead_records')->where('id', '>', $last)->whereRaw("jsonb_exists(attributes, 'state')")
                ->whereRaw("upper(btrim(attributes->>'state')) not in ($marks)", $valid)->orderBy('id')->limit($chunk)->get(['id', 'attributes']);
            if ($rows->isEmpty()) {
                return ['fixed' => $fixed, 'removed' => $removed];
            }
            $values = [];
            $bindings = [];
            foreach ($rows as $row) {
                $attributes = json_decode((string) $row->attributes, true) ?: [];
                $state = UsStates::fromPhone((string) ($attributes['phone_number'] ?? ''));
                if ($state !== null) {
                    $attributes['state'] = $state;
                    $fixed++;
                } else {
                    unset($attributes['state']);
                    $removed++;
                }
                $values[] = '(?::bigint, ?::jsonb)';
                array_push($bindings, (int) $row->id, json_encode($attributes));
                $last = (int) $row->id;
            }
            DB::update('update lead_records as r set attributes = v.a from (values '.implode(',', $values).') as v(id, a) where r.id = v.id', $bindings);
        }
    }
}
