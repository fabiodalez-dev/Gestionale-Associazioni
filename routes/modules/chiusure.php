<?php

use App\Http\Controllers\Struttura\ChiusuraController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: calendario chiusure (#34)
|--------------------------------------------------------------------------
|
| Chiusure dell'associazione o di una sede, una volta o ogni anno, più le
| festività nazionali calcolate da regole (sola lettura). Lo usano le
| scadenze, le prenotazioni degli spazi e i prestiti delle attrezzature
| tramite App\Services\Calendario\CalendarioAperture.
|
| Permessi: famiglia struttura.* (ChiusuraPolicy).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/chiusure', [ChiusuraController::class, 'index'])->name('chiusure.index');
    Route::post('/chiusure', [ChiusuraController::class, 'store'])->name('chiusure.store');
    Route::put('/chiusure/{chiusura}', [ChiusuraController::class, 'update'])
        ->whereUuid('chiusura')->name('chiusure.update');
    Route::post('/chiusure/{chiusura}/sospendi', [ChiusuraController::class, 'sospendi'])
        ->whereUuid('chiusura')->name('chiusure.sospendi');
    Route::delete('/chiusure/{chiusura}', [ChiusuraController::class, 'destroy'])
        ->whereUuid('chiusura')->name('chiusure.destroy');
});
