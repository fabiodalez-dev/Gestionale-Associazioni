<?php

use App\Http\Controllers\AreaSoci\CorsiController as CorsiAreaSociController;
use App\Http\Controllers\AreaSoci\IstruttoreController as LezioniIstruttoreController;
use App\Http\Controllers\AreaSoci\SquadreController as SquadreAreaSociController;
use App\Http\Controllers\Asd\AffiliazioneController;
use App\Http\Controllers\Asd\CarnetController;
use App\Http\Controllers\Asd\CertificatiMediciController;
use App\Http\Controllers\Asd\CompensoController;
use App\Http\Controllers\Asd\ConvocazioneController;
use App\Http\Controllers\Asd\CorsoController;
use App\Http\Controllers\Asd\IscrizioneCorsoController;
use App\Http\Controllers\Asd\IstruttoreController;
use App\Http\Controllers\Asd\OreIstruttoriController;
use App\Http\Controllers\Asd\PaganteRicevutaController;
use App\Http\Controllers\Asd\PeriodoCorsoController;
use App\Http\Controllers\Asd\PianoAbbonamentoController;
use App\Http\Controllers\Asd\ServizioCorsoController;
use App\Http\Controllers\Asd\SquadraController;
use App\Http\Controllers\Asd\TesseramentoSportivoController;
use App\Http\Controllers\Economia\CategoriaMovimentoController;
use App\Http\Controllers\Economia\RiepilogoIvaController;
use App\Http\Controllers\Struttura\AsdController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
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
| ingressi. Fase 4: istruttori con corsi assegnati, ore, compensi e
| riepilogo annuale (modulo permessi istruttori). Fase 5: verifica dei
| certificati medici caricati dai moduli pubblici. Le fasi successive
| aggiungono qui le loro rotte, dentro lo stesso gruppo.
|
*/

Route::middleware(['auth', 'tenant', 'asd'])->group(function () {
    // Certificati medici: stato per socio (valido, in scadenza, scaduto, mancante, esente)
    Route::get('/certificati-medici', [CertificatiMediciController::class, 'index'])->name('certificati-medici.index');
    Route::get('/certificati-medici/export', [CertificatiMediciController::class, 'export'])->name('certificati-medici.export');
    // Fase 5: verifica dei certificati caricati dai moduli pubblici
    Route::post('/certificati-medici/{documento}/verifica', [CertificatiMediciController::class, 'verifica'])->name('certificati-medici.verifica');

    // Tesseramenti sportivi (federazioni ed enti di promozione) per stagione
    Route::get('/tesseramenti-sportivi', [TesseramentoSportivoController::class, 'index'])->name('tesseramenti-sportivi.index');
    Route::get('/tesseramenti-sportivi/export', [TesseramentoSportivoController::class, 'export'])->name('tesseramenti-sportivi.export');
    Route::post('/soci/{socio}/tesseramenti-sportivi', [TesseramentoSportivoController::class, 'store'])->name('soci.tesseramenti-sportivi.store');
    Route::put('/soci/{socio}/tesseramenti-sportivi/{tesseramento}', [TesseramentoSportivoController::class, 'update'])->name('soci.tesseramenti-sportivi.update');
    Route::delete('/soci/{socio}/tesseramenti-sportivi/{tesseramento}', [TesseramentoSportivoController::class, 'destroy'])->name('soci.tesseramenti-sportivi.destroy');

    // Squadre, convocazioni e gare
    Route::get('/squadre', [SquadraController::class, 'index'])->name('squadre.index');
    Route::post('/squadre', [SquadraController::class, 'store'])->name('squadre.store');
    Route::get('/squadre/{squadra}', [SquadraController::class, 'show'])->name('squadre.show');
    Route::put('/squadre/{squadra}', [SquadraController::class, 'update'])->name('squadre.update');
    Route::delete('/squadre/{squadra}', [SquadraController::class, 'destroy'])->name('squadre.destroy');
    Route::post('/squadre/{squadra}/membri', [SquadraController::class, 'aggiungi'])->name('squadre.membri.store');
    Route::put('/squadre/{squadra}/membri/{membro}', [SquadraController::class, 'modifica'])->name('squadre.membri.update');
    Route::delete('/squadre/{squadra}/membri/{membro}', [SquadraController::class, 'togli'])->name('squadre.membri.destroy');
    Route::post('/squadre/{squadra}/convocazioni', [ConvocazioneController::class, 'store'])->name('squadre.convocazioni.store');
    Route::get('/convocazioni/{convocazione}', [ConvocazioneController::class, 'show'])->name('convocazioni.show');
    Route::put('/convocazioni/{convocazione}', [ConvocazioneController::class, 'update'])->name('convocazioni.update');
    Route::post('/convocazioni/{convocazione}/annulla', [ConvocazioneController::class, 'annulla'])->name('convocazioni.annulla');
    Route::post('/convocazioni/{convocazione}/risultato', [ConvocazioneController::class, 'risultato'])->name('convocazioni.risultato');
    Route::post('/convocazioni/{convocazione}/convocati/{convocato}', [ConvocazioneController::class, 'risposta'])->name('convocazioni.risposta');
    Route::get('/convocazioni/{convocazione}/distinta/pdf', [ConvocazioneController::class, 'distinta'])->name('convocazioni.distinta');

    // Fisco della modalità (fase 6): ricevute, IVA, natura delle categorie
    Route::post('/configurazioni/asd/fisco', [AsdController::class, 'fisco'])->name('configurazioni.asd.fisco');

    // Codice fiscale di chi ha pagato, per la nota per la detrazione in attesa
    Route::get('/quote/{quota}/ricevuta/pagante', [PaganteRicevutaController::class, 'edit'])->name('quote.ricevuta.pagante');
    Route::put('/quote/{quota}/ricevuta/pagante', [PaganteRicevutaController::class, 'update'])->name('quote.ricevuta.pagante.update');
    // IVA della prima nota: categorie con natura, aliquota, esenzione e
    // detraibilità; riepilogo IVA per periodo (permessi economia.*)
    Route::get('/categorie-movimento', [CategoriaMovimentoController::class, 'index'])->name('categorie-movimento.index');
    Route::post('/categorie-movimento', [CategoriaMovimentoController::class, 'store'])->name('categorie-movimento.store');
    Route::put('/categorie-movimento/{categoria}', [CategoriaMovimentoController::class, 'update'])->name('categorie-movimento.update');
    Route::delete('/categorie-movimento/{categoria}', [CategoriaMovimentoController::class, 'destroy'])->name('categorie-movimento.destroy');
    Route::get('/riepilogo-iva', [RiepilogoIvaController::class, 'index'])->name('riepilogo-iva.index');
    // Passaggio al tesseramento a stagione: tessere dell'anno portate a fine stagione (fase 2)
    Route::post('/configurazioni/asd/prolunga-tessere', [AsdController::class, 'prolungaTessere'])->name('configurazioni.asd.prolunga-tessere');

    // Affiliazioni sportive (configurazione, solo amministratori)
    Route::post('/configurazioni/asd/affiliazioni', [AffiliazioneController::class, 'store'])->name('configurazioni.asd.affiliazioni.store');
    Route::put('/configurazioni/asd/affiliazioni/{affiliazione}', [AffiliazioneController::class, 'update'])->name('configurazioni.asd.affiliazioni.update');
    Route::delete('/configurazioni/asd/affiliazioni/{affiliazione}', [AffiliazioneController::class, 'destroy'])->name('configurazioni.asd.affiliazioni.destroy');

});

// Corsi, piani, carnet, docenti e compensi: con la modalità ASD/SSD o con
// «Corsi e laboratori» accesi dalla configurazione (middleware 'corsi')
Route::middleware(['auth', 'tenant', 'corsi'])->group(function () {
    // Corsi e centri estivi: lezioni (eventi con corso_id) e iscrizioni
    Route::get('/corsi', [CorsoController::class, 'index'])->name('corsi.index');
    Route::get('/corsi/create', [CorsoController::class, 'create'])->name('corsi.create');
    Route::post('/corsi', [CorsoController::class, 'store'])->name('corsi.store');
    Route::get('/corsi/{corso}', [CorsoController::class, 'show'])->name('corsi.show');
    Route::get('/corsi/{corso}/edit', [CorsoController::class, 'edit'])->name('corsi.edit');
    Route::put('/corsi/{corso}', [CorsoController::class, 'update'])->name('corsi.update');
    Route::delete('/corsi/{corso}', [CorsoController::class, 'destroy'])->name('corsi.destroy');
    Route::post('/corsi/{corso}/lezioni', [CorsoController::class, 'lezioni'])->name('corsi.lezioni.store');
    Route::put('/corsi/{corso}/lezioni/{lezione}/istruttore', [CorsoController::class, 'istruttoreLezione'])->name('corsi.lezioni.istruttore');
    Route::put('/corsi/{corso}/iscrizioni/{iscrizione}', [IscrizioneCorsoController::class, 'update'])->name('corsi.iscrizioni.update');
    Route::delete('/corsi/{corso}/iscrizioni/{iscrizione}', [IscrizioneCorsoController::class, 'destroy'])->name('corsi.iscrizioni.destroy');
    // Servizi opzionali del corso (fase 7): mensa, pre/post orario, trasporto…
    Route::post('/corsi/{corso}/servizi', [ServizioCorsoController::class, 'store'])->name('corsi.servizi.store');
    Route::put('/corsi/{corso}/servizi/{servizio}', [ServizioCorsoController::class, 'update'])->name('corsi.servizi.update');
    Route::delete('/corsi/{corso}/servizi/{servizio}', [ServizioCorsoController::class, 'destroy'])->name('corsi.servizi.destroy');
    // Periodi datati dei centri estivi: settimane o turni con prezzo e posti
    Route::post('/corsi/{corso}/periodi', [PeriodoCorsoController::class, 'store'])->name('corsi.periodi.store');
    Route::put('/corsi/{corso}/periodi/{periodo}', [PeriodoCorsoController::class, 'update'])->name('corsi.periodi.update');
    Route::delete('/corsi/{corso}/periodi/{periodo}', [PeriodoCorsoController::class, 'destroy'])->name('corsi.periodi.destroy');
    Route::put('/corsi/{corso}/iscrizioni/{iscrizione}/periodi', [IscrizioneCorsoController::class, 'periodi'])->name('corsi.iscrizioni.periodi');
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

    // Istruttori (fase 4): anagrafica, corsi assegnati, ore e compensi
    Route::get('/istruttori', [IstruttoreController::class, 'index'])->name('istruttori.index');
    Route::get('/istruttori/create', [IstruttoreController::class, 'create'])->name('istruttori.create');
    Route::post('/istruttori', [IstruttoreController::class, 'store'])->name('istruttori.store');
    Route::get('/istruttori/{istruttore}', [IstruttoreController::class, 'show'])->name('istruttori.show');
    Route::get('/istruttori/{istruttore}/edit', [IstruttoreController::class, 'edit'])->name('istruttori.edit');
    Route::put('/istruttori/{istruttore}', [IstruttoreController::class, 'update'])->name('istruttori.update');
    Route::delete('/istruttori/{istruttore}', [IstruttoreController::class, 'destroy'])->name('istruttori.destroy');
    Route::put('/istruttori/{istruttore}/schede-minori', [IstruttoreController::class, 'schedeMinori'])->name('istruttori.schede-minori');
    Route::post('/istruttori/{istruttore}/corsi', [IstruttoreController::class, 'assegna'])->name('istruttori.corsi.store');
    Route::put('/istruttori/{istruttore}/corsi/{assegnazione}', [IstruttoreController::class, 'aggiornaAssegnazione'])->name('istruttori.corsi.update');
    Route::delete('/istruttori/{istruttore}/corsi/{assegnazione}', [IstruttoreController::class, 'rimuoviAssegnazione'])->name('istruttori.corsi.destroy');
    Route::post('/istruttori/{istruttore}/ore/lezioni', [OreIstruttoriController::class, 'registraLezioni'])->name('istruttori.ore.lezioni');
    Route::post('/istruttori/{istruttore}/ore', [OreIstruttoriController::class, 'store'])->name('istruttori.ore.store');
    Route::put('/istruttori/{istruttore}/ore/{ora}', [OreIstruttoriController::class, 'update'])->name('istruttori.ore.update');
    Route::delete('/istruttori/{istruttore}/ore/{ora}', [OreIstruttoriController::class, 'destroy'])->name('istruttori.ore.destroy');
    Route::post('/istruttori/{istruttore}/proposte/{proposta}', [OreIstruttoriController::class, 'valutaProposta'])->name('istruttori.proposte.valuta');
    Route::post('/istruttori/{istruttore}/compensi', [CompensoController::class, 'store'])->name('istruttori.compensi.store');

    // Compensi: riepilogo per anno solare con le soglie, export, pagamento
    Route::get('/compensi-istruttori', [CompensoController::class, 'index'])->name('compensi-istruttori.index');
    Route::get('/compensi-istruttori/export', [CompensoController::class, 'export'])->name('compensi-istruttori.export');
    Route::get('/compensi-istruttori/{compenso}', [CompensoController::class, 'show'])->name('compensi-istruttori.show');
    Route::delete('/compensi-istruttori/{compenso}', [CompensoController::class, 'destroy'])->name('compensi-istruttori.destroy');
    Route::post('/compensi-istruttori/{compenso}/pagamento', [CompensoController::class, 'paga'])->name('compensi-istruttori.pagamento');
    Route::delete('/compensi-istruttori/{compenso}/pagamento', [CompensoController::class, 'annullaPagamento'])->name('compensi-istruttori.pagamento.destroy');
});

// Area soci: corsi aperti e, per chi insegna, «I miei corsi»
Route::prefix('area-soci')->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function (): void {
        Route::get('/corsi', [CorsiAreaSociController::class, 'index'])->name('corsi');
        Route::get('/corsi/{corso}', [CorsiAreaSociController::class, 'show'])->whereUuid('corso')->name('corsi.show');
        Route::post('/corsi/{corso}', [CorsiAreaSociController::class, 'store'])->whereUuid('corso')->middleware('throttle:10,1')->name('corsi.iscrivi');
        Route::get('/lezioni', [LezioniIstruttoreController::class, 'index'])->name('lezioni');
        Route::get('/lezioni/{lezione}', [LezioniIstruttoreController::class, 'show'])->whereUuid('lezione')->name('lezioni.show');
        Route::post('/lezioni/{lezione}', [LezioniIstruttoreController::class, 'appello'])->whereUuid('lezione')->middleware('throttle:30,1')->name('lezioni.appello');
        Route::get('/lezioni/{lezione}/foto/{socio}', [LezioniIstruttoreController::class, 'foto'])->whereUuid(['lezione', 'socio'])->name('lezioni.foto');
        Route::get('/lezioni/{lezione}/minori/{socio}', [LezioniIstruttoreController::class, 'minore'])->whereUuid(['lezione', 'socio'])->name('lezioni.minore');
        Route::post('/lezioni/{lezione}/minori/{socio}', [LezioniIstruttoreController::class, 'movimento'])->whereUuid(['lezione', 'socio'])->middleware('throttle:60,1')->name('lezioni.minore.movimento');
        // Convocazioni alle gare: risposta dell'atleta e, per lo staff, gestione
        Route::get('/squadre', [SquadreAreaSociController::class, 'index'])->name('squadre');
        Route::post('/convocati/{convocato}', [SquadreAreaSociController::class, 'rispondi'])->whereUuid('convocato')->middleware('throttle:30,1')->name('squadre.rispondi');
        Route::get('/squadre/{squadra}', [SquadreAreaSociController::class, 'show'])->whereUuid('squadra')->name('squadre.show');
        Route::post('/squadre/{squadra}', [SquadreAreaSociController::class, 'store'])->whereUuid('squadra')->middleware('throttle:10,1')->name('squadre.store');
        Route::get('/convocazioni/{convocazione}', [SquadreAreaSociController::class, 'convocazione'])->whereUuid('convocazione')->name('convocazioni.show');
        Route::put('/convocazioni/{convocazione}', [SquadreAreaSociController::class, 'update'])->whereUuid('convocazione')->middleware('throttle:10,1')->name('convocazioni.update');
        Route::post('/convocazioni/{convocazione}/annulla', [SquadreAreaSociController::class, 'annulla'])->whereUuid('convocazione')->middleware('throttle:10,1')->name('convocazioni.annulla');
        Route::post('/convocazioni/{convocazione}/risultato', [SquadreAreaSociController::class, 'risultato'])->whereUuid('convocazione')->middleware('throttle:10,1')->name('convocazioni.risultato');
        Route::post('/convocazioni/{convocazione}/convocati/{convocato}', [SquadreAreaSociController::class, 'risposta'])->whereUuid(['convocazione', 'convocato'])->middleware('throttle:60,1')->name('convocazioni.risposta');
        Route::get('/convocazioni/{convocazione}/distinta/pdf', [SquadreAreaSociController::class, 'distinta'])->whereUuid('convocazione')->middleware('throttle:20,1')->name('convocazioni.distinta');
        Route::post('/ore', [LezioniIstruttoreController::class, 'proponi'])->middleware('throttle:20,1')->name('ore.store');
    });
