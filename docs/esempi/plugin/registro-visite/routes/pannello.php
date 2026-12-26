<?php

use Illuminate\Support\Facades\Route;
use Plugin\RegistroVisite\Http\VisiteController;

// Gli indirizzi iniziano con /plugin/registro-visite e i nomi con
// plugin.registro-visite. — ogni pagina dice chi la può aprire
Route::middleware('can:plugin.registro-visite.apri')->group(function (): void {
    Route::get('/', [VisiteController::class, 'index'])->name('index');
    Route::get('/socio/{socio}', [VisiteController::class, 'socio'])->name('socio');
    Route::post('/segna', [VisiteController::class, 'segna'])->name('segna');
});

Route::middleware('can:plugin.registro-visite.impostazioni')->group(function (): void {
    Route::get('/impostazioni', [VisiteController::class, 'impostazioni'])->name('impostazioni');
    Route::post('/impostazioni', [VisiteController::class, 'salva'])->name('salva');
});
