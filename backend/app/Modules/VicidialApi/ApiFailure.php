<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

/** A refused API call. The message is the whole reply line, for example "ERROR: add_lead NOT ENOUGH ...". */
final class ApiFailure extends \RuntimeException
{
    public static function error(string $function, string $what, string $detail = ''): self
    {
        return new self('ERROR: '.$function.' '.$what.($detail === '' ? '' : ' - '.$detail));
    }
}
