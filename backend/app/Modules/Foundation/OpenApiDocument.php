<?php

declare(strict_types=1);

namespace App\Modules\Foundation;

use Illuminate\Filesystem\Filesystem;

final class OpenApiDocument
{
    public function __construct(private readonly Filesystem $files) {}

    public function contents(): string
    {
        return $this->files->get(resource_path('openapi/v1.json'));
    }
}
