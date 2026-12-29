<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

/** One authenticated API call: who is calling, for which organization, and the request parameters. */
final class ApiCall
{
    /** @param array<string, string> $params */
    public function __construct(public readonly ApiCredential $caller, public readonly string $function, public readonly array $params, public readonly string $ip) {}

    public function organization(): int
    {
        return (int) $this->caller->organization_id;
    }

    public function has(string $name): bool
    {
        return isset($this->params[$name]) && $this->params[$name] !== '';
    }

    public function get(string $name, string $default = ''): string
    {
        return $this->has($name) ? $this->params[$name] : $default;
    }

    /** A required parameter: its absence is an ERROR reply naming the parameter. */
    public function need(string $name, int $min = 1, int $max = 255): string
    {
        $value = $this->get($name);
        if (strlen($value) < $min || strlen($value) > $max) {
            throw ApiFailure::error($this->function, strtoupper($name).' IS MISSING OR NOT '.$min.'-'.$max.' CHARACTERS', $this->caller->username.'|'.$value);
        }

        return $value;
    }

    public function yes(string $name, bool $default = false): bool
    {
        return $this->has($name) ? in_array(strtoupper($this->get($name)), ['Y', 'YES', '1'], true) : $default;
    }

    public function fail(string $what, string $detail = ''): ApiFailure
    {
        return ApiFailure::error($this->function, $what, $detail);
    }

    public function done(string $what, string $detail = ''): string
    {
        return 'SUCCESS: '.$this->function.' '.$what.($detail === '' ? '' : ' - '.$detail);
    }
}
