<?php

use App\Http\Controllers\EventiVita\CalendarioEventiController;
use App\Http\Controllers\EventiVita\CalendarioPersonaleController;
use App\Http\Controllers\EventiVita\CalendarioPubblicoController;
use App\Http\Controllers\EventiVita\EventoRicorrenteController;
use App\Http\Controllers\EventiVita\FeedbackEventoController;
use App\Http\Controllers\EventiVita\FeedbackPubblicoController;
use App\Http\Controllers\EventiVita\PresenzeController;
use App\Http\Controllers\EventiVita\SerieEventoController;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: eventi-vita (piano Vita sociale, sezione B — f.7–f.12)
|--------------------------------------------------------------------------
|
| 1. Area admin (auth + tenant): calendario mensile, eventi ricorrenti
|    (serie), presenze manuali + foglio presenze PDF, report feedback,
|    export .ics del singolo evento.
| 2. Mini-sito pubblico (/a/{slug}, RisolviTenantPubblico): calendario
|    mensile dei pubblicati, feed calendario.ics, .ics del singolo evento.
| 3. Form pubblico di feedback post-evento: GET e POST dal link FIRMATO
|    con scadenza dell'email (middleware signed), POST con throttle; il
|    token 64 hex è il capability token della prenotazione.
|
*/

// ---- Area amministrativa ----
Route::middleware(['auth', 'tenant'])->group(function (): void {
    // f.7 — calendario mensile admin + export ICS del singolo evento
    Route::get('/calendario-eventi', [CalendarioEventiController::class, 'index'])
        ->name('calendario-eventi.index');
    Route::get('/eventi/{evento}/evento.ics', [CalendarioEventiController::class, 'ics'])
        ->name('eventi.ics');

    // Issue #38 — calendario personale .ics dello staff: genera/rigenera/disattiva
    Route::get('/calendario-personale', [CalendarioPersonaleController::class, 'show'])
        ->name('calendario-personale.show');
    Route::post('/calendario-personale', [CalendarioPersonaleController::class, 'genera'])
        ->middleware('throttle:10,1')
        ->name('calendario-personale.genera');
    Route::delete('/calendario-personale', [CalendarioPersonaleController::class, 'revoca'])
        ->middleware('throttle:10,1')
        ->name('calendario-personale.revoca');

    // f.8 — eventi ricorrenti: creazione serie e gestione dell'intera serie
    Route::get('/eventi-ricorrenti/nuovo', [EventoRicorrenteController::class, 'create'])
        ->name('eventi-ricorrenti.create');
    Route::post('/eventi-ricorrenti', [EventoRicorrenteController::class, 'store'])
        ->name('eventi-ricorrenti.store');

    Route::get('/eventi/{evento}/serie', [SerieEventoController::class, 'show'])
        ->name('eventi.serie.show');
    Route::put('/eventi/{evento}/serie', [SerieEventoController::class, 'update'])
        ->name('eventi.serie.update');
    Route::delete('/eventi/{evento}/serie', [SerieEventoController::class, 'destroy'])
        ->name('eventi.serie.destroy');

    // f.9 — presenze manuali in blocco + foglio presenze PDF
    Route::get('/eventi/{evento}/presenze', [PresenzeController::class, 'index'])
        ->name('eventi.presenze.index');
    Route::post('/eventi/{evento}/presenze', [PresenzeController::class, 'store'])
        ->name('eventi.presenze.store');
    Route::get('/eventi/{evento}/foglio-presenze.pdf', [PresenzeController::class, 'foglio'])
        ->name('eventi.presenze.foglio');

    // f.11 — report feedback dell'evento
    Route::get('/eventi/{evento}/feedback', [FeedbackEventoController::class, 'index'])
        ->name('eventi.feedback.index');
});

// ---- Mini-sito pubblico (/a/{slug}) ----
Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class)
    ->group(function (): void {
        Route::get('/calendario', [CalendarioPubblicoController::class, 'show'])
            ->name('calendario');
        Route::get('/eventi/{evento}/evento.ics', [CalendarioPubblicoController::class, 'evento'])
            ->name('eventi.ics');
    });

// ---- Feed .ics pubblico: può restare aperto anche con il sito spento (#418), decide il controller ----
Route::get('/a/{associazione:slug}/calendario.ics', [CalendarioPubblicoController::class, 'feed'])
    ->middleware([RisolviTenantPubblico::class.':'.RisolviTenantPubblico::ANCHE_SPENTO, 'throttle:60,1,calendario-pubblico'])
    ->name('pubblico.calendario.ics');

// ---- Feed .ics personale (issue #38): fuori da auth, tenant dal token ----
Route::get('/calendario/{token}.ics', [CalendarioPersonaleController::class, 'feed'])
    ->middleware('throttle:60,1')
    ->where('token', '[a-f0-9]{64}')
    ->name('calendario-personale.feed');

// ---- Form pubblico di feedback post-evento (fuori dal contesto tenant) ----
Route::get('/feedback-eventi/{token}', [FeedbackPubblicoController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->where('token', '[a-f0-9]{64}')
    ->name('feedback-eventi.show');

// Anche il POST è firmato: la form invia l'URL completo (firma + scadenza)
// con cui è stata aperta, così un token noto non basta per compilare il feedback.
Route::post('/feedback-eventi/{token}', [FeedbackPubblicoController::class, 'store'])
    ->middleware(['signed', 'throttle:10,1'])
    ->where('token', '[a-f0-9]{64}')
    ->name('feedback-eventi.store');
