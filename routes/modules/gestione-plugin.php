<?php

use App\Http\Controllers\Admin\GestionePluginController;
use App\Http\Controllers\RisorsaPluginController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Plugin (super_admin)
|--------------------------------------------------------------------------
| Elenco dei plugin nella cartella plugins/, con accensione, spegnimento e
| permessi. Le pagine dei plugin stanno invece sotto /plugin/<nome>. L'accesso
| è ristretto al super_admin dal controller, come /aggiornamenti.
*/
Route::middleware(['auth'])->prefix('gestione-plugin')->name('gestione-plugin.')->group(function (): void {
    Route::get('/', [GestionePluginController::class, 'index'])->name('index');
    Route::post('/{nome}/accendi', [GestionePluginController::class, 'accendi'])->middleware('throttle:10,1')->name('accendi');
    Route::post('/{nome}/spegni', [GestionePluginController::class, 'spegni'])->name('spegni');
    Route::put('/{nome}/permessi', [GestionePluginController::class, 'permessi'])->name('permessi');
    Route::put('/{nome}/ambito', [GestionePluginController::class, 'ambito'])->name('ambito');
});

// Stili, script e immagini dei plugin accesi
Route::get('/plugin/{nome}/risorse/{percorso}', RisorsaPluginController::class)->middleware('auth')->where('percorso', '.+')->name('plugin.risorsa');
