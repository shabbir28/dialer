<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class ProviderUnavailable extends ServiceUnavailableHttpException
{
    public function __construct()
    {
        parent::__construct(null, "The provider observation is unavailable.");
    }
}
