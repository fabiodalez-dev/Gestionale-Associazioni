<?php

use App\Http\Controllers\Eventi\CambioEventoController;
use App\Http\Controllers\Eventi\CheckinPageController;
use App\Http\Controllers\Eventi\DatiPartecipantiController;
use App\Http\Controllers\Eventi\EventoController;
use App\Http\Controllers\Eventi\PartecipanteController;
use App\Http\Controllers\Eventi\PrenotazioneEventoController;
use App\Http\Controllers\Eventi\TariffaEventoController;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Spatie\Csp\AddCspHeaders;

/*
|--------------------------------------------------------------------------
| Modulo: eventi
|--------------------------------------------------------------------------
|
| 1. Area admin (auth + tenant): CRUD eventi, gestione partecipanti, export.
| 2. Pagina pubblica /checkin: SPA mobile per il check-in QR (nessuna sessione,
|    parla solo con l'API; header di sicurezza propri → esclusi quelli globali).
| 3. API REST /api/v1 degli eventi: in routes/modules/api/eventi.php,
|    caricato da routes/api.php nel gruppo `api` (niente sessione).
|
*/

// ---- Area amministrativa ----
Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/eventi', [EventoController::class, 'index'])->name('eventi.index');
    Route::post('/eventi', [EventoController::class, 'store'])->name('eventi.store');
    Route::put('/eventi/{evento}', [EventoController::class, 'update'])->name('eventi.update');
    Route::delete('/eventi/{evento}', [EventoController::class, 'destroy'])->name('eventi.destroy');

    // Tariffe ed extra
    // Annullo e rinvio: l'evento resta visibile con l'avviso
    Route::get('/eventi/{evento}/annulla-o-rinvia', [CambioEventoController::class, 'show'])->name('eventi.cambio.show');
    Route::post('/eventi/{evento}/annulla', [CambioEventoController::class, 'annulla'])->name('eventi.cambio.annulla');
    Route::post('/eventi/{evento}/rinvia', [CambioEventoController::class, 'rinvia'])->name('eventi.cambio.rinvia');

    Route::get('/eventi/{evento}/tariffe', [TariffaEventoController::class, 'index'])->name('eventi.tariffe.index');
    Route::post('/eventi/{evento}/tariffe', [TariffaEventoController::class, 'store'])->name('eventi.tariffe.store');
    Route::post('/eventi/{evento}/tariffe/copia', [TariffaEventoController::class, 'copia'])->name('eventi.tariffe.copia');
    Route::put('/eventi/{evento}/tariffe/{tariffa}', [TariffaEventoController::class, 'update'])->name('eventi.tariffe.update');
    Route::delete('/eventi/{evento}/tariffe/{tariffa}', [TariffaEventoController::class, 'destroy'])->name('eventi.tariffe.destroy');

    // Dati e presa visione chiesti a chi prenota dal sito
    Route::get('/eventi/{evento}/dati-partecipanti', [DatiPartecipantiController::class, 'show'])->name('eventi.dati-partecipanti.show');
    Route::put('/eventi/{evento}/dati-partecipanti', [DatiPartecipantiController::class, 'update'])->name('eventi.dati-partecipanti.update');
    Route::post('/eventi/{evento}/dati-partecipanti/copia', [DatiPartecipantiController::class, 'copia'])->name('eventi.dati-partecipanti.copia');
    Route::get('/eventi/{evento}/dati-partecipanti/export', [DatiPartecipantiController::class, 'export'])->name('eventi.dati-partecipanti.export');
    Route::get('/eventi/{evento}/dati-partecipanti/foglio.pdf', [DatiPartecipantiController::class, 'foglio'])->middleware('throttle:20,1')->name('eventi.dati-partecipanti.foglio');

    Route::get('/eventi/{evento}/partecipanti', [PartecipanteController::class, 'index'])
        ->name('eventi.partecipanti.index');
    Route::get('/eventi/{evento}/partecipanti/export', [PartecipanteController::class, 'export'])
        ->name('eventi.partecipanti.export');
    Route::post('/eventi/{evento}/partecipanti', [PartecipanteController::class, 'store'])
        ->name('eventi.partecipanti.store');
    Route::post('/eventi/{evento}/partecipanti/tutti', [PartecipanteController::class, 'storeAll'])
        ->name('eventi.partecipanti.storeAll');
    Route::put('/eventi/{evento}/partecipanti/{partecipante}', [PartecipanteController::class, 'update'])
        ->name('eventi.partecipanti.update');
    Route::delete('/eventi/{evento}/partecipanti/{partecipante}', [PartecipanteController::class, 'destroy'])
        ->name('eventi.partecipanti.destroy');

    // ---- Prenotazioni dal frontend pubblico (tab admin dell'evento) ----
    Route::get('/eventi/{evento}/prenotazioni', [PrenotazioneEventoController::class, 'index'])
        ->name('eventi.prenotazioni.index');
    Route::get('/eventi/{evento}/prenotazioni/nuova', [PrenotazioneEventoController::class, 'create'])
        ->name('eventi.prenotazioni.create');
    Route::post('/eventi/{evento}/prenotazioni', [PrenotazioneEventoController::class, 'store'])
        ->name('eventi.prenotazioni.store');
    Route::get('/eventi/{evento}/prenotazioni/export', [PrenotazioneEventoController::class, 'export'])
        ->name('eventi.prenotazioni.export');
    Route::post('/eventi/{evento}/prenotazioni/promuovi', [PrenotazioneEventoController::class, 'promuovi'])
        ->name('eventi.prenotazioni.promuovi');
    Route::post('/eventi/{evento}/prenotazioni/{prenotazione}/conferma-pagamento', [PrenotazioneEventoController::class, 'confermaPagamento'])
        ->name('eventi.prenotazioni.conferma-pagamento');
    Route::post('/eventi/{evento}/prenotazioni/{prenotazione}/approva', [PrenotazioneEventoController::class, 'approvaPrenotazione'])
        ->name('eventi.prenotazioni.approva');
    Route::post('/eventi/{evento}/prenotazioni/{prenotazione}/rifiuta', [PrenotazioneEventoController::class, 'rifiutaPrenotazione'])
        ->name('eventi.prenotazioni.rifiuta');
    Route::post('/eventi/{evento}/prenotazioni/{prenotazione}/annulla', [PrenotazioneEventoController::class, 'annulla'])
        ->name('eventi.prenotazioni.annulla');
    Route::post('/eventi/{evento}/prenotazioni/{prenotazione}/reinvia-biglietto', [PrenotazioneEventoController::class, 'reinviaBiglietto'])
        ->name('eventi.prenotazioni.reinvia');
});

// ---- Pagina pubblica check-in (senza login: usa l'API key) ----
Route::get('/checkin', CheckinPageController::class)
    ->withoutMiddleware([SecurityHeaders::class, AddCspHeaders::class])
    ->name('eventi.checkin');

// ---- API REST v1: in routes/modules/api/eventi.php (gruppo `api`, caricato da routes/api.php) ----
