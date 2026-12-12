<?php

use App\Http\Controllers\Asd\AffiliazioneController;
use App\Http\Controllers\Asd\CarnetController;
use App\Http\Controllers\Asd\CertificatiMediciController;
use App\Http\Controllers\Asd\CorsoController;
use App\Http\Controllers\Asd\IscrizioneCorsoController;
use App\Http\Controllers\Asd\PianoAbbonamentoController;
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
| stagione, export, gestione dalla scheda del socio). Fase 3: corsi e
| centri estivi con lezioni e iscrizioni, piani di abbonamento, carnet di
| ingressi. Le fasi successive (istruttori) aggiungono qui le loro rotte,
| dentro lo stesso gruppo.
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

    // Corsi e centri estivi: lezioni (eventi con corso_id) e iscrizioni
    Route::get('/corsi', [CorsoController::class, 'index'])->name('corsi.index');
    Route::get('/corsi/create', [CorsoController::class, 'create'])->name('corsi.create');
    Route::post('/corsi', [CorsoController::class, 'store'])->name('corsi.store');
    Route::get('/corsi/{corso}', [CorsoController::class, 'show'])->name('corsi.show');
    Route::get('/corsi/{corso}/edit', [CorsoController::class, 'edit'])->name('corsi.edit');
    Route::put('/corsi/{corso}', [CorsoController::class, 'update'])->name('corsi.update');
    Route::delete('/corsi/{corso}', [CorsoController::class, 'destroy'])->name('corsi.destroy');
    Route::post('/corsi/{corso}/lezioni', [CorsoController::class, 'lezioni'])->name('corsi.lezioni.store');
    Route::put('/corsi/{corso}/iscrizioni/{iscrizione}', [IscrizioneCorsoController::class, 'update'])->name('corsi.iscrizioni.update');
    Route::delete('/corsi/{corso}/iscrizioni/{iscrizione}', [IscrizioneCorsoController::class, 'destroy'])->name('corsi.iscrizioni.destroy');
    Route::post('/soci/{socio}/iscrizioni-corso', [IscrizioneCorsoController::class, 'store'])->name('soci.iscrizioni-corso.store');

    // Piani di abbonamento (a periodo e carnet)
    Route::get('/piani-abbonamento', [PianoAbbonamentoController::class, 'index'])->name('piani-abbonamento.index');
    Route::post('/piani-abbonamento', [PianoAbbonamentoController::class, 'store'])->name('piani-abbonamento.store');
    Route::put('/piani-abbonamento/{piano}', [PianoAbbonamentoController::class, 'update'])->name('piani-abbonamento.update');
    Route::delete('/piani-abbonamento/{piano}', [PianoAbbonamentoController::class, 'destroy'])->name('piani-abbonamento.destroy');

    // Carnet di ingressi: acquisto dalla scheda del socio, movimenti, storno
    Route::get('/carnet', [CarnetController::class, 'index'])->name('carnet.index');
    Route::get('/carnet/{carnet}', [CarnetController::class, 'show'])->name('carnet.show');
    Route::post('/soci/{socio}/carnet', [CarnetController::class, 'store'])->name('soci.carnet.store');
    Route::post('/carnet/{carnet}/rettifica', [CarnetController::class, 'rettifica'])->name('carnet.rettifica');
    Route::post('/carnet/{carnet}/annulla', [CarnetController::class, 'annulla'])->name('carnet.annulla');
    Route::post('/carnet/{carnet}/movimenti/{movimento}/storno', [CarnetController::class, 'storno'])->name('carnet.storno');
});
