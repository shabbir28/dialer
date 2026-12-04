<?php

declare(strict_types=1);

use App\Modules\Provider\ProviderController;
use Illuminate\Support\Facades\Route;

Route::get("organizations/{organization}/provider", ProviderController::class)
    ->whereNumber("organization")
    ->name("provider.snapshot");
