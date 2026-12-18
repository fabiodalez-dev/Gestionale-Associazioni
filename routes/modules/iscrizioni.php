<?php

use App\Http\Controllers\Iscrizioni\RichiestaIscrizioneController;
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
    Route::post('/richieste-iscrizione/{richiesta}/approva', [RichiestaIscrizioneController::class, 'approva'])
        ->name('richieste-iscrizione.approva');
    Route::post('/richieste-iscrizione/{richiesta}/rifiuta', [RichiestaIscrizioneController::class, 'rifiuta'])
        ->name('richieste-iscrizione.rifiuta');
    // Firma e certificato del modulo (issue #104): file dal disco privato,
    // mai un URL pubblico
    Route::get('/richieste-iscrizione/{richiesta}/firma', [RichiestaIscrizioneController::class, 'firma'])
        ->name('richieste-iscrizione.firma');
    Route::get('/richieste-iscrizione/{richiesta}/certificato', [RichiestaIscrizioneController::class, 'certificato'])
        ->name('richieste-iscrizione.certificato');
    Route::post('/richieste-iscrizione/{richiesta}/certificato', [RichiestaIscrizioneController::class, 'registraCertificato'])
        ->name('richieste-iscrizione.certificato.registra');
});
