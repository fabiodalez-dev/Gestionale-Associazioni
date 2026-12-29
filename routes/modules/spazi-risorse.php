<?php

use App\Http\Controllers\AreaSoci\SpaziController as SpaziAreaSociController;
use App\Http\Controllers\SpaziRisorse\AttrezzaturaController;
use App\Http\Controllers\SpaziRisorse\ControlloAttrezzaturaController;
use App\Http\Controllers\SpaziRisorse\MezzoController;
use App\Http\Controllers\SpaziRisorse\PrenotazioneSpazioController;
use App\Http\Controllers\SpaziRisorse\PrestitoAttrezzaturaController;
use App\Http\Controllers\SpaziRisorse\RevisioneInventarioController;
use App\Http\Controllers\SpaziRisorse\RichiestaPrestitoController;
use App\Http\Controllers\SpaziRisorse\SpazioController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use App\Http\Middleware\ScannerSecurityHeaders;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Spatie\Csp\AddCspHeaders;

/*
|--------------------------------------------------------------------------
| Modulo: spazi-risorse (sezione B del piano "Organizzazione 3", f.7–f.11)
|--------------------------------------------------------------------------
|
| f.7  Spazi: anagrafica sale/locali (CRUD), collegabili a sede.
| f.8  Prenotazioni spazi interne: rilevazione conflitti di overlap +
|      vista calendario settimanale per spazio + lista.
| f.9  Inventario attrezzature: CRUD con ricerca e filtro stato.
| f.10 Prestiti attrezzature ai soci: disponibilità calcolata, blocco se
|      non disponibile, registra restituzione, storico nella scheda socio.
| #64  Revisione inventariale: snapshot congelato, conta con fotocamera,
|      lettore USB o file, report PDF/CSV, chiusura con pezzi persi.
| f.11 Il select "spazio" sul form evento e il warning conflitti non
|      bloccante vivono nel modulo eventi (EventoController/EventoRequest).
|
| Permessi: famiglia eventi.* (Regole operative del piano). Le rotte
| compaiono in sidebar tramite i nomi attesi (spazi.*, attrezzature.*,
| prestiti.*) già predisposti da Fondamenta ($nav tollerante).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    // ---- f.7 Spazi (CRUD) ----
    Route::get('/spazi', [SpazioController::class, 'index'])->name('spazi.index');
    Route::post('/spazi', [SpazioController::class, 'store'])->name('spazi.store');
    Route::put('/spazi/{spazio}', [SpazioController::class, 'update'])
        ->whereUuid('spazio')->name('spazi.update');
    Route::delete('/spazi/{spazio}', [SpazioController::class, 'destroy'])
        ->whereUuid('spazio')->name('spazi.destroy');

    // ---- f.8 Prenotazioni spazi (calendario settimanale + lista + conflitti) ----
    Route::get('/spazi/prenotazioni', [PrenotazioneSpazioController::class, 'index'])
        ->name('spazi.prenotazioni.index');
    Route::post('/spazi/prenotazioni', [PrenotazioneSpazioController::class, 'store'])
        ->name('spazi.prenotazioni.store');
    Route::put('/spazi/prenotazioni/{prenotazione}', [PrenotazioneSpazioController::class, 'update'])
        ->whereUuid('prenotazione')->name('spazi.prenotazioni.update');
    Route::delete('/spazi/prenotazioni/{prenotazione}', [PrenotazioneSpazioController::class, 'destroy'])
        ->whereUuid('prenotazione')->name('spazi.prenotazioni.destroy');
    // Richieste dei soci da approvare
    Route::put('/spazi/prenotazioni/{prenotazione}/richiesta', [PrenotazioneSpazioController::class, 'valuta'])
        ->whereUuid('prenotazione')->name('spazi.prenotazioni.valuta');
    Route::put('/spazi/prenotazioni/{prenotazione}/rimborsata', [PrenotazioneSpazioController::class, 'rimborsata'])
        ->whereUuid('prenotazione')->name('spazi.prenotazioni.rimborsata');

    // ---- f.9 Inventario attrezzature (CRUD + ricerca) ----
    Route::get('/attrezzature', [AttrezzaturaController::class, 'index'])->name('attrezzature.index');
    Route::post('/attrezzature', [AttrezzaturaController::class, 'store'])->name('attrezzature.store');
    // #65 Etichette adesive (Code 128 + QR) e scheda aperta dal QR
    Route::post('/attrezzature/etichette', [AttrezzaturaController::class, 'etichette'])
        ->name('attrezzature.etichette');
    Route::get('/attrezzature/{attrezzatura}', [AttrezzaturaController::class, 'show'])
        ->whereUuid('attrezzatura')->name('attrezzature.show');
    Route::get('/attrezzature/{attrezzatura}/foto', [AttrezzaturaController::class, 'foto'])->whereUuid('attrezzatura')->name('attrezzature.foto');
    Route::post('/attrezzature/{attrezzatura}/foto', [AttrezzaturaController::class, 'salvaFoto'])->whereUuid('attrezzatura')->name('attrezzature.foto.store');
    Route::delete('/attrezzature/{attrezzatura}/foto', [AttrezzaturaController::class, 'togliFoto'])->whereUuid('attrezzatura')->name('attrezzature.foto.destroy');
    Route::put('/attrezzature/{attrezzatura}', [AttrezzaturaController::class, 'update'])
        ->whereUuid('attrezzatura')->name('attrezzature.update');
    Route::delete('/attrezzature/{attrezzatura}', [AttrezzaturaController::class, 'destroy'])
        ->whereUuid('attrezzatura')->name('attrezzature.destroy');

    // ---- Controlli periodici e interventi ----
    Route::post('/attrezzature/{attrezzatura}/controlli', [ControlloAttrezzaturaController::class, 'store'])
        ->whereUuid('attrezzatura')->name('attrezzature.controlli.store');
    Route::put('/attrezzature/controlli/{controllo}', [ControlloAttrezzaturaController::class, 'update'])
        ->whereUuid('controllo')->name('attrezzature.controlli.update');
    Route::delete('/attrezzature/controlli/{controllo}', [ControlloAttrezzaturaController::class, 'destroy'])
        ->whereUuid('controllo')->name('attrezzature.controlli.destroy');
    Route::post('/attrezzature/{attrezzatura}/interventi', [ControlloAttrezzaturaController::class, 'registra'])
        ->whereUuid('attrezzatura')->name('attrezzature.interventi.store');
    Route::post('/attrezzature/interventi/{intervento}/prima-nota', [ControlloAttrezzaturaController::class, 'uscita'])
        ->whereUuid('intervento')->name('attrezzature.interventi.uscita');
    Route::delete('/attrezzature/interventi/{intervento}', [ControlloAttrezzaturaController::class, 'elimina'])
        ->whereUuid('intervento')->name('attrezzature.interventi.destroy');

    // ---- Mezzi e fogli di viaggio ----
    Route::get('/mezzi', [MezzoController::class, 'index'])->name('mezzi.index');
    Route::get('/mezzi/{attrezzatura}', [MezzoController::class, 'show'])
        ->whereUuid('attrezzatura')->name('mezzi.show');
    Route::put('/mezzi/{attrezzatura}', [MezzoController::class, 'update'])
        ->whereUuid('attrezzatura')->name('mezzi.update');
    Route::post('/mezzi/{attrezzatura}/viaggi', [MezzoController::class, 'parte'])
        ->whereUuid('attrezzatura')->name('mezzi.parte');
    Route::put('/mezzi/viaggi/{viaggio}/rientro', [MezzoController::class, 'rientra'])
        ->whereUuid('viaggio')->name('mezzi.rientra');
    Route::delete('/mezzi/viaggi/{viaggio}', [MezzoController::class, 'elimina'])
        ->whereUuid('viaggio')->name('mezzi.viaggi.destroy');

    // ---- #64 Revisione inventariale ----
    Route::get('/inventario/revisioni', [RevisioneInventarioController::class, 'index'])
        ->name('revisioni-inventario.index');
    Route::get('/inventario/revisioni/nuova', [RevisioneInventarioController::class, 'create'])
        ->name('revisioni-inventario.create');
    Route::post('/inventario/revisioni', [RevisioneInventarioController::class, 'store'])
        ->name('revisioni-inventario.store');
    // Pagina di conta con fotocamera: header di sicurezza dello scanner
    Route::get('/inventario/revisioni/{revisione}', [RevisioneInventarioController::class, 'show'])
        ->whereUuid('revisione')
        ->withoutMiddleware([SecurityHeaders::class, AddCspHeaders::class])
        ->middleware(ScannerSecurityHeaders::class)
        ->name('revisioni-inventario.show');
    Route::post('/inventario/revisioni/{revisione}/letture', [RevisioneInventarioController::class, 'lettura'])
        ->whereUuid('revisione')->middleware('throttle:240,1')->name('revisioni-inventario.letture');
    Route::post('/inventario/revisioni/{revisione}/importa', [RevisioneInventarioController::class, 'importa'])
        ->whereUuid('revisione')->middleware('throttle:20,1')->name('revisioni-inventario.importa');
    Route::get('/inventario/revisioni/{revisione}/report.pdf', [RevisioneInventarioController::class, 'reportPdf'])
        ->whereUuid('revisione')->name('revisioni-inventario.report-pdf');
    Route::get('/inventario/revisioni/{revisione}/report.csv', [RevisioneInventarioController::class, 'reportCsv'])
        ->whereUuid('revisione')->name('revisioni-inventario.report-csv');
    Route::post('/inventario/revisioni/{revisione}/chiudi', [RevisioneInventarioController::class, 'chiudi'])
        ->whereUuid('revisione')->name('revisioni-inventario.chiudi');

    // ---- f.10 Prestiti attrezzature (disponibilità, restituzione, storico) ----
    Route::get('/prestiti', [PrestitoAttrezzaturaController::class, 'index'])->name('prestiti.index');
    Route::get('/prestiti/richieste', [RichiestaPrestitoController::class, 'index'])->name('prestiti.richieste.index');
    Route::put('/prestiti/richieste', [RichiestaPrestitoController::class, 'impostazioni'])->name('prestiti.richieste.impostazioni');
    Route::post('/prestiti/richieste/{richiesta}/approva', [RichiestaPrestitoController::class, 'approva'])->whereUuid('richiesta')->name('prestiti.richieste.approva');
    Route::post('/prestiti/richieste/{richiesta}/rifiuta', [RichiestaPrestitoController::class, 'rifiuta'])->whereUuid('richiesta')->name('prestiti.richieste.rifiuta');
    Route::post('/prestiti/richieste/{richiesta}/consegna', [RichiestaPrestitoController::class, 'consegna'])->whereUuid('richiesta')->name('prestiti.richieste.consegna');
    Route::post('/prestiti', [PrestitoAttrezzaturaController::class, 'store'])->name('prestiti.store');
    Route::post('/prestiti/{prestito}/restituisci', [PrestitoAttrezzaturaController::class, 'restituisci'])
        ->whereUuid('prestito')->name('prestiti.restituisci');
    // Proroga: la nuova data slitta al primo giorno aperto della sede (#37)
    Route::post('/prestiti/{prestito}/proroga', [PrestitoAttrezzaturaController::class, 'proroga'])
        ->whereUuid('prestito')->name('prestiti.proroga');
    Route::delete('/prestiti/{prestito}', [PrestitoAttrezzaturaController::class, 'destroy'])
        ->whereUuid('prestito')->name('prestiti.destroy');
});

// ---- Area soci: spazi prenotabili ----
Route::prefix('area-soci')->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function (): void {
        Route::get('/spazi', [SpaziAreaSociController::class, 'index'])->name('spazi');
        Route::get('/spazi/{spazio}', [SpaziAreaSociController::class, 'show'])->whereUuid('spazio')->name('spazi.show');
        Route::post('/spazi/{spazio}', [SpaziAreaSociController::class, 'store'])->whereUuid('spazio')->middleware('throttle:10,1')->name('spazi.prenota');
        Route::delete('/spazi/prenotazioni/{prenotazione}', [SpaziAreaSociController::class, 'annulla'])->whereUuid('prenotazione')->name('spazi.annulla');
    });
