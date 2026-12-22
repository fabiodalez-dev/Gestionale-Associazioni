<?php

use App\Http\Controllers\Comunicazione\ConvenzioneController;
use App\Http\Controllers\Moduli\FirmaPubblicaController;
use App\Http\Controllers\Moduli\RichiestaFirmaController;
use App\Http\Controllers\Soci\MaterialeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: servizi ai soci (convenzioni, divise e materiale, firma con codice)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::prefix('convenzioni')->name('convenzioni.')->controller(ConvenzioneController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{convenzione}/modifica', 'edit')->name('edit');
        Route::put('/{convenzione}', 'update')->name('update');
        Route::delete('/{convenzione}', 'destroy')->name('destroy');
    });

    Route::prefix('materiale')->name('materiale.')->controller(MaterialeController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{articolo}', 'show')->name('show');
        Route::put('/{articolo}', 'update')->name('update');
        Route::delete('/{articolo}', 'destroy')->name('destroy');
        Route::post('/{articolo}/assegna', 'assegna')->name('assegna');
        Route::put('/{articolo}/consegne/{consegna}', 'consegna')->name('consegne.update');
        Route::delete('/{articolo}/consegne/{consegna}', 'togli')->name('consegne.destroy');
    });

    Route::prefix('documenti-da-firmare')->name('firme.')->controller(RichiestaFirmaController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{richiesta}', 'show')->name('show');
        Route::post('/{richiesta}/destinatari', 'invita')->name('invita');
        Route::delete('/{richiesta}', 'destroy')->name('destroy');
        Route::get('/{richiesta}/download', 'download')->name('download');
        Route::get('/{richiesta}/pdf', 'pdf')->name('pdf');
    });
});

// Link personale ricevuto via email: la firma dell'URL sostituisce il login
Route::prefix('firma/{firma}')->name('firma.')->middleware(['signed', 'throttle:30,1'])->whereUuid('firma')->controller(FirmaPubblicaController::class)->group(function (): void {
    Route::get('/', 'show')->name('show');
    Route::get('/pdf', 'documento')->name('documento');
    Route::post('/codice', 'codice')->middleware('throttle:5,1')->name('codice');
    Route::post('/conferma', 'firma')->middleware('throttle:10,1')->name('firma');
    Route::post('/rifiuta', 'rifiuta')->name('rifiuta');
});
