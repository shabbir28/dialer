<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Identity\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Platform-wide system settings, modelled on the original system's settings page. The catalog
 * (resources/system-settings-catalog.json) lists every setting with its type and default, and says what it does here:
 * live (this application reads it), builtin (the behavior is always on), stored (kept, nothing reads it yet),
 * external (belongs to a system this application never connects to) or info (read-only).
 */
final class PlatformSettings
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    /** @return list<array<string, mixed>> */
    public static function catalog(): array
    {
        static $catalog = null;

        return $catalog ??= json_decode((string) file_get_contents(resource_path('system-settings-catalog.json')), true, flags: JSON_THROW_ON_ERROR)['sections'];
    }

    /** @return array<string, array<string, mixed>> */
    private static function fields(): array
    {
        static $fields = null;

        return $fields ??= collect(self::catalog())->flatMap(fn (array $section) => $section['fields'])->keyBy('key')->all();
    }

    /** The saved value, or the catalog default. A secret is never returned (null); use hasSecret(). */
    public function get(string $key): string|array|null
    {
        $field = self::fields()[$key] ?? throw new \InvalidArgumentException('Unknown setting '.$key);
        if ($field['kind'] === 'secret') {
            return null;
        }
        $this->stored ??= DB::table('platform_settings')->pluck('value', 'key')->all();
        $raw = array_key_exists($key, $this->stored) ? $this->stored[$key] : $field['default'];

        return $field['kind'] === 'multi' ? (array) json_decode((string) $raw, true) : $raw;
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function revision(): int
    {
        return (int) DB::table('platform_settings_meta')->where('id', 1)->value('revision');
    }

    /** @return array{revision: int, sections: list<array<string, mixed>>} */
    public function view(): array
    {
        $rows = DB::table('platform_settings')->get()->keyBy('key');
        $info = $this->info();
        $sections = [];
        foreach (self::catalog() as $section) {
            $fields = [];
            foreach ($section['fields'] as $field) {
                $key = $field['key'];
                if ($field['kind'] === 'ro') {
                    $field['value'] = $info[$key] ?? 'Not applicable in this application';
                } elseif ($field['kind'] === 'secret') {
                    $field['value'] = null;
                    $field['set'] = ($rows[$key]->value ?? null) !== null;
                } else {
                    $raw = $rows->has($key) ? $rows[$key]->value : $field['default'];
                    $field['value'] = $field['kind'] === 'multi' ? (array) json_decode((string) $raw, true) : $raw;
                }
                $fields[] = $field;
            }
            $sections[] = [...$section, 'fields' => $fields];
        }

        return ['revision' => $this->revision(), 'sections' => $sections];
    }

    /**
     * @param array<string, mixed> $values only the settings being changed
     * @return array{revision: int, sections: list<array<string, mixed>>}
     */
    public function update(Request $request, int $expectedRevision, array $values): array
    {
        $clean = $this->validated($values);
        DB::transaction(function () use ($request, $expectedRevision, $clean): void {
            $meta = DB::table('platform_settings_meta')->where('id', 1)->lockForUpdate()->first();
            abort_unless((int) $meta->revision === $expectedRevision, 409, 'The settings changed since you opened them. Reload and try again.');
            foreach ($clean as $key => $value) {
                $secret = self::fields()[$key]['kind'] === 'secret';
                DB::table('platform_settings')->updateOrInsert(['key' => $key], [
                    'value' => $value === null ? null : ($secret ? Crypt::encryptString($value) : $value),
                    'secret' => $secret, 'updated_by' => $request->user()->id, 'updated_at' => now(),
                ]);
            }
            DB::table('platform_settings_meta')->where('id', 1)->update(['revision' => $expectedRevision + 1]);
            // Names only: neither old nor new values are written to the audit trail, because some settings are secrets.
            AuditTrail::record($request, 'settings.platform.updated', 'platform', 1, ['count' => count($clean), 'field' => implode(',', array_keys($clean))]);
        }, 3);
        $this->stored = null;

        return $this->view();
    }

    /** @return array<string, string|null> */
    private function validated(array $values): array
    {
        $fields = self::fields();
        if ($values === []) {
            throw ValidationException::withMessages(['values' => ['Send at least one setting to change.']]);
        }
        $rules = [];
        foreach ($values as $key => $_) {
            $field = $fields[$key] ?? null;
            if ($field === null || in_array($field['kind'], ['ro'], true)) {
                throw ValidationException::withMessages(['values' => ['Unknown or read-only setting: '.$key.'.']]);
            }
            $rules['values.'.$key] = $this->rulesFor($field);
            if ($field['kind'] === 'multi') {
                $rules['values.'.$key.'.*'] = ['string', 'max:80', ...(($field['options'] ?? []) === [] ? [] : [Rule::in($field['options'])])];
            }
        }
        Validator::make(['values' => $values], $rules)->validate();

        $clean = [];
        foreach ($values as $key => $value) {
            $kind = $fields[$key]['kind'];
            $clean[$key] = match (true) {
                $value === null || $value === '' && $kind === 'secret' => null,
                $kind === 'multi' => json_encode(array_values(array_unique($value)), JSON_THROW_ON_ERROR),
                $kind === 'gmt' => number_format((float) $value, 2, '.', ''),
                default => (string) $value,
            };
        }

        return $clean;
    }

    /** @return list<mixed> */
    private function rulesFor(array $field): array
    {
        $noControl = 'regex:/\A[^\x00-\x08\x0B-\x1F\x7F]*\z/u';

        return match ($field['kind']) {
            'tog' => ['required', Rule::in([0, 1, '0', '1'])],
            'yn' => ['required', Rule::in(['Y', 'N'])],
            'int' => ['required', 'integer', 'min:'.$field['min'], 'max:'.$field['max']],
            'sel' => ['required', Rule::in($field['options'])],
            'multi' => ['present', 'array', 'max:50'],
            'time' => ['required', 'regex:/\A(?:[01][0-9]|2[0-3])[0-5][0-9]\z/D'],
            'gmt' => ['required', 'numeric', 'between:-12,14'],
            'text' => ['nullable', 'string', 'max:4000', 'regex:/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/u'],
            'secret' => ['nullable', 'string', 'max:255', $noControl],
            default => ['present', 'nullable', 'string', 'max:255', $noControl],
        };
    }

    /** @return array<string, string> */
    private function info(): array
    {
        return [
            'version' => (string) config('app.version', 'Dialvora'),
            'db_schema_version' => (string) DB::table('migrations')->count(),
            'db_schema_update_date' => (string) DB::table('migrations')->orderByDesc('id')->value('migration'),
            'password_encryption' => 'Bcrypt (Laravel hashing); passwords are never reversible',
            'highest_lead_id' => (string) (DB::table('lead_records')->max('id') ?? 0),
            'install_date' => (string) (DB::table('users')->min('created_at') ?? ''),
        ];
    }
}
