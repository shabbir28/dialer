<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

/** Renders result rows the way the VICIdial APIs do: pipe delimited by default, or csv, tab or json (stage), with an optional header row. */
final class ApiTable
{
    /**
     * @param list<string> $columns
     * @param list<list<scalar|null>> $rows
     */
    public static function render(array $columns, array $rows, string $stage = 'pipe', bool $header = false): string
    {
        $stage = strtolower($stage);
        if ($stage === 'json') {
            return json_encode(array_map(fn (array $row): array => array_combine($columns, array_map(fn ($v) => $v === null ? '' : (string) $v, array_slice([...$row, ...array_fill(0, count($columns), '')], 0, count($columns)))), $rows), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $lines = [];
        if ($header) {
            $lines[] = self::line($columns, $stage);
        }
        foreach ($rows as $row) {
            $lines[] = self::line($row, $stage);
        }

        return implode("\n", $lines);
    }

    /** @param list<scalar|null> $cells */
    private static function line(array $cells, string $stage): string
    {
        $cells = array_map(fn ($v): string => $v === null ? '' : (string) $v, $cells);
        return match ($stage) {
            'csv' => implode(',', array_map(fn (string $v): string => preg_match('/[",\r\n]/', $v) === 1 ? '"'.str_replace('"', '""', $v).'"' : $v, $cells)),
            'tab' => implode("\t", array_map(fn (string $v): string => str_replace(["\t", "\r", "\n"], ' ', $v), $cells)),
            default => implode('|', array_map(fn (string $v): string => str_replace(['|', "\r", "\n"], ' ', $v), $cells)),
        };
    }
}
