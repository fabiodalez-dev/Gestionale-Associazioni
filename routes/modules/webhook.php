<?php

use App\Http\Controllers\ApiV1\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: webhook in uscita
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->prefix('webhook-uscita')->name('webhook.')->group(function (): void {
    Route::get('/', [WebhookController::class, 'index'])->name('index');
    Route::post('/', [WebhookController::class, 'store'])->name('store');
    Route::get('/{webhook}', [WebhookController::class, 'show'])->name('show');
    Route::put('/{webhook}', [WebhookController::class, 'update'])->name('update');
    Route::delete('/{webhook}', [WebhookController::class, 'destroy'])->name('destroy');
    Route::post('/{webhook}/segreto', [WebhookController::class, 'segreto'])->name('segreto');
    Route::post('/{webhook}/prova', [WebhookController::class, 'prova'])->middleware('throttle:10,1')->name('prova');
    Route::post('/{webhook}/riprova-tutte', [WebhookController::class, 'riprovaTutte'])->middleware('throttle:5,1')->name('riprova-tutte');
    Route::post('/{webhook}/consegne/{consegna}', [WebhookController::class, 'riprova'])->middleware('throttle:10,1')->name('riprova');
});
