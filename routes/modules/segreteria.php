<?php

use App\Http\Controllers\Segreteria\RichiestaSegreteriaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Richieste dei soci alla segreteria
|--------------------------------------------------------------------------
|
| Governance: RichiestaSegreteriaPolicy, permessi segreteria.*. Le pagine da
| cui scrivono i soci sono in pagine-dei-soci.php.
|
*/

Route::middleware(['auth', 'tenant'])->prefix('segreteria')->name('segreteria.')->group(function (): void {
    Route::get('/', [RichiestaSegreteriaController::class, 'index'])->name('index');
    Route::put('/', [RichiestaSegreteriaController::class, 'impostazioni'])->name('impostazioni');
    Route::get('{richiesta}', [RichiestaSegreteriaController::class, 'show'])->name('show');
    Route::put('{richiesta}', [RichiestaSegreteriaController::class, 'update'])->name('update');
    Route::delete('{richiesta}', [RichiestaSegreteriaController::class, 'destroy'])->name('destroy');
    Route::post('{richiesta}/risposte', [RichiestaSegreteriaController::class, 'rispondi'])->name('rispondi');
    Route::get('{richiesta}/messaggi/{messaggio}/file', [RichiestaSegreteriaController::class, 'file'])->whereUuid('messaggio')->name('file');
});
