<?php

use App\Http\Controllers\AspettoController;
use App\Http\Controllers\Auth\AccessoGoogleController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\RiepilogoController;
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

    // Selettore associazione del super_admin (sidebar)
    Route::post('/tenant/switch', TenantSwitchController::class)->name('tenant.switch');

    // Collegamento dell'account Google, sempre dopo la conferma della password
    Route::middleware('password.confirm')->group(function () {
        Route::get('/profilo/google/collega', [AccessoGoogleController::class, 'collega'])
            ->middleware('throttle:google')
            ->name('google.collega');
        Route::delete('/profilo/google', [AccessoGoogleController::class, 'scollega'])->name('google.scollega');
    });
});

// Accesso con Google (spento finché non si configura)
Route::get('/accesso/google', [AccessoGoogleController::class, 'accedi'])
    ->middleware(['guest', 'throttle:google'])
    ->name('google.accedi');
// Senza sessione: aprirne una qui sostituirebbe quella di chi sta entrando
Route::get('/accesso/google/ritorno', [AccessoGoogleController::class, 'ritorno'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, EnsureUtenteAttivo::class, EnsureSuperAdmin2fa::class])
    ->name('google.ritorno');
Route::get('/accesso/google/completa', [AccessoGoogleController::class, 'completa'])
    ->middleware('throttle:google')
    ->name('google.completa');
