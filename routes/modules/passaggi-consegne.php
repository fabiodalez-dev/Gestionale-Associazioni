<?php

use App\Http\Controllers\Struttura\PassaggioConsegneController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Passaggi di consegne del direttivo
|--------------------------------------------------------------------------
|
| Governance: PassaggioConsegnePolicy (struttura.update, senza limiti di sede).
| L'ultimo giorno di accesso chiede anche assegnaRuoli sull'utente.
|
*/

Route::middleware(['auth', 'tenant'])->prefix('passaggi-consegne')->name('passaggi-consegne.')->group(function (): void {
    Route::get('/', [PassaggioConsegneController::class, 'index'])->name('index');
    Route::get('nuovo', [PassaggioConsegneController::class, 'create'])->name('create');
    Route::post('/', [PassaggioConsegneController::class, 'store'])->name('store');
    Route::get('{passaggio}', [PassaggioConsegneController::class, 'show'])->name('show');
    Route::delete('{passaggio}', [PassaggioConsegneController::class, 'destroy'])->name('destroy');
    Route::get('{passaggio}/pdf', [PassaggioConsegneController::class, 'pdf'])->name('pdf');
    Route::post('{passaggio}/aggiorna', [PassaggioConsegneController::class, 'aggiorna'])->name('aggiorna');
    Route::post('{passaggio}/voci', [PassaggioConsegneController::class, 'aggiungi'])->name('voci.store');
    Route::put('{passaggio}/voci/{voce}', [PassaggioConsegneController::class, 'segna'])->whereUuid('voce')->name('voci.update');
    Route::post('{passaggio}/passa', [PassaggioConsegneController::class, 'passa'])->name('passa');
    Route::post('{passaggio}/accesso', [PassaggioConsegneController::class, 'accesso'])->name('accesso');
    Route::post('{passaggio}/chiudi', [PassaggioConsegneController::class, 'chiudi'])->name('chiudi');
});
