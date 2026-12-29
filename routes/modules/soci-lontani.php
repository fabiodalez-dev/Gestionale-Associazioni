<?php

use App\Http\Controllers\EventiVita\SociLontaniController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Soci che non si vedono
|--------------------------------------------------------------------------
|
| Permessi: soci.view per l'elenco, soci.update per segnare chi è stato
| sentito, struttura.update per accenderlo (VitaSocialeSettings).
|
*/

Route::middleware(['auth', 'tenant'])->prefix('soci-lontani')->name('soci-lontani.')->group(function (): void {
    Route::get('/', [SociLontaniController::class, 'index'])->name('index');
    Route::put('/', [SociLontaniController::class, 'impostazioni'])->name('impostazioni');
    Route::post('contattati', [SociLontaniController::class, 'contattati'])->name('contattati');
});
