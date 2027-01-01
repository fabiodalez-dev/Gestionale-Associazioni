<?php

use App\Http\Controllers\AspettoController;
use App\Http\Controllers\Auth\AccessoGoogleController;
use App\Http\Controllers\Auth\AccessoOidcController;
use App\Http\Controllers\Auth\ConfermaCodiceController;
use App\Http\Controllers\Auth\PonteAreaSociController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\RiepilogoController;
use App\Http\Controllers\Auth\RinnovaSessioneController;
use App\Http\Controllers\Auth\SessioniStaffController;
use App\Http\Controllers\Auth\TenantSwitchController;
use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Http\Middleware\EnsureUtenteAttivo;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Modulo: auth
|--------------------------------------------------------------------------
|
| Login, logout, 2FA e cambio password sono gestiti dalle rotte Fortify
| (GET/POST /login, POST /logout, /two-factor-challenge, PUT /user/password,
| POST /user/two-factor-authentication, ...).
| Qui: pagina profilo e context switch tenant del super_admin.
|
*/

// «Resta collegato» nell'avviso di sessione in scadenza: pannello, area soci e account del sito (#475)
Route::get('/sessione/{guardia}', RinnovaSessioneController::class)->whereIn('guardia', ['web', 'socio', 'account'])->middleware('throttle:30,1,sessione')->name('sessione.rinnova');

Route::middleware(['auth'])->group(function () {
    // Pagina profilo: cambio password + attivazione/gestione 2FA
    Route::get('/profilo', [ProfileController::class, 'show'])->name('profile.show');

    // Riepilogo settimanale via email, acceso o spento da ognuno
    Route::put('/profilo/riepilogo', RiepilogoController::class)->middleware('tenant')->name('profile.riepilogo');

    // «Dove sei connesso»: chiude gli altri accessi della persona
    Route::delete('/profilo/dispositivi', [SessioniStaffController::class, 'chiudiTutte'])->name('profile.dispositivi.chiudi-tutti');
    Route::delete('/profilo/dispositivi/{sessione}', [SessioniStaffController::class, 'chiudi'])->whereUuid('sessione')->name('profile.dispositivi.chiudi');
    Route::put('/profilo/aspetto', AspettoController::class)->defaults('guardia', 'web')->name('profile.aspetto');
    Route::get('/profilo/dati-personali', [ProfileController::class, 'dati'])->name('profile.dati');

    // «La mia area soci» per chi è anche socio (#411)
    Route::post('/profilo/area-soci', [PonteAreaSociController::class, 'entra'])->middleware('throttle:20,1')->name('profile.area-soci');
    Route::delete('/profilo/area-soci', [PonteAreaSociController::class, 'scollega'])->name('profile.area-soci.scollega');
    Route::post('/profilo/area-soci/collega', [PonteAreaSociController::class, 'collega'])->middleware('password.confirm')->name('profile.area-soci.collega');

    // Selettore associazione del super_admin (sidebar)
    Route::post('/tenant/switch', TenantSwitchController::class)->name('tenant.switch');

    // Conferma dell'identità di chi non ha una password (#306)
    Route::post('/profilo/conferma-codice', ConfermaCodiceController::class)->name('conferma.codice');
    foreach (['google' => AccessoGoogleController::class, 'oidc' => AccessoOidcController::class] as $servizio => $controller) {
        Route::get("/profilo/$servizio/conferma", [$controller, 'conferma'])
            ->middleware("throttle:$servizio")
            ->name("$servizio.conferma");
    }

    // Collegamento dell'account Google o dell'SSO, sempre dopo la conferma della password
    Route::middleware('password.confirm')->group(function () {
        foreach (['google' => AccessoGoogleController::class, 'oidc' => AccessoOidcController::class] as $servizio => $controller) {
            Route::get("/profilo/$servizio/collega", [$controller, 'collega'])
                ->middleware("throttle:$servizio")
                ->name("$servizio.collega");
            Route::delete("/profilo/$servizio", [$controller, 'scollega'])->name("$servizio.scollega");
        }
    });
});

// Accesso con Google e con il provider OpenID Connect (spenti finché non si configurano)
foreach (['google' => AccessoGoogleController::class, 'oidc' => AccessoOidcController::class] as $servizio => $controller) {
    Route::get("/accesso/$servizio", [$controller, 'accedi'])
        ->middleware(['guest', "throttle:$servizio"])
        ->name("$servizio.accedi");
    // Senza sessione: aprirne una qui sostituirebbe quella di chi sta entrando
    Route::get("/accesso/$servizio/ritorno", [$controller, 'ritorno'])
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, EnsureUtenteAttivo::class, EnsureSuperAdmin2fa::class])
        ->name("$servizio.ritorno");
    Route::get("/accesso/$servizio/completa", [$controller, 'completa'])
        ->middleware("throttle:$servizio")
        ->name("$servizio.completa");
}
// Il server del provider avvisa che una persona è uscita: niente sessione né CSRF, conta la firma
Route::post('/accesso/oidc/uscita', [AccessoOidcController::class, 'uscita'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, EnsureUtenteAttivo::class, EnsureSuperAdmin2fa::class])
    ->middleware('throttle:oidc-uscita')
    ->name('oidc.uscita');
