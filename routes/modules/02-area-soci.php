<?php

use App\Http\Controllers\AccessoConLinkController;
use App\Http\Controllers\AreaSoci\AssembleeController;
use App\Http\Controllers\AreaSoci\ConvenzioniController;
use App\Http\Controllers\AreaSoci\DashboardController;
use App\Http\Controllers\AreaSoci\DichiarazioneInteressiController;
use App\Http\Controllers\AreaSoci\DocumentiDaFirmareController;
use App\Http\Controllers\AreaSoci\EmailOptOutController;
use App\Http\Controllers\AreaSoci\EstrattoContoController;
use App\Http\Controllers\AreaSoci\LoginController;
use App\Http\Controllers\AreaSoci\MaterialeController;
use App\Http\Controllers\AreaSoci\NotifichePushController;
use App\Http\Controllers\AreaSoci\OidcController;
use App\Http\Controllers\AreaSoci\PasskeyController;
use App\Http\Controllers\AreaSoci\PasswordResetController;
use App\Http\Controllers\AreaSoci\PrenotazioniController;
use App\Http\Controllers\AreaSoci\ProfiloController;
use App\Http\Controllers\AreaSoci\QuoteController;
use App\Http\Controllers\AreaSoci\SetPasswordController;
use App\Http\Controllers\AreaSoci\TessereController;
use App\Http\Controllers\AspettoController;
use App\Http\Controllers\IndirizziController;
use App\Http\Controllers\Privacy\DatiPersonaliController;
use App\Http\Controllers\Quote\PagamentoUnicoController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: area-soci (portale member-facing)
|--------------------------------------------------------------------------
|
| Guard dedicata 'socio' (tabella soci), separata dalla sessione admin:
| il logout del socio non tocca un'eventuale sessione amministrativa.
| Le rotte pubbliche (login, set password, opt-out email) sono fuori
| dal middleware di autenticazione; le rotte autenticate usano
| AutenticaSocio (redirect alla login del portale) + EnsureSocioValido
| (logout forzato se il socio è stato cancellato) + 'tenant'.
|
*/

Route::prefix('area-soci')->name('area-soci.')->group(function () {

    /*
    |----------------------------------------------------------------------
    | Rotte pubbliche (senza autenticazione)
    |----------------------------------------------------------------------
    */

    Route::get('/login', [LoginController::class, 'show'])->name('login');

    // Rate limit aggiuntivo per IP (il vero throttling per email+IP è nel Form Request)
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

    // Accesso con una passkey (#420), spento finché l'associazione non lo attiva
    Route::post('/passkey/accesso/opzioni', [PasskeyController::class, 'perEntrare'])->middleware('throttle:20,1,passkey-opzioni')->name('passkey.entra.opzioni');
    Route::post('/passkey/accesso', [PasskeyController::class, 'entra'])->middleware('throttle:10,1,passkey-entra')->name('passkey.entra');

    // Accesso con il provider OpenID Connect (#500): il ritorno è quello dello staff, /accesso/oidc/ritorno
    Route::get('/oidc', [OidcController::class, 'entra'])->middleware('throttle:oidc')->name('oidc.entra');

    // Richiesta link "imposta password" (primo accesso o reset) — risposta neutra
    Route::post('/password/email', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    // Set password con token monouso (TTL 1 ora)
    Route::get('/set-password/{token}', [SetPasswordController::class, 'show'])
        ->where('token', '[A-Fa-f0-9]{64}')
        ->name('set-password');
    Route::post('/set-password/{token}', [SetPasswordController::class, 'store'])
        ->where('token', '[A-Fa-f0-9]{64}')
        ->middleware('throttle:10,1')
        ->name('set-password.store');

    // Opt-out email via token (link nel footer delle comunicazioni):
    // GET = pagina di conferma, POST (CSRF) = applica l'opt-out
    Route::get('/opt-out/{token}', [EmailOptOutController::class, 'show'])
        ->where('token', '[A-Fa-f0-9]{64}')
        ->name('optout');
    Route::post('/opt-out/{token}', [EmailOptOutController::class, 'store'])
        ->where('token', '[A-Fa-f0-9]{64}')
        ->middleware('throttle:10,1')
        ->name('optout.store');

    /*
    |----------------------------------------------------------------------
    | Rotte autenticate (guard socio + tenant)
    |----------------------------------------------------------------------
    */

    Route::middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/profilo', [ProfiloController::class, 'show'])->name('profilo');
        Route::patch('/profilo', [ProfiloController::class, 'update'])->name('profilo.update');
        Route::put('/aspetto', AspettoController::class)->defaults('guardia', 'socio')->name('aspetto');

        Route::post('/profilo/passkey/opzioni', [PasskeyController::class, 'perRegistrare'])->middleware('throttle:6,1,passkey-nuova')->name('passkey.registra.opzioni');
        Route::post('/profilo/passkey', [PasskeyController::class, 'registra'])->middleware('throttle:10,1,passkey-salva')->name('passkey.registra');
        Route::delete('/profilo/passkey/{chiave}', [PasskeyController::class, 'togli'])->whereUuid('chiave')->middleware('throttle:6,1,passkey-nuova')->name('passkey.togli');

        Route::post('/profilo/oidc', [OidcController::class, 'collega'])->middleware('throttle:6,1,oidc-collega')->name('oidc.collega');
        Route::delete('/profilo/oidc', [OidcController::class, 'scollega'])->middleware('throttle:6,1,oidc-collega')->name('oidc.scollega');

        // Calendario personale .ics (issue #38): genera/rigenera e disattiva l'URL segreto
        Route::post('/profilo/calendario', [ProfiloController::class, 'generaCalendario'])
            ->middleware('throttle:10,1')
            ->name('calendario.genera');
        Route::delete('/profilo/calendario', [ProfiloController::class, 'revocaCalendario'])
            ->middleware('throttle:10,1')
            ->name('calendario.revoca');
        // Comuni per CAP e per nome (issue #60), per l'indirizzo del profilo
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('/indirizzi/cap/{cap}', [IndirizziController::class, 'cap'])->where('cap', '[0-9]{1,5}')->name('indirizzi.cap');
            Route::get('/indirizzi/comuni', [IndirizziController::class, 'comuni'])->name('indirizzi.comuni');
        });

        Route::get('/quote', [QuoteController::class, 'index'])->name('quote');
        // Più quote in un pagamento solo
        Route::get('/da-pagare', [PagamentoUnicoController::class, 'index'])->name('da-pagare.index');
        Route::post('/da-pagare', [PagamentoUnicoController::class, 'store'])->middleware('throttle:20,1')->name('da-pagare.store');
        Route::get('/da-pagare/{pagamento}', [PagamentoUnicoController::class, 'show'])->name('da-pagare.show');
        Route::post('/da-pagare/{pagamento}', [PagamentoUnicoController::class, 'checkout'])->middleware('throttle:10,1')->name('da-pagare.checkout');
        // Estratto conto: quote e prenotazioni a pagamento (issue #61)
        Route::get('/prenotazioni', [PrenotazioniController::class, 'index'])->name('prenotazioni.index');
        Route::get('/prenotazioni/{prenotazione}/biglietto', [PrenotazioniController::class, 'biglietto'])->name('prenotazioni.biglietto');
        Route::get('/convenzioni', ConvenzioniController::class)->name('convenzioni');
        Route::get('/documenti-da-firmare', DocumentiDaFirmareController::class)->name('firme');
        Route::get('/materiale', [MaterialeController::class, 'index'])->name('materiale');
        Route::put('/materiale/{consegna}', [MaterialeController::class, 'taglia'])->name('materiale.taglia');
        Route::post('/notifiche', [NotifichePushController::class, 'store'])->middleware('throttle:10,1')->name('push.store');
        Route::delete('/notifiche', [NotifichePushController::class, 'destroy'])->name('push.destroy');
        Route::get('/estratto-conto', [EstrattoContoController::class, 'index'])->name('estratto-conto');
        Route::get('/estratto-conto/export', [EstrattoContoController::class, 'export'])->name('estratto-conto.export');

        Route::get('/tessere', [TessereController::class, 'index'])->name('tessere');
        Route::get('/tessere/{tessera}/pdf', [TessereController::class, 'pdf'])->name('tessere.pdf');
        Route::get('/tessere/{tessera}/wallet/download', [TessereController::class, 'wallet'])->name('tessere.wallet');

        // Archivio dei dati personali (GDPR): richiesta (email con link) e download firmato
        Route::post('/dati-personali', [DatiPersonaliController::class, 'richiediSocio'])
            ->middleware('throttle:5,1')
            ->name('dati-personali.richiedi');
        Route::get('/dati-personali/{file}', [DatiPersonaliController::class, 'scaricaSocio'])
            ->middleware('signed:relative')
            ->name('dati-personali.scarica');

        // Assemblee dei soci e deleghe (issues #6 e #7)
        Route::get('/assemblee', [AssembleeController::class, 'index'])->name('assemblee');
        Route::post('/assemblee/{riunione}/delega', [AssembleeController::class, 'delega'])
            ->middleware('throttle:10,1')
            ->name('assemblee.delega');
        Route::delete('/assemblee/{riunione}/delega', [AssembleeController::class, 'revoca'])
            ->middleware('throttle:10,1')
            ->name('assemblee.revoca');
        // Assemblea in corso: presenza a distanza e voto online (issue #8)
        Route::get('/assemblee/{riunione}', [AssembleeController::class, 'show'])->name('assemblee.show');
        Route::get('/assemblee/{riunione}/documenti/{media}', [AssembleeController::class, 'documento'])->whereNumber('media')->name('assemblee.documento');
        Route::post('/assemblee/{riunione}/presenza', [AssembleeController::class, 'presenza'])
            ->middleware('throttle:10,1')
            ->name('assemblee.presenza');
        Route::post('/assemblee/{riunione}/votazioni/{votazione}', [AssembleeController::class, 'vota'])
            ->middleware('throttle:30,1')
            ->name('assemblee.vota');
        // Dichiarazione annuale sui conflitti di interesse (issue #11)
        Route::get('/dichiarazione-interessi', [DichiarazioneInteressiController::class, 'show'])->name('dichiarazione-interessi');
        Route::post('/dichiarazione-interessi', [DichiarazioneInteressiController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('dichiarazione-interessi.store');

        // Elezioni: candidature e scheda (issue #9)
        Route::post('/elezioni/{elezione}/candidatura', [AssembleeController::class, 'candida'])
            ->middleware('throttle:10,1')
            ->name('elezioni.candida');
        Route::post('/elezioni/{elezione}/candidatura/accetta', [AssembleeController::class, 'accettaCandidatura'])
            ->name('elezioni.accetta');
        Route::delete('/elezioni/{elezione}/candidatura', [AssembleeController::class, 'ritiraCandidatura'])
            ->name('elezioni.ritira');
        Route::post('/elezioni/{elezione}/vota', [AssembleeController::class, 'votaElezione'])
            ->middleware('throttle:30,1')
            ->name('elezioni.vota');

        Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    });
});
