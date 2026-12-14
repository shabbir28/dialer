<?php

declare(strict_types=1);

use App\Modules\QualityControl\QaReviewController;
use App\Modules\QualityControl\QcCodeController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}')->whereNumber('organization')->group(function (): void {
    Route::controller(QcCodeController::class)->prefix('qc-codes')->group(function (): void {
        Route::get('', 'index')->name('qc-codes.index');
        Route::post('', 'store')->name('qc-codes.store');
        Route::patch('{code}', 'update')->whereNumber('code')->name('qc-codes.update');
        Route::delete('{code}', 'destroy')->whereNumber('code')->name('qc-codes.destroy');
    });
    Route::controller(QaReviewController::class)->prefix('qa-reviews')->group(function (): void {
        Route::get('', 'index')->name('qa-reviews.index');
        Route::post('', 'store')->name('qa-reviews.store');
        Route::prefix('{review}')->whereNumber('review')->group(function (): void {
            Route::get('', 'show')->name('qa-reviews.show');
            Route::post('submit', 'submit')->name('qa-reviews.submit');
            Route::post('return', 'return')->name('qa-reviews.return');
            Route::post('approve', 'approve')->name('qa-reviews.approve');
            Route::post('note', 'note')->name('qa-reviews.note');
            Route::post('resolve', 'resolve')->name('qa-reviews.resolve');
        });
    });
});
