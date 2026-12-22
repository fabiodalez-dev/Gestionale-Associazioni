<?php

use App\Http\Controllers\ApiV1\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: webhook in uscita
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->prefix('webhook-uscita')->name('webhook.')->controller(WebhookController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('/{webhook}', 'show')->name('show');
    Route::put('/{webhook}', 'update')->name('update');
    Route::delete('/{webhook}', 'destroy')->name('destroy');
    Route::post('/{webhook}/segreto', 'segreto')->name('segreto');
    Route::post('/{webhook}/prova', 'prova')->middleware('throttle:10,1')->name('prova');
    Route::post('/{webhook}/consegne/{consegna}', 'riprova')->middleware('throttle:10,1')->name('riprova');
});
