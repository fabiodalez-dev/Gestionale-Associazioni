<?php

use App\Http\Controllers\Installer\BenvenutoController;
use App\Http\Controllers\Installer\InstallerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Installer web (wizard /install)
|--------------------------------------------------------------------------
| Raggiungibile solo finché non esiste il lock file (middleware
| EnsureInstalled, in prepend sul gruppo web). I POST sono rate-limited.
| Tre step: requisiti, database, super admin. Lo step admin scrive il lock,
| autentica l'amministratore e porta alla pagina di benvenuto, fuori da
| /install.
*/
Route::prefix('install')->name('installer.')->group(function () {
    Route::get('/', [InstallerController::class, 'requirements'])->name('requirements');
    // Sempre raggiungibile finché l'app non è installata, anche con il
    // wizard rivendicato da un altro browser
    Route::get('/diagnosi', [InstallerController::class, 'diagnosi'])
        ->middleware('throttle:30,1')->name('diagnosi');
    Route::get('/database', [InstallerController::class, 'database'])->name('database');
    Route::post('/database/test', [InstallerController::class, 'databaseTest'])
        ->middleware('throttle:20,1')->name('database.test');
    Route::post('/database', [InstallerController::class, 'databaseStore'])
        ->middleware('throttle:10,1')->name('database.store');
    Route::get('/admin', [InstallerController::class, 'admin'])->name('admin');
    Route::post('/admin', [InstallerController::class, 'adminStore'])
        ->middleware('throttle:10,1')->name('admin.store');
});

// Prima pagina dopo l'installazione (super admin già autenticato)
Route::middleware('auth')->get('/benvenuto', BenvenutoController::class)->name('benvenuto');
