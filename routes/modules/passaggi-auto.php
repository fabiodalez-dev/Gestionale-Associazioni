<?php

use App\Http\Controllers\EventiVita\PassaggioAutoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Passaggi in auto
|--------------------------------------------------------------------------
|
| Quadro per chi organizza, con i permessi eventi.*. Le pagine dei soci sono in
| pagine-dei-soci.php.
|
*/

Route::middleware(['auth', 'tenant'])->prefix('passaggi-auto')->name('passaggi.')->group(function (): void {
    Route::get('/', [PassaggioAutoController::class, 'index'])->name('index');
    Route::put('/', [PassaggioAutoController::class, 'impostazioni'])->name('impostazioni');
});
