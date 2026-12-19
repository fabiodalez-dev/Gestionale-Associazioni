<?php

use App\Http\Controllers\CentriEstivi\CentroEstivoController;
use App\Http\Controllers\CentriEstivi\IscrizioneCentroEstivoController;
use App\Http\Controllers\CentriEstivi\ListinoCentroEstivoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: centri estivi (#112, parte della #83)
|--------------------------------------------------------------------------
|
| Centri estivi con periodi (date, posti, prezzo) e servizi opzionali,
| iscrizioni dei soci con il totale che diventa una quota, elenco degli
| iscritti per periodo ed export CSV.
| Autorizzazione: CentroEstivoPolicy (permessi centri_estivi.*).
|
*/

Route::middleware(['auth', 'tenant'])->prefix('centri-estivi')->name('centri-estivi.')->group(function () {
    // Rotte fisse prima di {centro}
    Route::get('/soci-search', [CentroEstivoController::class, 'cercaSoci'])->name('cerca-soci');

    Route::get('/', [CentroEstivoController::class, 'index'])->name('index');
    Route::get('/create', [CentroEstivoController::class, 'create'])->name('create');
    Route::post('/', [CentroEstivoController::class, 'store'])->name('store');
    Route::get('/{centro}', [CentroEstivoController::class, 'show'])->name('show');
    Route::get('/{centro}/edit', [CentroEstivoController::class, 'edit'])->name('edit');
    Route::put('/{centro}', [CentroEstivoController::class, 'update'])->name('update');
    Route::delete('/{centro}', [CentroEstivoController::class, 'destroy'])->name('destroy');

    // Listino: periodi e servizi
    Route::post('/{centro}/periodi', [ListinoCentroEstivoController::class, 'storePeriodo'])->name('periodi.store');
    Route::put('/{centro}/periodi/{periodo}', [ListinoCentroEstivoController::class, 'updatePeriodo'])->name('periodi.update');
    Route::delete('/{centro}/periodi/{periodo}', [ListinoCentroEstivoController::class, 'destroyPeriodo'])->name('periodi.destroy');
    Route::post('/{centro}/servizi', [ListinoCentroEstivoController::class, 'storeServizio'])->name('servizi.store');
    Route::put('/{centro}/servizi/{servizio}', [ListinoCentroEstivoController::class, 'updateServizio'])->name('servizi.update');
    Route::delete('/{centro}/servizi/{servizio}', [ListinoCentroEstivoController::class, 'destroyServizio'])->name('servizi.destroy');

    // Iscritti per periodo ed export
    Route::get('/{centro}/iscritti', [IscrizioneCentroEstivoController::class, 'iscritti'])->name('iscritti');
    Route::get('/{centro}/iscritti/esporta-csv', [IscrizioneCentroEstivoController::class, 'esportaCsv'])->name('iscritti.csv');

    // Iscrizioni
    Route::get('/{centro}/iscrizioni/create', [IscrizioneCentroEstivoController::class, 'create'])->name('iscrizioni.create');
    Route::post('/{centro}/iscrizioni', [IscrizioneCentroEstivoController::class, 'store'])->name('iscrizioni.store');
    Route::get('/{centro}/iscrizioni/{iscrizione}/edit', [IscrizioneCentroEstivoController::class, 'edit'])->name('iscrizioni.edit');
    Route::put('/{centro}/iscrizioni/{iscrizione}', [IscrizioneCentroEstivoController::class, 'update'])->name('iscrizioni.update');
    Route::post('/{centro}/iscrizioni/{iscrizione}/annulla', [IscrizioneCentroEstivoController::class, 'annulla'])->name('iscrizioni.annulla');
});
