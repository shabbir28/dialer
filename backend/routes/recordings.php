<?php

declare(strict_types=1);

use App\Modules\Recordings\RecordingController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}')->whereNumber('organization')->controller(RecordingController::class)->group(function (): void {
    Route::get('recordings','index');
    Route::post('recordings','store');
    Route::get('qa-templates','templates');
    Route::post('qa-templates','newTemplate');
    Route::prefix('recordings/{recording}')->whereNumber('recording')->group(function (): void {
        Route::post('grants','grant');
        Route::post('playback','play');
        Route::get('evaluations','evaluations');
        Route::post('evaluations','assess');
    });
});
