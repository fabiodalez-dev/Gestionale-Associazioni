<?php

use App\Http\Controllers\Corsi\CorsoController;
use App\Http\Controllers\Corsi\IscrizioneCorsoController;
use App\Http\Controllers\Corsi\PianoCorsoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: corsi (#111, parte della #83)
|--------------------------------------------------------------------------
|
| Corsi sportivi con stagione, istruttore, serie di eventi delle lezioni e
| posti; piani tariffari (mensile, trimestrale, stagionale, rateizzato);
| iscrizione e ritiro dei soci con la generazione delle quote.
| Autorizzazione: CorsoPolicy (permessi corsi.*).
|
*/

Route::middleware(['auth', 'tenant'])->prefix('corsi')->name('corsi.')->group(function () {
    // Rotte fisse prima di {corso}
    Route::get('/soci-search', [CorsoController::class, 'cercaSoci'])->name('cerca-soci');

    Route::get('/', [CorsoController::class, 'index'])->name('index');
    Route::get('/create', [CorsoController::class, 'create'])->name('create');
    Route::post('/', [CorsoController::class, 'store'])->name('store');
    Route::get('/{corso}', [CorsoController::class, 'show'])->name('show');
    Route::get('/{corso}/edit', [CorsoController::class, 'edit'])->name('edit');
    Route::put('/{corso}', [CorsoController::class, 'update'])->name('update');
    Route::delete('/{corso}', [CorsoController::class, 'destroy'])->name('destroy');
    Route::get('/{corso}/iscritti/esporta-csv', [CorsoController::class, 'esportaIscritti'])->name('iscritti.csv');

    // Piani tariffari
    Route::post('/{corso}/piani', [PianoCorsoController::class, 'store'])->name('piani.store');
    Route::put('/{corso}/piani/{piano}', [PianoCorsoController::class, 'update'])->name('piani.update');
    Route::delete('/{corso}/piani/{piano}', [PianoCorsoController::class, 'destroy'])->name('piani.destroy');

    // Iscrizioni
    Route::post('/{corso}/iscrizioni', [IscrizioneCorsoController::class, 'store'])->name('iscrizioni.store');
    Route::post('/{corso}/iscrizioni/{iscrizione}/ritiro', [IscrizioneCorsoController::class, 'ritiro'])->name('iscrizioni.ritiro');
});
