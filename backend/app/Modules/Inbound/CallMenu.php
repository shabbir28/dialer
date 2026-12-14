<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The fields and rules of VICIdial's Modify Call Menu screen. */
final class CallMenu
{
    /** key => [label, type, default, max or options] */
    public const SETTINGS = [
        'menu_prompt' => ['Menu Prompt', 'text', 'sip-silence', 255],
        'menu_timeout' => ['Menu Timeout (seconds)', 'text', '10', 3],
        'menu_timeout_prompt' => ['Menu Timeout Prompt', 'text', 'NONE', 255],
        'menu_invalid_prompt' => ['Menu Invalid Prompt', 'text', 'NONE', 255],
        'menu_repeat' => ['Menu Repeat', 'select', '0', ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']],
        'menu_time_check' => ['Menu Time Check', 'select', '0', ['0', '1']],
        'call_time_id' => ['Call Time', 'text', '24hours', 64],
        'track_in_vdac' => ['Track Calls in Real-Time Report', 'select', '0', ['0', '1']],
        'tracking_group' => ['Tracking Group', 'text', 'CALLMENU', 64],
        'dtmf_log' => ['Log Key Press', 'select', '0', ['0', '1']],
        'alt_dtmf_log' => ['Log Key Press (alternate)', 'select', '0', ['0', '1']],
        'answer_signal' => ['Answer Signal', 'text', 'Y', 10],
    ];
    public const ROUTES = ['CALLMENU', 'INGROUP', 'DID', 'HANGUP', 'EXTENSION', 'PHONE', 'VOICEMAIL', 'VMAIL_NO_INST', 'AGI'];
    public const KEYS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'HASH', 'STAR', 'A', 'B', 'C', 'D', 'TIMECHECK', 'TIMEOUT', 'INVALID', 'INVALID_2ND', 'INVALID_3RD'];

    /** @return array{settings: list<array<string, mixed>>, keys: list<string>, routes: list<string>} */
    public static function catalog(): array
    {
        $settings = [];
        foreach (self::SETTINGS as $key => [$label, $type, $default, $limit]) {
            $settings[] = ['key' => $key, 'label' => $label, 'type' => $type, 'default' => $default] + ($type === 'select' ? ['options' => $limit] : ['max' => $limit]);
        }

        return ['settings' => $settings, 'keys' => self::KEYS, 'routes' => self::ROUTES];
    }

    /** @param array<string, mixed> $stored @return array<string, string> */
    public static function resolve(array $stored): array
    {
        $settings = [];
        foreach (self::SETTINGS as $key => $meta) {
            $settings[$key] = (string) ($stored[$key] ?? $meta[2]);
        }

        return $settings;
    }

    /**
     * VICIdial refuses a route that points nowhere: every option names what its route needs, and a call menu or in-group it
     * sends the caller to must exist.
     *
     * @param list<array{value: string, description?: string|null, route: string, route_value?: string|null, context?: string|null}> $options
     */
    public static function checkOptions(int $organization, string $code, array $options): void
    {
        $errors = [];
        $menus = DB::table('call_menus')->where('organization_id', $organization)->pluck('code')->all();
        $groups = DB::table('inbound_groups')->where('organization_id', $organization)->pluck('code')->all();
        foreach ($options as $i => $option) {
            $value = trim((string) ($option['route_value'] ?? ''));
            $at = 'options.'.$i.'.route_value';
            if ($option['route'] === 'HANGUP') {
                continue;
            }
            if ($value === '') {
                $errors[$at] = ['This route needs a value.'];
            } elseif ($option['route'] === 'CALLMENU' && $value !== $code && ! in_array($value, $menus, true)) {
                $errors[$at] = ['Choose a call menu that exists.'];
            } elseif ($option['route'] === 'INGROUP' && $value !== 'AGENTDIRECT' && ! in_array($value, $groups, true)) {
                $errors[$at] = ['Choose an in-group that exists.'];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** What still uses a call menu: a DID, another menu's option or an in-group setting. */
    public static function usedBy(int $organization, string $code): ?string
    {
        foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', DidVicidial::KIND)->pluck('fields') as $fields) {
            $f = json_decode((string) $fields, true) ?: [];
            if (($f['menu_id'] ?? null) === $code || ($f['filter_menu_id'] ?? null) === $code) {
                return 'a DID';
            }
        }
        foreach (DB::table('call_menus')->where('organization_id', $organization)->where('code', '<>', $code)->pluck('options') as $options) {
            foreach (json_decode((string) $options, true) ?: [] as $option) {
                if (($option['route'] ?? '') === 'CALLMENU' && ($option['route_value'] ?? '') === $code) {
                    return 'another call menu';
                }
            }
        }
        foreach (DB::table('inbound_groups')->where('organization_id', $organization)->pluck('settings') as $settings) {
            foreach (json_decode((string) $settings, true) ?: [] as $key => $value) {
                if (str_ends_with((string) $key, 'callmenu') && $value === $code) {
                    return 'an in-group';
                }
            }
        }

        return null;
    }
}
