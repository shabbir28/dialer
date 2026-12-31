<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use InvalidArgumentException;

/**
 * VICIdial's Filter SQL ("a fragment of a SQL query" its hopper adds to the leads it loads, e.g.
 * LEFT(phone_number,3) IN ('210','214') or (status='DROP' and last_local_call_time < CONCAT(DATE_ADD(CURDATE(), INTERVAL -3 DAY),' ',CURTIME())))
 * read and turned into a condition on lead_records (as r). Nothing of the text reaches the database as SQL: it is parsed into
 * fields, functions and operators VICIdial filters use, every value becomes an escaped literal of its own type (a quoted string
 * or a checked number), and anything else is refused.
 *
 * As in VICIdial: phone_number and alt_phone are the national number (the last ten digits), status is the lead's dial status,
 * called_count its call count, last_local_call_time the time of its last call (2008-01-01 when never called); any other name is a
 * field of the lead (first_name, state, postal_code, a custom field...). Text compares without regard to case, as MySQL does.
 */
final class VicidialFilterSql
{
    public const MAX_LENGTH = 200000;
    private const MAX_DEPTH = 60;
    private const KEYWORDS = ['AND', 'OR', 'NOT', 'IN', 'LIKE', 'IS', 'NULL', 'BETWEEN', 'INTERVAL', 'TRUE', 'FALSE', 'XOR'];
    private const UNITS = ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR'];
    private const NEVER_CALLED = '2008-01-01 00:00:00';

    /** @var list<array{0: string, 1: string, 2: int}> kind, text, position */
    private array $tokens = [];
    private int $at = 0;
    private int $depth = 0;

    /**
     * @return array{0: string, 1: list<mixed>} the condition (SQL on lead_records as r) and its bindings (none: values are literals)
     *
     * @throws InvalidArgumentException with a message for the person who wrote the filter
     */
    public static function compile(string $sql): array
    {
        $compiler = new self();
        $sql = trim($sql);
        if ($sql === '') {
            throw new InvalidArgumentException('Write the filter SQL.');
        }
        if (strlen($sql) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The filter SQL is longer than '.self::MAX_LENGTH.' characters.');
        }
        $compiler->tokens = self::tokenize($sql);
        [$text, $type] = $compiler->expression();
        if ($compiler->peek() !== null) {
            $compiler->fail('Unexpected "'.$compiler->peek()[1].'"');
        }
        if ($type !== 'bool' && $type !== 'null') {
            // A bare value (as MySQL allows) is true when it is not empty, 0 or null.
            $text = self::truthy($text, $type);
        }

        return ['('.$text.')', []];
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private static function tokenize(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            $c = $sql[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            $start = $i;
            if ($c === "'" || $c === '"') {
                $value = '';
                $i++;
                while (true) {
                    if ($i >= $length) {
                        throw new InvalidArgumentException('A quoted value that starts at character '.($start + 1).' is not closed.');
                    }
                    if ($sql[$i] === '\\' && $i + 1 < $length) {
                        $value .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $c) {
                        if ($i + 1 < $length && $sql[$i + 1] === $c) {
                            $value .= $c;
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $value .= $sql[$i++];
                }
                $tokens[] = ['string', $value, $start];
                continue;
            }
            if (ctype_digit($c) || ($c === '.' && $i + 1 < $length && ctype_digit($sql[$i + 1]))) {
                preg_match('/\G[0-9]*\.?[0-9]+/', $sql, $m, 0, $i);
                $tokens[] = ['number', $m[0], $start];
                $i += strlen($m[0]);
                continue;
            }
            if ($c === '`') {
                $end = strpos($sql, '`', $i + 1);
                if ($end === false) {
                    throw new InvalidArgumentException('A `name` that starts at character '.($start + 1).' is not closed.');
                }
                $tokens[] = ['name', substr($sql, $i + 1, $end - $i - 1), $start];
                $i = $end + 1;
                continue;
            }
            if (ctype_alpha($c) || $c === '_') {
                preg_match('/\G[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?/', $sql, $m, 0, $i);
                $word = $m[0];
                $i += strlen($word);
                $upper = strtoupper($word);
                $tokens[] = in_array($upper, self::KEYWORDS, true) ? ['keyword', $upper, $start] : ['name', $word, $start];
                continue;
            }
            foreach (['<=>', '<=', '>=', '<>', '!=', '=', '<', '>', '(', ')', ',', '+', '-', '*', '/'] as $symbol) {
                if (substr($sql, $i, strlen($symbol)) === $symbol) {
                    $tokens[] = ['symbol', $symbol, $start];
                    $i += strlen($symbol);
                    continue 2;
                }
            }
            if ($c === ';' && trim(substr($sql, $i + 1)) === '') {
                break;   // a closing semicolon is ignored
            }
            throw new InvalidArgumentException('Character '.($start + 1).' ("'.$c.'") is not allowed in a filter.');
        }

        return $tokens;
    }

    // ---- Grammar: OR, AND, NOT, comparisons, + and -, values ----

    /** @return array{0: string, 1: string} SQL and type (bool, text, number, date, timestamp, time, null) */
    private function expression(): array
    {
        if (++$this->depth > self::MAX_DEPTH) {
            $this->fail('The filter nests too deep');
        }
        $left = $this->conjunction();
        while ($this->accept('keyword', 'OR') || $this->accept('keyword', 'XOR')) {
            $xor = $this->tokens[$this->at - 1][1] === 'XOR';
            $right = $this->conjunction();
            $left = ['('.$this->bool($left).($xor ? ' <> ' : ' OR ').$this->bool($right).')', 'bool'];
        }
        $this->depth--;

        return $left;
    }

    private function conjunction(): array
    {
        $left = $this->negation();
        while ($this->accept('keyword', 'AND')) {
            $right = $this->negation();
            $left = ['('.$this->bool($left).' AND '.$this->bool($right).')', 'bool'];
        }

        return $left;
    }

    private function negation(): array
    {
        if ($this->accept('keyword', 'NOT')) {
            return ['(NOT '.$this->bool($this->negation()).')', 'bool'];
        }

        return $this->predicate();
    }

    private function predicate(): array
    {
        $left = $this->sum();
        $not = $this->accept('keyword', 'NOT');
        if ($this->accept('keyword', 'IN')) {
            return $this->in($left, $not);
        }
        if ($this->accept('keyword', 'LIKE')) {
            $pattern = $this->sum();

            return ['('.$this->text($left).($not ? ' NOT ILIKE ' : ' ILIKE ').$this->text($pattern).')', 'bool'];
        }
        if ($this->accept('keyword', 'BETWEEN')) {
            $low = $this->sum();
            $this->expect('keyword', 'AND');
            $high = $this->sum();
            [$a, $b] = $this->pair($left, $low);
            [, $c] = $this->pair($left, $high);

            return ['('.$a.($not ? ' NOT BETWEEN ' : ' BETWEEN ').$b.' AND '.$c.')', 'bool'];
        }
        if ($not) {
            $this->fail('NOT must come before IN, LIKE or BETWEEN here');
        }
        if ($this->accept('keyword', 'IS')) {
            $negative = $this->accept('keyword', 'NOT');
            if ($this->accept('keyword', 'NULL')) {
                return ['('.$left[0].($negative ? ' IS NOT NULL' : ' IS NULL').')', 'bool'];
            }
            if ($this->accept('keyword', 'TRUE') || $this->accept('keyword', 'FALSE')) {
                $true = $this->tokens[$this->at - 1][1] === 'TRUE';

                return ['('.$this->bool($left).(($negative xor ! $true) ? ' IS NOT TRUE' : ' IS TRUE').')', 'bool'];
            }
            $this->fail('IS must be followed by NULL, NOT NULL, TRUE or FALSE');
        }
        $token = $this->peek();
        if ($token !== null && $token[0] === 'symbol' && in_array($token[1], ['=', '!=', '<>', '<', '>', '<=', '>=', '<=>'], true)) {
            $this->at++;
            $right = $this->sum();
            $operator = $token[1] === '!=' ? '<>' : $token[1];
            [$a, $b, $type] = $this->pair($left, $right, true);
            if ($operator === '<=>') {
                return ['('.$a.' IS NOT DISTINCT FROM '.$b.')', 'bool'];
            }

            return ['('.$a.' '.$operator.' '.$b.')', 'bool'];
        }

        return $left;
    }

    private function in(array $left, bool $not): array
    {
        $this->expect('symbol', '(');
        $items = [];
        do {
            $items[] = $this->sum();
        } while ($this->accept('symbol', ','));
        $this->expect('symbol', ')');
        $numeric = $left[1] === 'number' || ($left[1] !== 'text' && array_filter($items, fn ($i) => $i[1] !== 'number') === []);
        $parts = [];
        foreach ($items as $item) {
            $parts[] = $numeric ? $this->number($item) : $this->lower($item);
        }
        $subject = $numeric ? $this->number($left) : $this->lower($left);

        return ['('.$subject.($not ? ' NOT IN (' : ' IN (').implode(', ', $parts).'))', 'bool'];
    }

    private function sum(): array
    {
        $left = $this->value();
        while (($token = $this->peek()) !== null && $token[0] === 'symbol' && in_array($token[1], ['+', '-', '*', '/'], true)) {
            $this->at++;
            $right = $this->value();
            $left = ['('.$this->number($left).' '.$token[1].' '.$this->number($right).')', 'number'];
        }

        return $left;
    }

    private function value(): array
    {
        $token = $this->peek() ?? $this->fail('The filter ends too early');
        $this->at++;
        if ($token[0] === 'string') {
            return ['CAST('.self::quote($token[1]).' AS text)', 'text'];
        }
        if ($token[0] === 'number') {
            if (preg_match('/^[0-9]*\.?[0-9]+$/D', $token[1]) !== 1 || strlen($token[1]) > 30) {
                $this->fail('"'.$token[1].'" is not a number');
            }

            return ['CAST('.$token[1].' AS numeric)', 'number'];
        }
        if ($token[0] === 'symbol' && $token[1] === '-') {
            return ['(- '.$this->number($this->value()).')', 'number'];
        }
        if ($token[0] === 'symbol' && $token[1] === '(') {
            $inner = $this->expression();
            $this->expect('symbol', ')');

            return ['('.$inner[0].')', $inner[1]];
        }
        if ($token[0] === 'keyword' && $token[1] === 'NULL') {
            return ['NULL', 'null'];
        }
        if ($token[0] === 'keyword' && in_array($token[1], ['TRUE', 'FALSE'], true)) {
            return [$token[1], 'bool'];
        }
        if ($token[0] === 'name') {
            if ($this->accept('symbol', '(')) {
                return $this->call(strtoupper($token[1]), $token[2]);
            }

            return $this->column($token[1]);
        }
        $this->at--;
        $this->fail('Unexpected "'.$token[1].'"');
    }

    /** A field of the lead, by its VICIdial name. */
    private function column(string $name): array
    {
        $name = strtolower(str_contains($name, '.') ? substr($name, strrpos($name, '.') + 1) : $name);
        if (in_array(strtoupper($name), ['CURRENT_DATE', 'CURRENT_TIMESTAMP', 'CURRENT_TIME', 'LOCALTIME', 'LOCALTIMESTAMP'], true)) {
            return $this->call(match (strtoupper($name)) { 'CURRENT_DATE' => 'CURDATE', 'CURRENT_TIME', 'LOCALTIME' => 'CURTIME', default => 'NOW' }, 0, true);
        }
        if (preg_match('/^[a-z_][a-z0-9_]{0,63}$/D', $name) !== 1) {
            $this->fail('"'.$name.'" is not a field name');
        }

        return match ($name) {
            'phone_number', 'alt_phone' => ["right(regexp_replace(coalesce(r.attributes->>'".$name."', ''), '[^0-9]', '', 'g'), 10)", 'text'],
            'status' => ['r.dial_status', 'text'],
            'called_count' => ['r.called_count', 'number'],
            'last_local_call_time' => ["coalesce((r.last_called_at AT TIME ZONE current_setting('TimeZone')), TIMESTAMP '".self::NEVER_CALLED."')", 'timestamp'],
            'lead_id' => ['r.id', 'number'],
            'list_id' => ['r.list_id', 'number'],
            default => ["(r.attributes->>'".$name."')", 'text'],
        };
    }

    /** A function VICIdial filters use, already past its "(" (or a bare CURRENT_DATE-style name when $bare). */
    private function call(string $name, int $position, bool $bare = false): array
    {
        $arguments = [];
        if (! $bare && ! $this->accept('symbol', ')')) {
            if (in_array($name, ['DATE_ADD', 'DATE_SUB', 'ADDDATE', 'SUBDATE'], true)) {
                return $this->dateShift($name);
            }
            do {
                $arguments[] = $this->expression();
            } while ($this->accept('symbol', ','));
            $this->expect('symbol', ')');
        }
        $count = count($arguments);
        $need = function (int $min, int $max) use ($count, $name): void {
            if ($count < $min || $count > $max) {
                $this->fail($name.'() takes '.($min === $max ? $min : $min.' to '.$max).' value'.($max === 1 ? '' : 's'));
            }
        };

        switch ($name) {
            case 'LEFT':
            case 'RIGHT':
                $need(2, 2);

                return [strtolower($name).'('.$this->text($arguments[0]).', '.$this->int($arguments[1]).')', 'text'];
            case 'SUBSTRING':
            case 'SUBSTR':
            case 'MID':
                $need(2, 3);

                return ['substr('.$this->text($arguments[0]).', '.$this->int($arguments[1]).($count === 3 ? ', '.$this->int($arguments[2]) : '').')', 'text'];
            case 'LENGTH':
            case 'CHAR_LENGTH':
                $need(1, 1);

                return ['length('.$this->text($arguments[0]).')', 'number'];
            case 'UPPER':
            case 'UCASE':
            case 'LOWER':
            case 'LCASE':
                $need(1, 1);

                return [(in_array($name, ['UPPER', 'UCASE'], true) ? 'upper(' : 'lower(').$this->text($arguments[0]).')', 'text'];
            case 'TRIM':
            case 'LTRIM':
            case 'RTRIM':
                $need(1, 1);

                return [strtolower($name).'('.$this->text($arguments[0]).')', 'text'];
            case 'CONCAT':
                $need(1, 50);

                return ['concat('.implode(', ', array_map(fn (array $a): string => $this->text($a), $arguments)).')', 'text'];
            case 'IFNULL':
            case 'COALESCE':
                $need(2, 10);
                $type = $arguments[0][1] === 'null' ? $arguments[1][1] : $arguments[0][1];

                return ['coalesce('.implode(', ', array_map(fn (array $a): string => $this->as($a, $type), $arguments)).')', $type];
            case 'CURDATE':
                $need(0, 0);

                return ['CURRENT_DATE', 'date'];
            case 'NOW':
            case 'SYSDATE':
                $need(0, 0);

                return ['LOCALTIMESTAMP(0)', 'timestamp'];
            case 'CURTIME':
                $need(0, 0);

                return ['LOCALTIME(0)', 'time'];
            case 'DATE':
                $need(1, 1);

                return ['CAST('.$this->as($arguments[0], 'timestamp').' AS date)', 'date'];
            case 'HOUR':
            case 'MINUTE':
            case 'DAYOFWEEK':
            case 'DAYOFMONTH':
            case 'DAY':
            case 'MONTH':
            case 'YEAR':
                $need(1, 1);
                $part = match ($name) { 'DAYOFWEEK' => 'dow', 'DAYOFMONTH', 'DAY' => 'day', default => strtolower($name) };
                $source = $arguments[0][1] === 'time' ? $arguments[0][0] : $this->as($arguments[0], 'timestamp');

                return ['(extract('.$part.' from '.$source.')'.($part === 'dow' ? ' + 1' : '').')', 'number'];
            case 'ABS':
                $need(1, 1);

                return ['abs('.$this->number($arguments[0]).')', 'number'];
        }
        $this->at = $this->indexOf($position);
        $this->fail($name.'() is not a function a filter can use');
    }

    /** DATE_ADD(date, INTERVAL n UNIT) and the like, already past "DATE_ADD(". A DAY, WEEK, MONTH or YEAR step of a date stays a date. */
    private function dateShift(string $name): array
    {
        $date = $this->expression();
        $this->expect('symbol', ',');
        $subtract = in_array($name, ['DATE_SUB', 'SUBDATE'], true);
        if ($this->accept('keyword', 'INTERVAL')) {
            $amount = $this->sum();
            $unit = $this->peek();
            if ($unit === null || $unit[0] !== 'name' || ! in_array(strtoupper($unit[1]), self::UNITS, true)) {
                $this->fail('INTERVAL needs a unit: '.implode(', ', self::UNITS));
            }
            $this->at++;
            $unit = strtoupper($unit[1]);
        } else {
            $amount = $this->sum();   // ADDDATE(date, days)
            $unit = 'DAY';
        }
        $this->expect('symbol', ')');
        $base = $date[1] === 'date' ? $date[0] : $this->as($date, 'timestamp');
        $shift = $base.($subtract ? ' - ' : ' + ').'('.$this->number($amount).' * INTERVAL \'1 '.strtolower($unit).'\')';
        if ($date[1] === 'date' && in_array($unit, ['DAY', 'WEEK', 'MONTH', 'YEAR'], true)) {
            return ['CAST('.$shift.' AS date)', 'date'];
        }

        return ['CAST('.$shift.' AS timestamp(0))', 'timestamp'];
    }

    // ---- Types, as MySQL compares them ----

    /** Two sides of a comparison in one type: dates and times win over text, numbers over text, text compares without case. */
    private function pair(array $a, array $b, bool $equality = false): array
    {
        $types = [$a[1], $b[1]];
        foreach (['timestamp', 'date', 'time'] as $kind) {
            if (in_array($kind, $types, true)) {
                $target = in_array('timestamp', $types, true) ? 'timestamp' : $kind;

                return [$this->as($a, $target), $this->as($b, $target), $target];
            }
        }
        if (in_array('number', $types, true)) {
            return [$this->number($a), $this->number($b), 'number'];
        }
        if (in_array('bool', $types, true)) {
            return [$this->bool($a), $this->bool($b), 'bool'];
        }

        return $equality ? [$this->lower($a), $this->lower($b), 'text'] : [$this->text($a), $this->text($b), 'text'];
    }

    private function as(array $value, string $type): string
    {
        return match ($type) {
            'number' => $this->number($value),
            'text' => $this->text($value),
            'bool' => $this->bool($value),
            'timestamp', 'date', 'time' => match (true) {
                $value[1] === $type, $value[1] === 'null' => $value[0],
                $value[1] === 'text' => self::moment($value[0], $type),
                $type === 'timestamp' && $value[1] === 'date' => 'CAST('.$value[0].' AS timestamp(0))',
                default => 'CAST(NULL AS '.$type.')',
            },
            default => $value[0],
        };
    }

    /** Text read as a date, time or timestamp; text that is not one is null (MySQL compares it as never matching). */
    private static function moment(string $text, string $type): string
    {
        $pattern = match ($type) {
            'date' => '^\s*\d{4}-\d{1,2}-\d{1,2}\s*$',
            'time' => '^\s*\d{1,2}:\d{2}(:\d{2})?\s*$',
            default => '^\s*\d{4}-\d{1,2}-\d{1,2}([ T]\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?)?\s*$',
        };

        return '(CASE WHEN '.$text." ~ '".$pattern."' THEN CAST(".$text.' AS '.($type === 'timestamp' ? 'timestamp(0)' : $type).') END)';
    }

    private function number(array $value): string
    {
        return match ($value[1]) {
            'number' => $value[0],
            'null' => 'CAST(NULL AS numeric)',
            'bool' => '(CASE WHEN '.$value[0].' THEN 1 ELSE 0 END)',
            'text' => "(CASE WHEN trim(".$value[0].") ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN CAST(trim(".$value[0].') AS numeric) END)',
            default => 'CAST(NULL AS numeric)',
        };
    }

    private function int(array $value): string
    {
        return 'CAST('.$this->number($value).' AS integer)';
    }

    private function text(array $value): string
    {
        return match ($value[1]) {
            'text' => $value[0],
            'null' => 'CAST(NULL AS text)',
            'date' => "to_char(".$value[0].", 'YYYY-MM-DD')",
            'timestamp' => "to_char(".$value[0].", 'YYYY-MM-DD HH24:MI:SS')",
            'time' => "to_char(".$value[0].", 'HH24:MI:SS')",
            'bool' => '(CASE WHEN '.$value[0]." THEN '1' ELSE '0' END)",
            default => 'CAST('.$value[0].' AS text)',
        };
    }

    private function lower(array $value): string
    {
        return $value[1] === 'number' ? 'CAST('.$value[0].' AS text)' : 'lower('.$this->text($value).')';
    }

    private function bool(array $value): string
    {
        return $value[1] === 'bool' ? $value[0] : self::truthy($value[0], $value[1]);
    }

    private static function truthy(string $sql, string $type): string
    {
        return match ($type) {
            'number' => '('.$sql.' <> 0)',
            'null' => 'FALSE',
            'text' => "(coalesce(".$sql.", '') NOT IN ('', '0'))",
            default => '('.$sql.' IS NOT NULL)',
        };
    }

    /**
     * A string as an SQL literal. The database keeps standard strings (backslashes are plain characters), so doubling the
     * quotes is the whole escape; NUL bytes cannot be stored and are dropped.
     */
    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", str_replace("\0", '', $value))."'";
    }

    // ---- Tokens ----

    private function peek(): ?array
    {
        return $this->tokens[$this->at] ?? null;
    }

    private function accept(string $kind, string $text): bool
    {
        $token = $this->peek();
        if ($token !== null && $token[0] === $kind && strtoupper($token[1]) === $text) {
            $this->at++;

            return true;
        }

        return false;
    }

    private function expect(string $kind, string $text): void
    {
        if (! $this->accept($kind, $text)) {
            $this->fail('"'.$text.'" expected');
        }
    }

    private function indexOf(int $position): int
    {
        foreach ($this->tokens as $index => $token) {
            if ($token[2] === $position) {
                return $index;
            }
        }

        return $this->at;
    }

    private function fail(string $message): never
    {
        $token = $this->peek();
        throw new InvalidArgumentException($message.($token !== null ? ' at character '.($token[2] + 1).'.' : ' at the end.'));
    }
}
