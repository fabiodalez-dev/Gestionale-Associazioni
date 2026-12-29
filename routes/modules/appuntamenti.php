<?php

use App\Http\Controllers\Segreteria\AppuntamentoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Appuntamenti con la segreteria
|--------------------------------------------------------------------------
|
| Agenda e orari per lo staff, con i permessi segreteria.*. Le pagine da cui
| prenotano i soci sono in pagine-dei-soci.php.
|
*/

Route::middleware(['auth', 'tenant'])->prefix('appuntamenti')->name('appuntamenti.')->group(function (): void {
    Route::get('/', [AppuntamentoController::class, 'index'])->name('index');
    Route::put('/', [AppuntamentoController::class, 'impostazioni'])->name('impostazioni');
    Route::post('orari', [AppuntamentoController::class, 'salvaFascia'])->name('orari.store');
    Route::delete('orari/{fascia}', [AppuntamentoController::class, 'togliFascia'])->whereUuid('fascia')->name('orari.destroy');
    Route::post('{appuntamento}/annulla', [AppuntamentoController::class, 'annulla'])->whereUuid('appuntamento')->name('annulla');
});
