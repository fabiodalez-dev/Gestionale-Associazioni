<?php

use App\Http\Controllers\Admin\IntegritaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: integrità dei dati (issue #67)
|--------------------------------------------------------------------------
|
| Anomalie dell'associazione in sessione e riparazione delle riparabili.
| Accesso: super admin e admin dell'associazione (controllo nel controller).
|
*/

Route::middleware(['auth', 'tenant'])->prefix('integrita')->name('integrita.')->group(function (): void {
    Route::get('/', [IntegritaController::class, 'index'])->name('index');
    Route::post('/ripara', [IntegritaController::class, 'ripara'])->middleware('throttle:20,1')->name('ripara');
});
