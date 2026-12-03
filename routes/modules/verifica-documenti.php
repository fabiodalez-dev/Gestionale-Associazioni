<?php

use App\Http\Controllers\Verifica\VerificaDocumentoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: verifica-documenti (#77)
|--------------------------------------------------------------------------
|
| Verifica pubblica di ricevute e attestati di volontariato con il codice
| stampato (insieme al QR) sul PDF. GLOBALE: niente auth né tenant, rate
| limit per IP come verifica tessera e biglietto. La rotta NON è firmata:
| il codice (60 bit casuali) è la capability e deve potersi digitare a mano.
|
| - GET /verifica-documento/{codice?}: pagina, con il modulo di inserimento
|   se il codice manca;
| - GET /api/verifica-documento/{codice}: esito in JSON.
|
*/

Route::middleware(['throttle:30,1'])->group(function () {
    Route::get('/verifica-documento/{codice?}', [VerificaDocumentoController::class, 'show'])
        ->name('verifica-documento.show');
    Route::get('/api/verifica-documento/{codice}', [VerificaDocumentoController::class, 'json'])
        ->name('verifica-documento.json');
});
