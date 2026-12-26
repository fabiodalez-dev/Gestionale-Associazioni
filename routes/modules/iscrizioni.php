<?php

use App\Http\Controllers\Iscrizioni\RichiestaIscrizioneController;
use App\Http\Controllers\Iscrizioni\RicorsoIscrizioneController;
use App\Http\Controllers\Iscrizioni\SedutaAmmissioneController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: iscrizioni (lato admin)
|--------------------------------------------------------------------------
|
| Gestione delle richieste di iscrizione socio inviate dal form pubblico
| /a/{slug}/iscriviti (docs/PIANO-ISCRIZIONI.md): lista pendenti + storico,
| approvazione (socio → Attivo, account collegato, tessera opzionale) e
| rifiuto con motivo obbligatorio. Autorizzazione granulare via
| RichiestaIscrizionePolicy (permessi soci.view / soci.update).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/richieste-iscrizione', [RichiestaIscrizioneController::class, 'index'])
        ->name('richieste-iscrizione.index');

    // Ammissione in una riunione del direttivo: candidati, voti, delibera, PDF per il verbale
    Route::post('/richieste-iscrizione/porta-in-seduta', [SedutaAmmissioneController::class, 'porta'])->name('richieste-iscrizione.seduta');
    Route::prefix('/riunioni/{riunione}/ammissioni')->group(function (): void {
        Route::get('/', [SedutaAmmissioneController::class, 'show'])->name('riunioni.ammissioni');
        Route::delete('candidati/{candidato}', [SedutaAmmissioneController::class, 'togli'])->whereUuid('candidato')->name('riunioni.ammissioni.togli');
        Route::post('delibera', [SedutaAmmissioneController::class, 'delibera'])->name('riunioni.ammissioni.delibera');
        Route::post('prosegui', [SedutaAmmissioneController::class, 'prosegui'])->name('riunioni.ammissioni.prosegui');
        Route::get('pdf', [SedutaAmmissioneController::class, 'pdf'])->name('riunioni.ammissioni.pdf');
        Route::post('verbale', [SedutaAmmissioneController::class, 'allega'])->name('riunioni.ammissioni.verbale');
    });

    // Domande presentate su carta (#260)
    Route::post('/richieste-iscrizione/cartacee', [RichiestaIscrizioneController::class, 'cartacee'])->name('richieste-iscrizione.cartacee');
    Route::delete('/richieste-iscrizione/{richiesta}/cartacea', [RichiestaIscrizioneController::class, 'togliCartacea'])->name('richieste-iscrizione.cartacee.togli');

    Route::post('/richieste-iscrizione/{richiesta}/approva', [RichiestaIscrizioneController::class, 'approva'])
        ->name('richieste-iscrizione.approva');
    Route::post('/richieste-iscrizione/{richiesta}/rifiuta', [RichiestaIscrizioneController::class, 'rifiuta'])
        ->name('richieste-iscrizione.rifiuta');
    Route::post('/richieste-iscrizione/{richiesta}/ricorso', [RicorsoIscrizioneController::class, 'ricevuto'])
        ->name('richieste-iscrizione.ricorso.ricevuto');
    Route::post('/richieste-iscrizione/{richiesta}/ricorso/odg', [RicorsoIscrizioneController::class, 'odg'])
        ->name('richieste-iscrizione.ricorso.odg');
    Route::post('/richieste-iscrizione/{richiesta}/ricorso/esito', [RicorsoIscrizioneController::class, 'esito'])
        ->name('richieste-iscrizione.ricorso.esito');
});

// Link nell'email di rifiuto: la firma dell'URL sostituisce il login
Route::prefix('ricorso-iscrizione/{richiesta}')->middleware(['signed', 'throttle:20,1'])->whereUuid('richiesta')->group(function (): void {
    Route::get('/', [RicorsoIscrizioneController::class, 'show'])->name('iscrizione.ricorso');
    Route::post('/', [RicorsoIscrizioneController::class, 'store'])->name('iscrizione.ricorso.invia');
});
