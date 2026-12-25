<?php

use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BackupFuoriServerController;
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
    Route::prefix('fuori-server')->name('fuori.')->middleware('throttle:20,1')->group(function (): void {
        Route::put('/', [BackupFuoriServerController::class, 'update'])->name('update');
        Route::post('/prova', [BackupFuoriServerController::class, 'prova'])->name('prova');
        Route::post('/impronta', [BackupFuoriServerController::class, 'impronta'])->name('impronta');
        Route::post('/spegni', [BackupFuoriServerController::class, 'spegni'])->name('spegni');
        Route::post('/{esecuzione}/riprova', [BackupFuoriServerController::class, 'riprova'])->whereUuid('esecuzione')->name('riprova');
    });
});
