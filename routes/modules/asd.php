<?php

use App\Http\Controllers\Asd\CertificatiMediciController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: asd (modalità ASD/SSD, issue #83)
|--------------------------------------------------------------------------
|
| Pagine per associazioni e società sportive dilettantistiche, raggiungibili
| solo se l'associazione ha attivato la modalità (middleware 'asd', 404
| altrimenti) e raccolte nel gruppo "Sport" della sidebar. La modalità si
| accende dalla configurazione (POST /configurazioni/asd, modulo struttura).
|
| Fase 1: elenco dei certificati medici con export CSV. Le fasi successive
| (tesseramenti sportivi, corsi e carnet, istruttori) aggiungono qui le loro
| rotte, dentro lo stesso gruppo.
|
*/

Route::middleware(['auth', 'tenant', 'asd'])->group(function () {
    // Certificati medici: stato per socio (valido, in scadenza, scaduto, mancante, esente)
    Route::get('/certificati-medici', [CertificatiMediciController::class, 'index'])->name('certificati-medici.index');
    Route::get('/certificati-medici/export', [CertificatiMediciController::class, 'export'])->name('certificati-medici.export');
});
