<?php

use App\Http\Controllers\Admin\BackupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Backup dell'installazione (super_admin)
|--------------------------------------------------------------------------
| Elenco, richiesta e scarico degli archivi. L'accesso è ristretto al
| super_admin dal controller: un archivio contiene tutte le associazioni.
*/
Route::middleware(['auth'])->prefix('backup')->name('backup.')->group(function (): void {
    Route::get('/', [BackupController::class, 'index'])->name('index');
    Route::post('/', [BackupController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::post('/scarica', [BackupController::class, 'scarica'])->name('scarica');
});
