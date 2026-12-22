<?php

use App\Http\Controllers\Adempimenti\BandoController;
use App\Http\Controllers\Adempimenti\PraticaRegistroController;
use App\Http\Controllers\Adempimenti\ProtocolloController;
use App\Http\Controllers\Adempimenti\RegistriPrivacyController;
use App\Http\Controllers\Adempimenti\RegistroVolontariController;
use App\Http\Controllers\Adempimenti\SafeguardingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: adempimenti (registro volontari, protocollo, pratiche dei registri,
| safeguarding, registri privacy, bandi)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::prefix('registro-volontari')->name('registro-volontari.')->controller(RegistroVolontariController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/pdf', 'pdf')->name('pdf');
        Route::get('/export', 'export')->name('export');
        Route::post('/polizze', 'polizza')->name('polizze.store');
        Route::delete('/polizze/{polizza}', 'eliminaPolizza')->name('polizze.destroy');
        Route::get('/{volontario}/modifica', 'edit')->name('edit');
        Route::put('/{volontario}', 'update')->name('update');
    });

    Route::prefix('protocollo')->name('protocollo.')->controller(ProtocolloController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/pdf', 'pdf')->name('pdf');
        Route::post('/{registrazione}/annulla', 'annulla')->name('annulla');
    });

    Route::prefix('pratiche-registri')->name('pratiche.')->controller(PraticaRegistroController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{pratica}', 'show')->name('show');
        Route::put('/{pratica}', 'update')->name('update');
        Route::delete('/{pratica}', 'destroy')->name('destroy');
        Route::get('/{pratica}/export', 'export')->name('export');
    });

    Route::prefix('safeguarding')->name('safeguarding.')->middleware('asd')->controller(SafeguardingController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/responsabile', 'nomina')->name('responsabile.store');
        Route::put('/responsabile/{responsabile}', 'aggiorna')->name('responsabile.update');
        Route::post('/documenti', 'documento')->name('documenti.store');
        Route::post('/documenti/{documento}/pubblica', 'pubblica')->name('documenti.pubblica');
        Route::delete('/documenti/{documento}', 'eliminaDocumento')->name('documenti.destroy');
        Route::get('/segnalazioni', 'segnalazioni')->name('segnalazioni');
        Route::put('/segnalazioni/{segnalazione}', 'rispondi')->name('segnalazioni.update');
        Route::post('/segnalazioni/{segnalazione}/passa', 'passa')->name('segnalazioni.passa');
    });

    Route::prefix('registri-privacy')->name('privacy-registri.')->controller(RegistriPrivacyController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/tipici', 'tipici')->name('tipici');
        Route::get('/pdf', 'pdf')->name('pdf');
        Route::post('/violazioni', 'violazione')->name('violazioni.store');
        Route::get('/violazioni/{violazione}', 'modificaViolazione')->name('violazioni.edit');
        Route::put('/violazioni/{violazione}', 'aggiornaViolazione')->name('violazioni.update');
        Route::get('/{trattamento}/modifica', 'edit')->name('edit');
        Route::put('/{trattamento}', 'update')->name('update');
        Route::delete('/{trattamento}', 'destroy')->name('destroy');
    });

    Route::prefix('bandi')->name('bandi.')->controller(BandoController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{bando}', 'show')->name('show');
        Route::put('/{bando}', 'update')->name('update');
        Route::delete('/{bando}', 'destroy')->name('destroy');
        Route::post('/{bando}/spese', 'imputa')->name('spese.store');
        Route::delete('/{bando}/spese/{spesa}', 'togli')->name('spese.destroy');
        Route::get('/{bando}/pdf', 'pdf')->name('pdf');
    });
});
