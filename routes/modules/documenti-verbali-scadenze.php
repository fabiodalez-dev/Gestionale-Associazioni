<?php

use App\Http\Controllers\DocumentiVerbaliScadenze\ConsultazioneController;
use App\Http\Controllers\DocumentiVerbaliScadenze\DocumentoController;
use App\Http\Controllers\DocumentiVerbaliScadenze\DocumentoSocioController;
use App\Http\Controllers\DocumentiVerbaliScadenze\FirmaVerbaleController;
use App\Http\Controllers\DocumentiVerbaliScadenze\LibroVerbaliController;
use App\Http\Controllers\DocumentiVerbaliScadenze\ScadenzaController;
use App\Http\Controllers\DocumentiVerbaliScadenze\VerbaleController;
use App\Http\Controllers\FrontendPubblico\TrasparenzaController;
use App\Http\Controllers\Membri\DocumentiSociController;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use App\Http\Middleware\PaginaIncorporabile;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: documenti-verbali-scadenze
|--------------------------------------------------------------------------
|
| Documenti associazione e fascicolo socio (medialibrary + download firmati
| temporanei, miglioramento 16), verbali con firmatari e PDF, scadenze con
| promemoria, soft delete e cestino (miglioramento 11).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {

    // ----- Documenti associazione (spec §1) -----
    Route::prefix('documenti')->name('documenti.')->group(function () {
        Route::get('/', [DocumentoController::class, 'index'])->name('index');
        Route::post('/', [DocumentoController::class, 'store'])->name('store');
        Route::get('cestino', [DocumentoController::class, 'cestino'])->name('cestino');
        Route::post('cestina', [DocumentoController::class, 'cestina'])->name('cestina');
        Route::post('{id}/ripristina', [DocumentoController::class, 'ripristina'])->name('ripristina');
        Route::delete('{id}/definitivo', [DocumentoController::class, 'eliminaDefinitivamente'])->name('elimina-definitivamente');
        Route::get('{documento}/download', [DocumentoController::class, 'download'])->name('download');
        Route::post('{documento}/link-temporaneo', [DocumentoController::class, 'linkTemporaneo'])->name('link-temporaneo');
        // Addendum Trasparenza: pubblica/rimuove il documento dal mini-sito
        Route::post('{documento}/trasparenza', [DocumentoController::class, 'trasparenza'])->name('trasparenza');
        Route::post('{documento}/visibilita', [DocumentoController::class, 'visibilita'])->name('visibilita');
        Route::delete('{documento}', [DocumentoController::class, 'destroy'])->name('destroy');
    });

    // ----- Documenti fascicolo socio (estensione §6.1) -----
    Route::prefix('documenti-socio')->name('documenti-socio.')->group(function () {
        Route::get('/', [DocumentoSocioController::class, 'index'])->name('index');
        Route::post('/', [DocumentoSocioController::class, 'store'])->name('store');
        Route::post('{id}/ripristina', [DocumentoSocioController::class, 'ripristina'])->name('ripristina');
        Route::get('{documento}/download', [DocumentoSocioController::class, 'download'])->name('download');
        Route::post('{documento}/link-temporaneo', [DocumentoSocioController::class, 'linkTemporaneo'])->name('link-temporaneo');
        Route::delete('{documento}', [DocumentoSocioController::class, 'destroy'])->name('destroy');
    });

    // ----- Verbali (spec §2) -----
    Route::prefix('verbali')->name('verbali.')->group(function () {
        Route::get('/', [VerbaleController::class, 'index'])->name('index');
        Route::post('/', [VerbaleController::class, 'store'])->name('store');
        Route::get('cestino', [VerbaleController::class, 'cestino'])->name('cestino');
        // Libro dei verbali: preparato in coda, link firmato dalla notifica
        Route::post('libro', [LibroVerbaliController::class, 'store'])->name('libro.store');
        Route::get('libro/{lotto}/scarica', [LibroVerbaliController::class, 'scarica'])->whereUuid('lotto')->middleware('signed')->name('libro.scarica');
        Route::post('{id}/ripristina', [VerbaleController::class, 'ripristina'])->name('ripristina');
        Route::delete('{id}/definitivo', [VerbaleController::class, 'eliminaDefinitivamente'])->name('elimina-definitivamente');
        Route::post('{verbale}/approva', [VerbaleController::class, 'approva'])->name('approva');
        Route::post('{verbale}/visibilita', [VerbaleController::class, 'visibilita'])->name('visibilita');
        Route::post('{verbale}/riapri', [VerbaleController::class, 'riapri'])->name('riapri');
        Route::get('{verbale}/pdf', [VerbaleController::class, 'pdf'])->name('pdf');
        Route::post('{verbale}/firmatari', [VerbaleController::class, 'storeFirmatario'])->name('firmatari.store');
        Route::post('{verbale}/firmatari/{firmatario}/invita', [VerbaleController::class, 'invitaFirmatario'])->name('firmatari.invita');
        Route::post('{verbale}/firmatari/{firmatario}/firma', [VerbaleController::class, 'firmaFirmatario'])->name('firmatari.firma');
        Route::delete('{verbale}/firmatari/{firmatario}', [VerbaleController::class, 'destroyFirmatario'])->name('firmatari.destroy');
        Route::put('{verbale}', [VerbaleController::class, 'update'])->name('update');
        Route::delete('{verbale}', [VerbaleController::class, 'destroy'])->name('destroy');
    });

    // ----- Richieste dei soci di vedere i libri sociali -----
    Route::prefix('consultazioni')->name('consultazioni.')->group(function () {
        Route::get('/', [ConsultazioneController::class, 'index'])->name('index');
        Route::put('/', [ConsultazioneController::class, 'impostazioni'])->name('impostazioni');
        Route::get('{richiesta}', [ConsultazioneController::class, 'show'])->name('show');
        Route::put('{richiesta}', [ConsultazioneController::class, 'update'])->name('update');
    });

    // ----- Scadenze (spec §3) -----
    Route::prefix('scadenze')->name('scadenze.')->group(function () {
        Route::get('/', [ScadenzaController::class, 'index'])->name('index');
        Route::post('/', [ScadenzaController::class, 'store'])->name('store');
        Route::get('esporta-csv', [ScadenzaController::class, 'esportaCsv'])->name('esporta-csv');
        Route::post('{scadenza}/completa', [ScadenzaController::class, 'completa'])->name('completa');
        Route::put('{scadenza}', [ScadenzaController::class, 'update'])->name('update');
        Route::delete('{scadenza}', [ScadenzaController::class, 'destroy'])->name('destroy');
    });
});

/*
| Rotte pubbliche (senza auth): download via URL firmato temporaneo
| (miglioramento 16). La validità/scadenza è garantita dal middleware 'signed'.
*/
Route::get('condivisi/documenti/{id}', [DocumentoController::class, 'downloadPubblico'])
    ->middleware('signed')
    ->name('documenti.download-pubblico');

Route::get('condivisi/documenti-socio/{id}', [DocumentoSocioController::class, 'downloadPubblico'])
    ->middleware('signed')
    ->name('documenti-socio.download-pubblico');

Route::get('condivisi/copie/{id}', [DocumentiSociController::class, 'copia'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('consultazioni.copia');

/*
| Firma di un verbale dal link personale ricevuto via email. Limiti con nome
| proprio, come per «firma/{firma}»: aprire la pagina non consuma i codici.
*/
Route::prefix('firma-verbale/{firmatario}')->name('firma-verbale.')->middleware(['signed', 'throttle:30,1'])->whereUuid('firmatario')->group(function (): void {
    Route::get('/', [FirmaVerbaleController::class, 'show'])->name('show');
    Route::get('/allegati/{media}', [FirmaVerbaleController::class, 'allegato'])->whereNumber('media')->name('allegato');
    Route::post('/codice', [FirmaVerbaleController::class, 'codice'])->middleware('throttle:5,1,firma-verbale-codice')->name('codice');
    Route::post('/conferma', [FirmaVerbaleController::class, 'firma'])->middleware('throttle:10,1,firma-verbale-conferma')->name('firma');
});

/*
| Addendum Trasparenza — mini-sito pubblico (/a/{slug}): elenco dei
| documenti pubblicati dall'admin e download anonimo (SOLO pubblico=true
| e del tenant; {documento} è un parametro stringa risolto nel controller
| sotto il tenant dello slug → 404 uniforme).
*/
Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class)
    ->group(function (): void {
        Route::get('/trasparenza', [TrasparenzaController::class, 'index'])->middleware(PaginaIncorporabile::class)->name('trasparenza');
        Route::get('/trasparenza.{formato}', [TrasparenzaController::class, 'esporta'])
            ->whereIn('formato', ['csv', 'json', 'elenchi', 'indicatori'])
            ->name('trasparenza.esporta');
        Route::get('/trasparenza/{documento}/download', [TrasparenzaController::class, 'download'])
            ->name('trasparenza.download');
        Route::get('/trasparenza/{documento}/file', [TrasparenzaController::class, 'apri'])
            ->name('trasparenza.apri');
    });
