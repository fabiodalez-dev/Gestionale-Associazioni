<?php

use App\Http\Controllers\Istruttori\IstruttoreController;
use App\Http\Controllers\Istruttori\OreIstruttoreController;
use App\Http\Controllers\Istruttori\RiepilogoCompensiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: istruttori (#103, parte della #83)
|--------------------------------------------------------------------------
|
| Anagrafica degli istruttori e tecnici con tariffa oraria, registro delle
| ore e riepilogo dei compensi con avvisi sulle soglie annue ed export CSV.
| Autorizzazione: IstruttorePolicy (permessi istruttori.*). Solo per ASD e
| SSD (middleware modalita.sportiva, #116).
|
*/

Route::middleware(['auth', 'tenant', 'modalita.sportiva'])->prefix('istruttori')->name('istruttori.')->group(function () {
    // Rotte fisse prima di {istruttore}
    Route::get('/riepilogo', [RiepilogoCompensiController::class, 'index'])->name('riepilogo');
    Route::get('/riepilogo/esporta-csv', [RiepilogoCompensiController::class, 'esportaCsv'])->name('riepilogo.csv');
    Route::put('/soglie', [RiepilogoCompensiController::class, 'aggiornaSoglie'])->name('soglie.update');
    Route::get('/soci-search', [IstruttoreController::class, 'cercaSoci'])->name('cerca-soci');

    Route::get('/', [IstruttoreController::class, 'index'])->name('index');
    Route::get('/create', [IstruttoreController::class, 'create'])->name('create');
    Route::post('/', [IstruttoreController::class, 'store'])->name('store');
    Route::get('/{istruttore}', [IstruttoreController::class, 'show'])->name('show');
    Route::get('/{istruttore}/edit', [IstruttoreController::class, 'edit'])->name('edit');
    Route::put('/{istruttore}', [IstruttoreController::class, 'update'])->name('update');
    Route::delete('/{istruttore}', [IstruttoreController::class, 'destroy'])->name('destroy');

    // Registro delle ore
    Route::post('/{istruttore}/ore', [OreIstruttoreController::class, 'store'])->name('ore.store');
    Route::put('/{istruttore}/ore/{ore}', [OreIstruttoreController::class, 'update'])->name('ore.update');
    Route::delete('/{istruttore}/ore/{ore}', [OreIstruttoreController::class, 'destroy'])->name('ore.destroy');
});
