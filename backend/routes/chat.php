<?php

declare(strict_types=1);

use App\Modules\Chat\ChatController;
use Illuminate\Support\Facades\Route;

Route::prefix('organizations/{organization}/chat')->whereNumber('organization')->group(function (): void {
    Route::get('conversations', [ChatController::class, 'index'])->name('chat.conversations.index');
    Route::post('conversations', [ChatController::class, 'store'])->name('chat.conversations.store');
    Route::get('conversations/{conversation}', [ChatController::class, 'show'])->whereNumber('conversation')->name('chat.conversations.show');
    Route::delete('conversations/{conversation}', [ChatController::class, 'destroy'])->whereNumber('conversation')->name('chat.conversations.destroy');
    Route::post('conversations/{conversation}/messages', [ChatController::class, 'send'])->whereNumber('conversation')->name('chat.messages.store');
    Route::post('actions/{action}/confirm', [ChatController::class, 'confirm'])->name('chat.actions.confirm');
    Route::post('actions/{action}/cancel', [ChatController::class, 'cancel'])->name('chat.actions.cancel');
});
