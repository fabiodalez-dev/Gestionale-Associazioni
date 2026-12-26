<?php

use App\Http\Controllers\Attestati\AttestatiSocioController;
use App\Http\Controllers\Attestati\AttestatoPartecipazioneController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: attestati di partecipazione
|--------------------------------------------------------------------------
|
| Le stesse pagine per un evento e per un corso; l'area account del sito
| ha le sue rotte in 03-frontend-pubblico.php.
|
*/

foreach (['eventi' => 'evento', 'corsi' => 'corso'] as $tipo => $parametro) {
    Route::middleware(['auth', 'tenant', ...($tipo === 'corsi' ? ['corsi'] : [])])->prefix($tipo.'/{'.$parametro.'}/attestati')->name($tipo.'.attestati.')->group(function () use ($parametro): void {
        Route::get('/', [AttestatoPartecipazioneController::class, $parametro])->name('index');
        Route::put('/', [AttestatoPartecipazioneController::class, 'modello'])->name('modello');
        Route::post('/', [AttestatoPartecipazioneController::class, 'store'])->name('store');
        Route::post('/invia', [AttestatoPartecipazioneController::class, 'invia'])->name('invia');
        Route::get('/pdf', [AttestatoPartecipazioneController::class, 'scaricaTutti'])->name('pdf');
        Route::get('/{attestato}/pdf', [AttestatoPartecipazioneController::class, 'scarica'])->name('scarica');
        Route::delete('/{attestato}', [AttestatoPartecipazioneController::class, 'destroy'])->name('destroy');
    });
}

Route::prefix('area-soci')->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function (): void {
        Route::get('/attestati', [AttestatiSocioController::class, 'index'])->name('attestati');
        Route::get('/attestati/{attestato}/pdf', [AttestatiSocioController::class, 'areaSoci'])->name('attestati.pdf');
    });

// Link dell'email, senza accesso: la firma vale 30 giorni
Route::get('/attestati/{attestato}/pdf', [AttestatiSocioController::class, 'link'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('attestati.scarica');
