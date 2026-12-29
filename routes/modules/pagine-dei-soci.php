<?php

use App\Http\Controllers\Membri\AppuntamentiController;
use App\Http\Controllers\Membri\DocumentiSociController;
use App\Http\Controllers\Membri\PassaggiController;
use App\Http\Controllers\Membri\PrestitiController;
use App\Http\Controllers\Membri\RecessoController;
use App\Http\Controllers\Membri\SegreteriaController;
use App\Http\Controllers\Membri\TestiSociController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use App\Http\Middleware\FrontendPubblico\AutenticaAccount;
use App\Http\Middleware\FrontendPubblico\EnsureAccountValido;
use App\Http\Middleware\FrontendPubblico\EnsureAccountVerificato;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use App\Http\Middleware\FrontendPubblico\RisolviTutela;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Pagine dei soci, uguali nelle tre aree
|--------------------------------------------------------------------------
|
| Area soci, account del sito collegato a un socio e account di chi ha la
| tutela di un minorenne. Il socio lo risolve App\Support\SocioInPagina.
|
*/

$pagineDeiSoci = function (): void {
    Route::get('/documenti', [DocumentiSociController::class, 'index'])->name('documenti');
    Route::get('/documenti/{documento}/download', [DocumentiSociController::class, 'documento'])
        ->whereUuid('documento')->name('documenti.download');
    Route::get('/verbali/{verbale}/pdf', [DocumentiSociController::class, 'verbale'])
        ->whereUuid('verbale')->name('verbali.pdf');
    Route::post('/consultazioni', [DocumentiSociController::class, 'richiedi'])
        ->middleware('throttle:10,1')->name('consultazioni.store');
    Route::get('/testi/{versione}', [TestiSociController::class, 'show'])->whereUuid('versione')->name('testi.show');
    Route::post('/testi/{versione}', [TestiSociController::class, 'conferma'])
        ->whereUuid('versione')->middleware('throttle:20,1')->name('testi.conferma');
    Route::post('/consensi', [TestiSociController::class, 'consenso'])
        ->middleware('throttle:20,1')->name('consensi.rispondi');
    Route::get('/segreteria', [SegreteriaController::class, 'index'])->name('segreteria');
    Route::post('/segreteria', [SegreteriaController::class, 'store'])->middleware('throttle:10,1')->name('segreteria.store');
    Route::post('/segreteria/{richiesta}', [SegreteriaController::class, 'rispondi'])
        ->whereUuid('richiesta')->middleware('throttle:10,1')->name('segreteria.rispondi');
    Route::get('/segreteria/{messaggio}/file', [SegreteriaController::class, 'file'])->whereUuid('messaggio')->name('segreteria.file');
    Route::get('/appuntamenti', [AppuntamentiController::class, 'index'])->name('appuntamenti');
    Route::post('/appuntamenti', [AppuntamentiController::class, 'store'])->middleware('throttle:20,1')->name('appuntamenti.store');
    Route::delete('/appuntamenti/{appuntamento}', [AppuntamentiController::class, 'disdici'])->whereUuid('appuntamento')->name('appuntamenti.disdici');
    Route::get('/appuntamenti/{appuntamento}/calendario.ics', [AppuntamentiController::class, 'calendario'])
        ->whereUuid('appuntamento')->name('appuntamenti.calendario');
    Route::get('/passaggi', [PassaggiController::class, 'index'])->name('passaggi');
    Route::post('/passaggi', [PassaggiController::class, 'store'])->middleware('throttle:20,1')->name('passaggi.store');
    Route::delete('/passaggi/{passaggio}', [PassaggiController::class, 'destroy'])->whereUuid('passaggio')->name('passaggi.destroy');
    Route::post('/passaggi/{passaggio}/posti', [PassaggiController::class, 'sali'])->whereUuid('passaggio')->middleware('throttle:20,1')->name('passaggi.sali');
    Route::delete('/passaggi/posti/{posto}', [PassaggiController::class, 'libera'])->whereUuid('posto')->name('passaggi.libera');
    Route::get('/prestiti', [PrestitiController::class, 'index'])->name('prestiti');
    Route::post('/prestiti', [PrestitiController::class, 'store'])->middleware('throttle:20,1')->name('prestiti.store');
    Route::delete('/prestiti/richieste/{richiesta}', [PrestitiController::class, 'rinuncia'])->whereUuid('richiesta')->name('prestiti.rinuncia');
    Route::post('/prestiti/{prestito}/proroga', [PrestitiController::class, 'proroga'])
        ->whereUuid('prestito')->middleware('throttle:20,1')->name('prestiti.proroga');
    Route::get('/prestiti/{bene}/foto', [PrestitiController::class, 'foto'])->whereUuid('bene')->name('prestiti.foto');
    Route::get('/recesso', [RecessoController::class, 'show'])->name('recesso');
    Route::post('/recesso', [RecessoController::class, 'store'])->middleware('throttle:10,1')->name('recesso.store');
    Route::delete('/recesso', [RecessoController::class, 'ritira'])->middleware('throttle:10,1')->name('recesso.ritira');
};

Route::prefix('area-soci')->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group($pagineDeiSoci);

Route::prefix('a/{associazione:slug}/account')->name('pubblico.account.')
    ->middleware([RisolviTenantPubblico::class, AutenticaAccount::class.':account', EnsureAccountValido::class, EnsureAccountVerificato::class])
    ->group(function () use ($pagineDeiSoci): void {
        $pagineDeiSoci();
        Route::prefix('tutele/{tutela}')->name('tutele.')->middleware(RisolviTutela::class)->group($pagineDeiSoci);
    });

// Link ricevuto per email, per chi non entra: si conferma con il pulsante, non aprendolo
Route::get('condivisi/testi/{versione}/{socio}', [TestiSociController::class, 'link'])
    ->whereUuid(['versione', 'socio'])->middleware(['signed', 'throttle:30,1'])->name('testi.link');
Route::post('condivisi/testi/{versione}/{socio}', [TestiSociController::class, 'confermaLink'])
    ->whereUuid(['versione', 'socio'])->middleware(['signed', 'throttle:30,1'])->name('testi.link.conferma');

Route::get('condivisi/recesso/{richiesta}', [RecessoController::class, 'link'])
    ->whereUuid('richiesta')->middleware(['signed', 'throttle:30,1'])->name('recesso.link');
Route::post('condivisi/recesso/{richiesta}', [RecessoController::class, 'confermaLink'])
    ->whereUuid('richiesta')->middleware(['signed', 'throttle:30,1'])->name('recesso.link.conferma');
