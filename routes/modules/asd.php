<?php

use App\Http\Controllers\Asd\AffiliazioneController;
use App\Http\Controllers\Asd\CertificatiMediciController;
use App\Http\Controllers\Asd\TesseramentoSportivoController;
use App\Http\Controllers\Struttura\AsdController;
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
| Fase 1: elenco dei certificati medici con export CSV. Fase 2: affiliazioni
| sportive (dalla configurazione) e tesseramenti sportivi (elenco per
| stagione, export, gestione dalla scheda del socio). Le fasi successive
| (corsi e carnet, istruttori) aggiungono qui le loro rotte, dentro lo
| stesso gruppo.
|
*/

Route::middleware(['auth', 'tenant', 'asd'])->group(function () {
    // Certificati medici: stato per socio (valido, in scadenza, scaduto, mancante, esente)
    Route::get('/certificati-medici', [CertificatiMediciController::class, 'index'])->name('certificati-medici.index');
    Route::get('/certificati-medici/export', [CertificatiMediciController::class, 'export'])->name('certificati-medici.export');

    // Tesseramenti sportivi (federazioni ed enti di promozione) per stagione
    Route::get('/tesseramenti-sportivi', [TesseramentoSportivoController::class, 'index'])->name('tesseramenti-sportivi.index');
    Route::get('/tesseramenti-sportivi/export', [TesseramentoSportivoController::class, 'export'])->name('tesseramenti-sportivi.export');
    Route::post('/soci/{socio}/tesseramenti-sportivi', [TesseramentoSportivoController::class, 'store'])->name('soci.tesseramenti-sportivi.store');
    Route::put('/soci/{socio}/tesseramenti-sportivi/{tesseramento}', [TesseramentoSportivoController::class, 'update'])->name('soci.tesseramenti-sportivi.update');
    Route::delete('/soci/{socio}/tesseramenti-sportivi/{tesseramento}', [TesseramentoSportivoController::class, 'destroy'])->name('soci.tesseramenti-sportivi.destroy');

    // Passaggio al tesseramento a stagione: tessere dell'anno portate a fine stagione (fase 2)
    Route::post('/configurazioni/asd/prolunga-tessere', [AsdController::class, 'prolungaTessere'])->name('configurazioni.asd.prolunga-tessere');

    // Affiliazioni sportive (configurazione, solo amministratori)
    Route::post('/configurazioni/asd/affiliazioni', [AffiliazioneController::class, 'store'])->name('configurazioni.asd.affiliazioni.store');
    Route::put('/configurazioni/asd/affiliazioni/{affiliazione}', [AffiliazioneController::class, 'update'])->name('configurazioni.asd.affiliazioni.update');
    Route::delete('/configurazioni/asd/affiliazioni/{affiliazione}', [AffiliazioneController::class, 'destroy'])->name('configurazioni.asd.affiliazioni.destroy');
});
