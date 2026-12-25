<?php

use App\Http\Controllers\ApiV1\AzioneEsternaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: azioni esterne
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->prefix('azioni-esterne')->name('azioni-esterne.')->group(function (): void {
    Route::get('/', [AzioneEsternaController::class, 'index'])->name('index');
    Route::post('/', [AzioneEsternaController::class, 'store'])->name('store');
    Route::get('/esito/{chiamata}', [AzioneEsternaController::class, 'esito'])->name('esito');
    Route::get('/{azione}', [AzioneEsternaController::class, 'show'])->name('show');
    Route::put('/{azione}', [AzioneEsternaController::class, 'update'])->name('update');
    Route::delete('/{azione}', [AzioneEsternaController::class, 'destroy'])->name('destroy');
    Route::post('/{azione}/segreto', [AzioneEsternaController::class, 'segreto'])->name('segreto');
    Route::post('/{azione}/avvia', [AzioneEsternaController::class, 'avvia'])->middleware('throttle:20,1,azioni-esterne')->name('avvia');
});
