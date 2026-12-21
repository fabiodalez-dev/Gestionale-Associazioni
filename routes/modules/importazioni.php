<?php

use App\Http\Controllers\Importazioni\ImportazioneController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: storico importazioni (#55)
|--------------------------------------------------------------------------
|
| Elenco e dettaglio degli import da file (soci e aggiornamento soci), con
| il CSV delle righe scartate da correggere e reimportare. Stesso permesso
| degli import (SocioPolicy::create), verificato nel controller.
|
*/

Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::get('/importazioni', [ImportazioneController::class, 'index'])->name('importazioni.index');
    Route::get('/importazioni/{importazione}', [ImportazioneController::class, 'show'])->name('importazioni.show');
    Route::get('/importazioni/{importazione}/errori.csv', [ImportazioneController::class, 'erroriCsv'])->name('importazioni.errori-csv');
});
