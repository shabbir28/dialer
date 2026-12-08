<?php

declare(strict_types=1);

namespace App\Modules\Voice;

final class AgiReply
{
    public function __construct(public readonly int $code, public readonly string $result = '', public readonly string $data = '') {}

    public static function parse(string $line): self
    {
        if (preg_match('/^(\d{3})[ -](?:result=(\S*))?(?: \((.*)\))?/', trim($line), $match) !== 1) {
            return new self(0);
        }

        return new self((int) $match[1], $match[2] ?? '', $match[3] ?? '');
    }

    public function ok(): bool
    {
        return $this->code === 200;
    }

    public function number(): int
    {
        return is_numeric($this->result) ? (int) $this->result : -1;
    }
}
