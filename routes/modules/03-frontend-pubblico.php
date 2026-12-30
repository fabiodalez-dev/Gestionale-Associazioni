<?php

use App\Http\Controllers\AccessoConLinkController;
use App\Http\Controllers\AspettoController;
use App\Http\Controllers\Attestati\AttestatiSocioController;
use App\Http\Controllers\EmailConferme\RicevutaAreaRiservataController;
use App\Http\Controllers\FrontendPubblico\Account\ConvocazioniController;
use App\Http\Controllers\FrontendPubblico\Account\DashboardAccountController;
use App\Http\Controllers\FrontendPubblico\Account\DiventaSocioController;
use App\Http\Controllers\FrontendPubblico\Account\PreferenzeAccountController;
use App\Http\Controllers\FrontendPubblico\Account\PrenotazioniAccountController;
use App\Http\Controllers\FrontendPubblico\Account\PrivacyAccountController;
use App\Http\Controllers\FrontendPubblico\Account\ProfiloAccountController;
use App\Http\Controllers\FrontendPubblico\Account\SchedaMinoreController;
use App\Http\Controllers\FrontendPubblico\Account\TesseraQuoteController;
use App\Http\Controllers\FrontendPubblico\Account\TutelaController;
use App\Http\Controllers\FrontendPubblico\CatalogoEventiController;
use App\Http\Controllers\FrontendPubblico\ConvenzioniPubblicheController;
use App\Http\Controllers\FrontendPubblico\CorsiController;
use App\Http\Controllers\FrontendPubblico\HomeController;
use App\Http\Controllers\FrontendPubblico\IscrizioneController;
use App\Http\Controllers\FrontendPubblico\LlmsTxtController;
use App\Http\Controllers\FrontendPubblico\LoginController;
use App\Http\Controllers\FrontendPubblico\PagamentoPrenotazioneController;
use App\Http\Controllers\FrontendPubblico\PasswordResetController;
use App\Http\Controllers\FrontendPubblico\PosizioniVolontariatoController;
use App\Http\Controllers\FrontendPubblico\PrenotazioneController;
use App\Http\Controllers\FrontendPubblico\RegistrazioneController;
use App\Http\Controllers\FrontendPubblico\RinvioPubblicoController;
use App\Http\Controllers\FrontendPubblico\SafeguardingPubblicoController;
use App\Http\Controllers\FrontendPubblico\SitemapController;
use App\Http\Controllers\FrontendPubblico\VerificaEmailController;
use App\Http\Controllers\IndirizziController;
use App\Http\Controllers\Membri\ModificaDatiAccountController;
use App\Http\Controllers\Privacy\DatiPersonaliController;
use App\Http\Controllers\Quote\PagamentoUnicoController;
use App\Http\Controllers\Quote\PaginaPagamentoController;
use App\Http\Controllers\Rinnovi\RinnovoAccountController;
use App\Http\Controllers\Soci\CalcoloCodiceFiscaleController;
use App\Http\Middleware\FrontendPubblico\AutenticaAccount;
use App\Http\Middleware\FrontendPubblico\EnsureAccountValido;
use App\Http\Middleware\FrontendPubblico\EnsureAccountVerificato;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use App\Http\Middleware\FrontendPubblico\RisolviTutela;
use App\Http\Middleware\PaginaIncorporabile;
use Illuminate\Support\Facades\Route;
use Spatie\Honeypot\ProtectAgainstSpam;

/*
|--------------------------------------------------------------------------
| Modulo: frontend pubblico prenotazioni (/a/{slug})
|--------------------------------------------------------------------------
|
| Mini-sito eventi brandizzato per-associazione. Tutte le rotte vivono
| sotto il prefix a/{associazione:slug} con RisolviTenantPubblico:
| - 404 uniforme se lo slug non esiste o il frontend è disattivato;
| - binding app('tenant.pubblico') per il global scope multi-tenant;
| - logout della guard 'account' su navigazione cross-tenant.
|
| Gli altri moduli (auth pubblica, catalogo eventi, prenotazioni,
| area riservata account) aggiungono le proprie rotte DENTRO questo
| gruppo, con i middleware AutenticaAccount / EnsureAccountValido /
| EnsureAccountVerificato per le rotte autenticate.
|
*/

/*
|--------------------------------------------------------------------------
| Indicizzazione della piattaforma (issue #39, #42)
|--------------------------------------------------------------------------
|
| robots.txt dinamico (con la riga Sitemap), indice delle sitemap e
| llms.txt delle associazioni con il mini-sito visibile. Fuori dal gruppo
| /a/{slug}.
|
*/

Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [SitemapController::class, 'indice'])
    ->middleware('throttle:60,1')
    ->name('sitemap');

// llms.txt della piattaforma (issue #42): elenco delle associazioni visibili
Route::get('/llms.txt', [LlmsTxtController::class, 'piattaforma'])
    ->middleware('throttle:60,1')
    ->name('llms');

Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class)
    ->group(function (): void {

        /*
        |------------------------------------------------------------------
        | Catalogo pubblico (home + eventi pubblicati)
        |------------------------------------------------------------------
        */

        Route::get('/', [HomeController::class, 'show'])->name('home.show');

        Route::get('/eventi', [CatalogoEventiController::class, 'index'])->middleware(PaginaIncorporabile::class)->name('eventi.index');
        Route::get('/eventi/{evento}', [CatalogoEventiController::class, 'show'])->name('eventi.show');
        Route::get('/eventi/{evento}/immagine-social.png', [CatalogoEventiController::class, 'immagineSocial'])
            ->name('eventi.immagine-social');

        Route::get('/corsi', [CorsiController::class, 'index'])->middleware(PaginaIncorporabile::class)->name('corsi.index');
        Route::get('/corsi/{corso}', [CorsiController::class, 'show'])->name('corsi.show');

        Route::get('/convenzioni', ConvenzioniPubblicheController::class)->middleware(PaginaIncorporabile::class)->name('convenzioni');

        // Posizioni aperte per i volontari e candidatura
        Route::get('/volontariato', [PosizioniVolontariatoController::class, 'index'])->middleware(PaginaIncorporabile::class)->name('volontariato.index');
        Route::get('/volontariato/{mansione}', [PosizioniVolontariatoController::class, 'show'])->whereUuid('mansione')->name('volontariato.show');
        Route::post('/volontariato/{mansione}', [PosizioniVolontariatoController::class, 'store'])->whereUuid('mansione')
            ->middleware([ProtectAgainstSpam::class, 'throttle:5,1'])->name('volontariato.store');

        // Safeguarding delle ASD: responsabile, documenti e segnalazioni riservate
        Route::get('/safeguarding', [SafeguardingPubblicoController::class, 'show'])->name('safeguarding.show');
        Route::post('/safeguarding', [SafeguardingPubblicoController::class, 'store'])
            ->middleware([ProtectAgainstSpam::class, 'throttle:5,1'])->name('safeguarding.store');
        Route::post('/safeguarding/segui', [SafeguardingPubblicoController::class, 'segui'])
            ->middleware('throttle:5,1')->name('safeguarding.segui');
        Route::get('/safeguarding/documenti/{documento}/{media}', [SafeguardingPubblicoController::class, 'documento'])
            ->whereUuid('documento')->whereNumber('media')->name('safeguarding.documento');

        // Sitemap del mini-sito (issue #39): pagine fisse + eventi pubblici
        Route::get('/sitemap.xml', [SitemapController::class, 'associazione'])
            ->middleware('throttle:60,1')
            ->name('sitemap');

        // llms.txt del mini-sito (issue #42): riassunto Markdown per i modelli linguistici
        Route::get('/llms.txt', [LlmsTxtController::class, 'associazione'])
            ->middleware('throttle:60,1')
            ->name('llms');

        /*
        |------------------------------------------------------------------
        | Registrazione (honeypot spatie + throttle 5/m)
        |------------------------------------------------------------------
        */

        Route::get('/registrati', [RegistrazioneController::class, 'create'])->name('registrazione');
        Route::post('/registrati', [RegistrazioneController::class, 'store'])
            ->middleware([ProtectAgainstSpam::class, 'throttle:5,1'])
            ->name('registrazione.store');

        /*
        |------------------------------------------------------------------
        | Verifica email (link firmato; avviso e reinvio autenticati)
        |------------------------------------------------------------------
        */

        Route::get('/verifica-email', [VerificaEmailController::class, 'avviso'])
            ->middleware([AutenticaAccount::class.':account', EnsureAccountValido::class])
            ->name('verifica-email.avviso');

        Route::get('/verifica-email/{id}/{hash}', [VerificaEmailController::class, 'verifica'])
            ->middleware(['signed', 'throttle:6,1'])
            ->name('verifica-email.verifica');

        Route::post('/verifica-email/reinvia', [VerificaEmailController::class, 'reinvia'])
            ->middleware([AutenticaAccount::class.':account', EnsureAccountValido::class, 'throttle:6,1'])
            ->name('verifica-email.reinvia');

        /*
        |------------------------------------------------------------------
        | Login / logout (guard 'account', lookup tenant-scoped)
        |------------------------------------------------------------------
        */

        Route::get('/login', [LoginController::class, 'show'])->name('login');

        // Rate limit per IP; il throttling per email+IP è nel Form Request
        Route::post('/login', [LoginController::class, 'login'])
            ->middleware('throttle:30,1')
            ->name('login.attempt');

        // Accesso con link via email (monouso, spento finché l'associazione non lo attiva)
        Route::post('/accesso-link', [AccessoConLinkController::class, 'richiedi'])
            ->middleware('throttle:5,1,accesso-link')
            ->name('accesso-link');
        Route::get('/accesso-link/{token}', [AccessoConLinkController::class, 'mostra'])
            ->where('token', '[a-f0-9]{64}')->middleware('throttle:20,1')
            ->name('accesso-link.mostra');
        Route::post('/accesso-link/{token}', [AccessoConLinkController::class, 'entra'])
            ->where('token', '[a-f0-9]{64}')->middleware('throttle:10,1')
            ->name('accesso-link.entra');

        Route::post('/logout', [LoginController::class, 'logout'])
            ->middleware(AutenticaAccount::class.':account')
            ->name('logout');

        /*
        |------------------------------------------------------------------
        | Password reset (broker 'accounts', risposta neutra)
        |------------------------------------------------------------------
        */

        Route::get('/password/reset', [PasswordResetController::class, 'richiesta'])->name('password.richiesta');

        Route::post('/password/email', [PasswordResetController::class, 'invia'])
            ->middleware('throttle:5,1')
            ->name('password.email');

        Route::get('/password/reset/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');

        Route::post('/password/reset', [PasswordResetController::class, 'aggiorna'])
            ->middleware('throttle:10,1')
            ->name('password.aggiorna');

        /*
        |------------------------------------------------------------------
        | Prenotazioni (guard account + valido + verificato)
        |------------------------------------------------------------------
        |
        | {evento} e {prenotazione} sono parametri stringa (NIENTE binding
        | implicito: scatterebbe prima del binding tenant.pubblico) risolti
        | dal controller sotto tenant scope → 404 uniforme cross-tenant.
        |
        */
        /*
        |------------------------------------------------------------------
        | Iscrizione socio (form personalizzabile per tenant) — PUBBLICA
        |------------------------------------------------------------------
        |
        | Aperta anche agli OSPITI senza account: per loro il form chiede
        | anche nome/cognome/email + consenso privacy e la richiesta nasce
        | senza account collegato. Con account loggato l'anagrafica arriva
        | dall'account e la richiesta resta collegata.
        | GET: iscrizioni chiuse → pagina dedicata; già socio → redirect
        | tessera; richiesta in_attesa (solo con account) → pagina stato.
        | POST: honeypot spatie + throttle 5/m, rules() dinamiche.
        |
        */
        Route::get('/iscriviti', [IscrizioneController::class, 'show'])
            ->middleware(PaginaIncorporabile::class)
            ->name('iscriviti');

        Route::post('/iscriviti', [IscrizioneController::class, 'store'])
            ->middleware([PaginaIncorporabile::class, ProtectAgainstSpam::class, 'throttle:5,1'])
            ->name('iscriviti.store');

        // Dopo l'invio e dopo il clic sul link (issue #212)
        Route::get('/iscriviti/{esito}', [IscrizioneController::class, 'esito'])
            ->whereIn('esito', IscrizioneController::ESITI)
            ->middleware(PaginaIncorporabile::class)
            ->name('iscriviti.esito');

        // Codice fiscale dai dati del modulo (#211): contatore suo, per non
        // consumare i tentativi di invio
        Route::post('/iscriviti/codice-fiscale', [CalcoloCodiceFiscaleController::class, 'pubblico'])
            ->middleware('throttle:30,1,calcolo-cf')
            ->name('iscriviti.codice-fiscale');

        // Comuni per CAP e per nome (issue #60) per il modulo di iscrizione
        Route::middleware('throttle:30,1')->group(function (): void {
            Route::get('/indirizzi/cap/{cap}', [IndirizziController::class, 'cap'])->where('cap', '[0-9]{1,5}')->name('indirizzi.cap');
            Route::get('/indirizzi/comuni', [IndirizziController::class, 'comuni'])->name('indirizzi.comuni');
        });

        Route::middleware([
            AutenticaAccount::class.':account',
            EnsureAccountValido::class,
            EnsureAccountVerificato::class,
        ])->group(function (): void {

            Route::post('/eventi/{evento}/prenota', [PrenotazioneController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('eventi.prenota');
            Route::get('/eventi/{evento}/partecipanti', [PrenotazioneController::class, 'partecipanti'])->name('eventi.partecipanti');

            Route::post('/corsi/{corso}', [CorsiController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('corsi.iscrivi');

            Route::get('/prenotazioni/{prenotazione}/esito', [PrenotazioneController::class, 'esito'])
                ->name('prenotazioni.esito');

            // Pagamento prenotazione: scelta gateway (countdown scadenza),
            // checkout Stripe/PayPal (l'esito success/cancel torna su
            // prenotazioni.esito con ?esito=, lo stato live fa fede)
            Route::get('/prenotazioni/{prenotazione}/paga', [PagamentoPrenotazioneController::class, 'paga'])
                ->name('prenotazioni.paga');

            Route::post('/prenotazioni/{prenotazione}/checkout/{gateway}', [PagamentoPrenotazioneController::class, 'checkout'])
                ->whereIn('gateway', ['stripe', 'paypal', 'satispay'])
                ->middleware('throttle:10,1')
                ->name('prenotazioni.checkout');
        });

        /*
        |------------------------------------------------------------------
        | Area riservata account (/a/{slug}/account/*)
        |------------------------------------------------------------------
        |
        | Guard 'account' + valido + verificato. {prenotazione} è un
        | parametro stringa risolto nei controller sotto tenant scope
        | (PrenotazionePolicy: l'account vede solo le proprie).
        |
        */
        Route::prefix('account')
            ->name('account.')
            ->middleware([
                AutenticaAccount::class.':account',
                EnsureAccountValido::class,
                EnsureAccountVerificato::class,
            ])->group(function (): void {

                Route::get('/', [DashboardAccountController::class, 'show'])->name('dashboard');
                Route::put('/aspetto', AspettoController::class)->defaults('guardia', 'account')->name('aspetto');

                // Più quote, proprie e dei minori tutelati, in un pagamento solo
                Route::prefix('da-pagare')->name('da-pagare.')->group(function (): void {
                    Route::get('/', [PagamentoUnicoController::class, 'index'])->name('index');
                    Route::post('/', [PagamentoUnicoController::class, 'store'])->middleware('throttle:20,1')->name('store');
                    Route::get('/{pagamento}', [PagamentoUnicoController::class, 'show'])->name('show');
                    Route::post('/{pagamento}', [PagamentoUnicoController::class, 'checkout'])->middleware('throttle:10,1')->name('checkout');
                });

                Route::prefix('tutele')->name('tutele.')->group(function (): void {
                    Route::get('/', [TutelaController::class, 'index'])->name('index');
                    Route::prefix('{tutela}')->middleware(RisolviTutela::class)->group(function (): void {
                        Route::get('/', [TesseraQuoteController::class, 'show'])->name('show');
                        Route::get('/quote/{quota}/pagamento', [PaginaPagamentoController::class, 'showTutela'])->name('pagamento');
                        Route::post('/quote/{quota}/codice', [PaginaPagamentoController::class, 'codiceTutela'])->middleware('throttle:10,1')->name('codice');
                        Route::post('/quote/{quota}/pagamento', [PaginaPagamentoController::class, 'checkoutTutela'])->middleware('throttle:10,1')->name('checkout');
                        Route::get('/quote/{quota}/ricevuta', [RicevutaAreaRiservataController::class, 'tutela'])->name('ricevuta');
                        Route::get('/attestati/{attestato}/pdf', [AttestatiSocioController::class, 'tutela'])->name('attestato');
                        Route::post('/rinnova', [RinnovoAccountController::class, 'store'])->middleware('throttle:10,1')->name('rinnova');
                        Route::get('/modifica-dati', [ModificaDatiAccountController::class, 'show'])->name('modifica-dati');
                        Route::post('/modifica-dati', [ModificaDatiAccountController::class, 'store'])->middleware('throttle:10,1')->name('modifica-dati.store');
                        Route::get('/prenotazioni', [TutelaController::class, 'prenotazioni'])->name('prenotazioni');
                        Route::get('/convocazioni', [ConvocazioniController::class, 'index'])->name('convocazioni');
                        Route::post('/convocazioni/{convocato}', [ConvocazioniController::class, 'rispondi'])->middleware('throttle:30,1')->name('convocazioni.rispondi');
                        Route::get('/scheda', [SchedaMinoreController::class, 'show'])->name('scheda');
                        Route::post('/scheda', [SchedaMinoreController::class, 'store'])->middleware('throttle:10,1')->name('scheda.store');
                        Route::delete('/scheda', [SchedaMinoreController::class, 'destroy'])->name('scheda.destroy');
                        Route::post('/scheda/codice', [SchedaMinoreController::class, 'codice'])->middleware('throttle:5,1')->name('scheda.codice');
                        Route::post('/scheda/firma', [SchedaMinoreController::class, 'firma'])->middleware('throttle:10,1')->name('scheda.firma');
                        Route::post('/eventi/{evento}/prenota', [TutelaController::class, 'prenota'])->middleware('throttle:10,1')->name('prenota');
                        Route::get('/eventi/{evento}/partecipanti', [TutelaController::class, 'partecipanti'])->name('partecipanti');
                    });
                });

                // Prenotazioni: elenco con filtri, dettaglio con QR inline,
                // biglietto PDF (solo confermate), annullo, storico passato
                Route::get('/prenotazioni', [PrenotazioniAccountController::class, 'index'])
                    ->name('prenotazioni.index');

                Route::get('/storico', [PrenotazioniAccountController::class, 'storico'])
                    ->name('storico');

                Route::get('/prenotazioni/{prenotazione}', [PrenotazioniAccountController::class, 'show'])
                    ->name('prenotazioni.show');

                Route::get('/prenotazioni/{prenotazione}/biglietto.pdf', [PrenotazioniAccountController::class, 'biglietto'])
                    ->name('prenotazioni.biglietto');

                Route::post('/prenotazioni/{prenotazione}/annulla', [PrenotazioniAccountController::class, 'annulla'])
                    ->middleware('throttle:10,1')
                    ->name('prenotazioni.annulla');

                // Profilo: anagrafica, cambio password (con password corrente),
                // cambio email (azzera la verifica e reinvia il link)
                Route::get('/profilo', [ProfiloAccountController::class, 'show'])->name('profilo');
                Route::patch('/profilo', [ProfiloAccountController::class, 'aggiorna'])->name('profilo.aggiorna');
                Route::patch('/profilo/password', [ProfiloAccountController::class, 'password'])
                    ->middleware('throttle:10,1')
                    ->name('profilo.password');
                Route::patch('/profilo/email', [ProfiloAccountController::class, 'email'])
                    ->middleware('throttle:6,1')
                    ->name('profilo.email');

                // Preferenze json (newsletter / promemoria eventi / marketing)
                Route::get('/preferenze', [PreferenzeAccountController::class, 'show'])->name('preferenze');
                Route::patch('/preferenze', [PreferenzeAccountController::class, 'aggiorna'])->name('preferenze.aggiorna');

                // Privacy GDPR: export JSON + cancellazione (anonimizzazione)
                Route::get('/privacy', [PrivacyAccountController::class, 'show'])->name('privacy');
                Route::get('/privacy/export', [PrivacyAccountController::class, 'export'])->name('privacy.export');
                Route::post('/privacy/archivio', [DatiPersonaliController::class, 'richiediAccount'])
                    ->middleware('throttle:5,1')
                    ->name('privacy.archivio');
                Route::get('/privacy/archivio/{file}', [DatiPersonaliController::class, 'scaricaAccount'])
                    ->middleware('signed:relative')
                    ->name('privacy.archivio.scarica');
                Route::post('/privacy/cancella', [PrivacyAccountController::class, 'cancella'])
                    ->middleware('throttle:5,1')
                    ->name('privacy.cancella');

                // Diventa socio: richiesta con motivazione → notifica admin
                Route::get('/diventa-socio', [DiventaSocioController::class, 'show'])->name('diventa-socio');
                Route::post('/diventa-socio', [DiventaSocioController::class, 'store'])
                    ->middleware('throttle:5,1')
                    ->name('diventa-socio.store');

                // Tessera + quote: SOLO se l'account è collegato a un socio
                Route::get('/tessera', [TesseraQuoteController::class, 'show'])->name('tessera');
                Route::get('/attestati/{attestato}/pdf', [AttestatiSocioController::class, 'account'])->name('attestato');
            });
    });

// Risposta al rinvio di un evento: link personale firmato, valido fino al
// termine. Funziona anche a sito spento, perché l'email è già partita.
Route::prefix('a/{associazione:slug}')
    ->middleware([RisolviTenantPubblico::class.':'.RisolviTenantPubblico::ANCHE_SPENTO, 'signed'])
    ->whereUuid('prenotazione')->whereNumber('rinvio')
    ->group(function (): void {
        Route::get('/rinvio/{prenotazione}/{rinvio}', [RinvioPubblicoController::class, 'show'])
            ->middleware('throttle:30,1')->name('pubblico.rinvio.show');
        Route::post('/rinvio/{prenotazione}/{rinvio}', [RinvioPubblicoController::class, 'store'])
            ->middleware('throttle:10,1')->name('pubblico.rinvio.store');
    });
