<?php

declare(strict_types=1);

namespace App\Modules\Leads;

/** The time zone of a lead by its state (the zone most of the state is in), so a campaign can dial one zone at a time. */
final class UsTimeZones
{
    /** @var array<string, array{label: string, states: list<string>}> */
    private const ZONES = [
        'eastern' => ['label' => 'Eastern (ET)', 'states' => ['CT', 'DE', 'DC', 'FL', 'GA', 'IN', 'KY', 'ME', 'MD', 'MA', 'MI', 'NH', 'NJ', 'NY', 'NC', 'OH', 'PA', 'RI', 'SC', 'VT', 'VA', 'WV']],
        'central' => ['label' => 'Central (CT)', 'states' => ['AL', 'AR', 'IL', 'IA', 'KS', 'LA', 'MN', 'MS', 'MO', 'NE', 'ND', 'OK', 'SD', 'TN', 'TX', 'WI']],
        'mountain' => ['label' => 'Mountain (MT)', 'states' => ['AZ', 'CO', 'ID', 'MT', 'NM', 'UT', 'WY']],
        'pacific' => ['label' => 'Pacific (PT)', 'states' => ['CA', 'NV', 'OR', 'WA']],
        'alaska' => ['label' => 'Alaska (AKT)', 'states' => ['AK']],
        'hawaii' => ['label' => 'Hawaii (HST)', 'states' => ['HI']],
        'atlantic' => ['label' => 'Atlantic (AST)', 'states' => ['PR', 'VI']],
    ];

    /** @return list<array{key: string, label: string, states: list<string>}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::ZONES as $key => $zone) {
            $out[] = ['key' => $key, 'label' => $zone['label'], 'states' => $zone['states']];
        }

        return $out;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ZONES);
    }

    /** @param list<string> $zones @return list<string> the states that are in any of the zones */
    public static function statesOf(array $zones): array
    {
        $states = [];
        foreach ($zones as $zone) {
            array_push($states, ...(self::ZONES[$zone]['states'] ?? []));
        }

        return array_values(array_unique($states));
    }

    public static function zoneOf(?string $state): ?string
    {
        $code = UsStates::normalise($state);
        foreach (self::ZONES as $key => $zone) {
            if ($code !== null && in_array($code, $zone['states'], true)) {
                return $key;
            }
        }

        return null;
    }
}
