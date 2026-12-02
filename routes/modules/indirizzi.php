<?php

use App\Http\Controllers\IndirizziController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: indirizzi (issue #60)
|--------------------------------------------------------------------------
|
| Comuni per CAP e ricerca dei comuni per nome dal dataset locale, per i
| form del gestionale. Le stesse rotte esistono nell'area soci
| (02-area-soci.php) e nel sito pubblico /a/{slug} (03-frontend-pubblico.php).
|
*/

Route::middleware(['auth', 'throttle:120,1'])->prefix('indirizzi')->name('indirizzi.')->group(function () {
    Route::get('/cap/{cap}', [IndirizziController::class, 'cap'])->where('cap', '[0-9]{1,5}')->name('cap');
    Route::get('/comuni', [IndirizziController::class, 'comuni'])->name('comuni');
});

// Registrazione di una nuova associazione (ospiti, fuori da ogni tenant):
// solo la ricerca del comune per compilare la provincia
Route::middleware('throttle:30,1')
    ->get('/indirizzi/pubblici/comuni', [IndirizziController::class, 'comuni'])
    ->name('indirizzi.pubblici.comuni');
