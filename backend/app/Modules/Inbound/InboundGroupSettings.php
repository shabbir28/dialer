<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

/** The VICIdial Modify In-Group fields of resources/inbound-group-vicidial.json. */
final class InboundGroupSettings
{
    /** @return list<array{name: string, fields: list<array<string, mixed>>}> */
    public static function sections(): array
    {
        return json_decode((string) file_get_contents(resource_path('inbound-group-vicidial.json')), true)['sections'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        $fields = [];
        foreach (self::sections() as $section) {
            foreach ($section['fields'] as $field) {
                $fields[$field['key']] = $field;
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $stored @return array<string, string> every setting, with the screen's default where none was saved */
    public static function resolve(array $stored): array
    {
        $settings = [];
        foreach (self::catalog() as $key => $field) {
            $settings[$key] = (string) ($stored[$key] ?? $field['default']);
        }

        return $settings;
    }
}
