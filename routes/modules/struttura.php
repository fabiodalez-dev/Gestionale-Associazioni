<?php

use App\Http\Controllers\Auth\AccessoGoogleController;
use App\Http\Controllers\Auth\AccessoOidcController;
use App\Http\Controllers\Auth\PonteAreaSociController;
use App\Http\Controllers\Struttura\AmministratoreController;
use App\Http\Controllers\Struttura\AsdController;
use App\Http\Controllers\Struttura\AssociazioneController;
use App\Http\Controllers\Struttura\ConfigurazioniController;
use App\Http\Controllers\Struttura\DoppioFattoreController;
use App\Http\Controllers\Struttura\EsportazioneController;
use App\Http\Controllers\Struttura\GoogleCalendarController;
use App\Http\Controllers\Struttura\ImportaAssociazioneController;
use App\Http\Controllers\Struttura\InvitoController;
use App\Http\Controllers\Struttura\ModuliController;
use App\Http\Controllers\Struttura\ModuloIscrizioneController;
use App\Http\Controllers\Struttura\PreiscrizioneController;
use App\Http\Controllers\Struttura\PrivacyPolicyController;
use App\Http\Controllers\Struttura\QuadroAssociazioniController;
use App\Http\Controllers\Struttura\RuoliController;
use App\Http\Controllers\Struttura\SedeController;
use App\Http\Controllers\Struttura\ServiziEsterniController;
use App\Http\Controllers\Struttura\SicurezzaStaffController;
use App\Http\Controllers\Struttura\TagAssociazioneController;
use App\Http\Controllers\Struttura\TelegramController;
use App\Http\Controllers\Struttura\TessereEmessePrimaController;
use App\Http\Controllers\Struttura\UtenteSearchController;
use Illuminate\Support\Facades\Route;
use Spatie\Honeypot\ProtectAgainstSpam;

/*
|--------------------------------------------------------------------------
| Modulo: struttura
|--------------------------------------------------------------------------
|
| Gestione associazioni (solo super_admin), sedi, utenti amministratori,
| configurazioni tenant, pre-iscrizione pubblica e privacy policy pubblica.
| Spec: docs/specs/struttura-admin.md
|
*/

/*
 * Rotte PUBBLICHE (nessun login): preiscrizione, privacy policy, invito admin.
 */
Route::get('/preiscrizione/{associazione}', [PreiscrizioneController::class, 'show'])
    ->name('preiscrizione.show');

Route::post('/preiscrizione/{associazione}', [PreiscrizioneController::class, 'store'])
    ->middleware([ProtectAgainstSpam::class, 'throttle:10,1']) // honeypot (miglioramento 6) + rate limit (miglioramento 4)
    ->name('preiscrizione.store');

Route::get('/privacy-policy/{associazione}', PrivacyPolicyController::class)
    ->name('privacy-policy.show');

// Accettazione invito amministratore: solo tramite link firmato temporaneo
Route::get('/invito/{utente}', [InvitoController::class, 'show'])
    ->middleware('signed')
    ->name('invito.show');

Route::post('/invito/{utente}', [InvitoController::class, 'store'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('invito.store');

// Lo stesso invito accettato con Google o con l'SSO, senza scegliere una password
foreach (['google' => AccessoGoogleController::class, 'oidc' => AccessoOidcController::class] as $servizio => $controller) {
    Route::get("/invito/{utente}/$servizio", [$controller, 'invito'])
        ->middleware(['signed', "throttle:$servizio"])
        ->name("invito.$servizio");
}

/*
 * Rotte AUTENTICATE.
 */
Route::middleware(['auth'])->group(function () {
    // Gestione associazioni — SOLO super_admin (policy), nessun middleware tenant
    Route::get('/associazioni', [AssociazioneController::class, 'index'])->name('associazioni.index');
    Route::get('/associazioni/quadro', [QuadroAssociazioniController::class, 'index'])->name('associazioni.quadro');
    Route::get('/associazioni/quadro.csv', [QuadroAssociazioniController::class, 'csv'])->name('associazioni.quadro.csv');
    Route::get('/associazioni/importa', [ImportaAssociazioneController::class, 'index'])->name('associazioni.importa');
    Route::post('/associazioni/importa', [ImportaAssociazioneController::class, 'carica'])->name('associazioni.importa.carica');
    Route::post('/associazioni/importa/avvia', [ImportaAssociazioneController::class, 'avvia'])->name('associazioni.importa.avvia');
    Route::delete('/associazioni/importa', [ImportaAssociazioneController::class, 'annulla'])->name('associazioni.importa.annulla');
    Route::get('/associazioni/tag', [TagAssociazioneController::class, 'index'])->name('associazioni.tag.index');
    Route::post('/associazioni/tag', [TagAssociazioneController::class, 'store'])->name('associazioni.tag.store');
    Route::put('/associazioni/tag/{tag}', [TagAssociazioneController::class, 'update'])->name('associazioni.tag.update');
    Route::delete('/associazioni/tag/{tag}', [TagAssociazioneController::class, 'destroy'])->name('associazioni.tag.destroy');
    Route::post('/associazioni', [AssociazioneController::class, 'store'])->name('associazioni.store');
    Route::put('/associazioni/{associazione}', [AssociazioneController::class, 'update'])->name('associazioni.update');
    Route::delete('/associazioni/{associazione}', [AssociazioneController::class, 'destroy'])->name('associazioni.destroy');
    Route::post('/associazioni/{associazione}/rimuovi-admin', [AssociazioneController::class, 'removeAdmin'])->name('associazioni.remove-admin');

    // API ricerca utenti per autocomplete "collega admin" — solo super_admin
    Route::get('/api/utenti-search', UtenteSearchController::class)->name('utenti.search');

    // Utenti amministratori — SOLO super_admin (policy)
    Route::get('/amministratori', [AmministratoreController::class, 'index'])->name('amministratori.index');
    Route::post('/amministratori', [AmministratoreController::class, 'store'])->name('amministratori.store');
    Route::put('/amministratori/{utente}', [AmministratoreController::class, 'update'])->name('amministratori.update');
    Route::delete('/amministratori/{utente}', [AmministratoreController::class, 'destroy'])->name('amministratori.destroy');
    Route::post('/amministratori/{utente}/reinvia-invito', [AmministratoreController::class, 'reinviaInvito'])->name('amministratori.reinvia-invito');
    Route::delete('/amministratori/{utente}/area-soci', [PonteAreaSociController::class, 'scollegaAltri'])->name('amministratori.area-soci.scollega');

    // Telefono e codici di recupero persi: per il super admin e per l'admin dell'associazione (policy)
    Route::get('/utenti/{utente}/doppio-fattore', [DoppioFattoreController::class, 'conferma'])->name('doppio-fattore.conferma');
    Route::delete('/utenti/{utente}/doppio-fattore', [DoppioFattoreController::class, 'azzera'])->name('doppio-fattore.azzera');

    // Configurazioni tenant: richiedono il contesto associazione
    Route::middleware(['tenant'])->group(function () {
        Route::get('/configurazioni', [ConfigurazioniController::class, 'index'])->name('configurazioni.index');
        Route::get('/configurazioni/esporta-dati', [EsportazioneController::class, 'index'])->name('esportazione.index');
        Route::post('/configurazioni/esporta-dati', [EsportazioneController::class, 'store'])->name('esportazione.store');
        Route::post('/configurazioni/esporta-dati/{esportazione}/scarica', [EsportazioneController::class, 'scarica'])->name('esportazione.scarica');
        Route::post('/configurazioni/info', [ConfigurazioniController::class, 'updateInfo'])->name('configurazioni.info');
        Route::post('/configurazioni/logo', [ConfigurazioniController::class, 'uploadLogo'])->name('configurazioni.logo');
        Route::post('/configurazioni/tesseramento', [ConfigurazioniController::class, 'updateTesseramento'])->name('configurazioni.tesseramento');
        Route::post('/configurazioni/template-email', [ConfigurazioniController::class, 'updateTemplateEmail'])->name('configurazioni.template-email');
        Route::post('/configurazioni/privacy-policy', [ConfigurazioniController::class, 'updatePrivacyPolicy'])->name('configurazioni.privacy-policy');
        Route::post('/configurazioni/campi-obbligatori', [ConfigurazioniController::class, 'updateCampiObbligatori'])->name('configurazioni.campi-obbligatori');
        Route::post('/configurazioni/tessera-template', [ConfigurazioniController::class, 'saveTesseraTemplate'])->name('configurazioni.tessera-template');
        Route::post('/configurazioni/pagamenti', [ConfigurazioniController::class, 'updatePaymentGateway'])->name('configurazioni.pagamenti');
        Route::post('/configurazioni/moduli', [ModuliController::class, 'update'])->name('configurazioni.moduli');
        Route::post('/configurazioni/google-calendar', [GoogleCalendarController::class, 'update'])->name('configurazioni.google-calendar');
        // Modalità ASD/SSD (issue #83): si accende da qui, le sue pagine sono in routes/modules/asd.php
        Route::post('/configurazioni/accesso', [ServiziEsterniController::class, 'accesso'])->name('configurazioni.accesso');
        Route::post('/configurazioni/wallet', [ServiziEsterniController::class, 'wallet'])->name('configurazioni.wallet');
        Route::post('/configurazioni/sms', [ServiziEsterniController::class, 'sms'])->name('configurazioni.sms');
        Route::post('/configurazioni/beneficiari', [ServiziEsterniController::class, 'beneficiari'])->name('configurazioni.beneficiari');
        Route::post('/configurazioni/dettatura', [ServiziEsterniController::class, 'dettatura'])->name('configurazioni.dettatura');
        Route::post('/configurazioni/volontariato', [ServiziEsterniController::class, 'volontariato'])->name('configurazioni.volontariato');
        Route::post('/configurazioni/corsi', [ServiziEsterniController::class, 'corsi'])->name('configurazioni.corsi');
        Route::post('/configurazioni/area-istruttori', [ServiziEsterniController::class, 'areaIstruttori'])->name('configurazioni.area-istruttori');
        Route::post('/configurazioni/schede-minori', [ServiziEsterniController::class, 'schedeMinori'])->name('configurazioni.schede-minori');
        Route::post('/configurazioni/asd', [AsdController::class, 'update'])->name('configurazioni.asd');
        // Tessere portate a fine stagione o a fine anno sociale: la seconda vale anche senza la modalità ASD/SSD (#220)
        Route::post('/configurazioni/asd/prolunga-tessere', [AsdController::class, 'prolungaTessere'])->name('configurazioni.asd.prolunga-tessere');
        Route::post('/configurazioni/anno-sociale/emesse-prima', TessereEmessePrimaController::class)->name('configurazioni.anno-sociale.emesse-prima');
        Route::post('/configurazioni/google-calendar/verifica', [GoogleCalendarController::class, 'verifica'])
            ->middleware('throttle:10,1')->name('configurazioni.google-calendar.verifica');
        Route::post('/configurazioni/google-calendar/sincronizza', [GoogleCalendarController::class, 'sincronizzaTutti'])
            ->middleware('throttle:5,1')->name('configurazioni.google-calendar.sincronizza');
        Route::post('/configurazioni/telegram', [TelegramController::class, 'update'])->name('configurazioni.telegram');
        Route::post('/configurazioni/telegram/prova', [TelegramController::class, 'prova'])
            ->middleware('throttle:5,1')->name('configurazioni.telegram.prova');

        // Modulo di iscrizione socio (PIANO-ISCRIZIONI §Rotte/Admin):
        // pagina dedicata linkata dalle Configurazioni, policy struttura.view/update
        Route::get('/configurazioni/modulo-iscrizione', [ModuloIscrizioneController::class, 'edit'])->name('configurazioni.modulo-iscrizione');
        Route::post('/configurazioni/modulo-iscrizione', [ModuloIscrizioneController::class, 'update'])->name('configurazioni.modulo-iscrizione.salva');

        // Ruoli e permessi dello staff dell'associazione (admin_associazione / super_admin)
        Route::get('/ruoli', [RuoliController::class, 'index'])->name('ruoli.index');
        Route::put('/ruoli/sicurezza', SicurezzaStaffController::class)->name('ruoli.sicurezza');
        Route::put('/ruoli/{utente}', [RuoliController::class, 'update'])->name('ruoli.update');

        // Sedi (CRUD dentro configurazioni — spec §2.2)
        Route::post('/configurazioni/sedi', [SedeController::class, 'save'])->name('sedi.save');
        Route::delete('/configurazioni/sedi/{sede}', [SedeController::class, 'destroy'])->name('sedi.destroy');

        // Redirect legacy: /sezioni → configurazioni sezione sedi (spec §2.1, §9.17)
        Route::get('/sezioni', fn () => redirect()->route('configurazioni.index', ['section' => 'sedi']))
            ->name('sezioni.index');
    });
});
