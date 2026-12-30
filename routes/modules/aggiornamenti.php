<?php

use App\Http\Controllers\Admin\UpdateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Aggiornamenti applicazione (super_admin)
|--------------------------------------------------------------------------
| Pagina /aggiornamenti per controllare e applicare gli update in-app
| (dalla release GitHub o da un pacchetto caricato), seguire lo stato,
| sbloccare una manutenzione rimasta accesa. I backup si scaricano da /backup.
| L'accesso è ristretto al super_admin dal controller (isSuperAdmin),
| niente middleware 'tenant': l'update riguarda l'intera installazione.
*/
Route::middleware(['auth'])->prefix('aggiornamenti')->name('aggiornamenti.')->group(function (): void {
    Route::get('/', [UpdateController::class, 'index'])->name('index');
    Route::get('/controlla', [UpdateController::class, 'controlla'])->name('controlla');
    Route::get('/stato', [UpdateController::class, 'stato'])->name('stato');
    // Ogni limite ha il suo nome: senza, il contatore è uno solo per persona e
    // tre conferme sbagliate sul token fermerebbero anche l'aggiornamento
    Route::post('/applica', [UpdateController::class, 'aggiorna'])
        ->middleware('throttle:3,10,aggiornamenti-applica')
        ->name('applica');
    // Più largo di «applica»: qui contano anche le conferme sbagliate, che hanno
    // il loro limite di cinque tentativi (ConfermaIdentita)
    Route::post('/carica', [UpdateController::class, 'carica'])
        ->middleware('throttle:10,10,aggiornamenti-carica')
        ->name('carica');
    Route::post('/sblocca-manutenzione', [UpdateController::class, 'sbloccaManutenzione'])->name('sblocca');
    Route::post('/token', [UpdateController::class, 'salvaToken'])->middleware('throttle:10,10,aggiornamenti-token')->name('token');
});
