<?php

use App\Http\Controllers\Soci\EstrattoContoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: estratto conto del socio (issue #61)
|--------------------------------------------------------------------------
|
| Scheda "Estratto conto" nella scheda socio: storno manuale di una riga
| (permesso quote.update, motivo obbligatorio), export CSV e ricevuta
| delle prenotazioni pagate degli eventi (permesso di vedere l'evento e
| le quote).
| La pagina dell'area soci è in 02-area-soci.php.
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::post('/soci/{socio}/estratto-conto/{riga}/storno', [EstrattoContoController::class, 'storna'])
        ->name('soci.estratto-conto.storna');
    Route::get('/soci/{socio}/estratto-conto/export', [EstrattoContoController::class, 'export'])
        ->name('soci.estratto-conto.export');
    Route::get('/prenotazioni/{prenotazione}/ricevuta', [EstrattoContoController::class, 'ricevutaPrenotazione'])
        ->whereUuid('prenotazione')
        ->name('prenotazioni.ricevuta');
});
