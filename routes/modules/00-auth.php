<?php

use App\Http\Controllers\AspettoController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\SessioniStaffController;
use App\Http\Controllers\Auth\TenantSwitchController;
use Illuminate\Support\Facades\Route;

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

    // «Dove sei connesso»: chiude gli altri accessi della persona
    Route::delete('/profilo/dispositivi', [SessioniStaffController::class, 'chiudiTutte'])->name('profile.dispositivi.chiudi-tutti');
    Route::delete('/profilo/dispositivi/{sessione}', [SessioniStaffController::class, 'chiudi'])->whereUuid('sessione')->name('profile.dispositivi.chiudi');
    Route::put('/profilo/aspetto', AspettoController::class)->defaults('guardia', 'web')->name('profile.aspetto');
    Route::get('/profilo/dati-personali', [ProfileController::class, 'dati'])->name('profile.dati');

    // Selettore associazione del super_admin (sidebar)
    Route::post('/tenant/switch', TenantSwitchController::class)->name('tenant.switch');
});
