<?php

use App\Http\Controllers\Soci\EstrattoContoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: estratto conto del socio (issue #61)
|--------------------------------------------------------------------------
|
| Scheda "Estratto conto" nella scheda socio: storno manuale di una riga
| (permesso quote.update, motivo obbligatorio) ed export CSV.
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::post('/soci/{socio}/estratto-conto/{riga}/storno', [EstrattoContoController::class, 'storna'])
        ->name('soci.estratto-conto.storna');
    Route::get('/soci/{socio}/estratto-conto/export', [EstrattoContoController::class, 'export'])
        ->name('soci.estratto-conto.export');
});
