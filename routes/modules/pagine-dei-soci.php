<?php

use App\Http\Controllers\Membri\DocumentiSociController;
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
