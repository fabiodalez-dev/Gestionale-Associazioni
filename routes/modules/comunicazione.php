<?php

use App\Http\Controllers\AreaSoci\ModuliController;
use App\Http\Controllers\Comunicazione\AnnuncioController;
use App\Http\Controllers\Comunicazione\BachecaSocioController;
use App\Http\Controllers\Comunicazione\CanaleTelegramController;
use App\Http\Controllers\Comunicazione\ConfigurazioniComunicazioneController;
use App\Http\Controllers\Comunicazione\FeedRssController;
use App\Http\Controllers\Comunicazione\LetteraController;
use App\Http\Controllers\Comunicazione\MessaggioSocioController;
use App\Http\Controllers\Comunicazione\NewsletterController;
use App\Http\Controllers\Comunicazione\NovitaPubblicheController;
use App\Http\Controllers\Comunicazione\SondaggiAccountController;
use App\Http\Controllers\Comunicazione\SondaggioController;
use App\Http\Controllers\Comunicazione\SondaggiSocioController;
use App\Http\Controllers\FrontendPubblico\ModuloPubblicoController;
use App\Http\Controllers\Moduli\ModuloOnlineController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use App\Http\Middleware\FrontendPubblico\AutenticaAccount;
use App\Http\Middleware\FrontendPubblico\EnsureAccountValido;
use App\Http\Middleware\FrontendPubblico\EnsureAccountVerificato;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use App\Http\Middleware\PaginaIncorporabile;
use Illuminate\Support\Facades\Route;
use Spatie\Honeypot\ProtectAgainstSpam;

/*
|--------------------------------------------------------------------------
| Modulo: comunicazione (piano Gestione 2, sezione B — f.7–f.12)
|--------------------------------------------------------------------------
|
| 1. Area admin (auth + tenant): bacheca annunci (f.7), newsletter da
|    annunci (f.8), sondaggi con risultati (f.11), toggle auguri di
|    compleanno (f.9), email diretta al socio dalla scheda (f.12).
| 2. Mini-sito pubblico (/a/{slug}, RisolviTenantPubblico): sezione
|    "Novità" (annunci pubblicati non solo-soci) + voto sondaggi
|    dall'area riservata account (guard 'account').
| 3. Area soci (guard 'socio'): bacheca completa (inclusi i solo_soci)
|    e voto sondaggi.
|
*/

// ---- Area amministrativa ----
Route::middleware(['auth', 'tenant'])->group(function (): void {
    // f.7 — bacheca annunci (CRUD)
    Route::get('/annunci', [AnnuncioController::class, 'index'])->name('annunci.index');
    Route::get('/annunci/nuovo', [AnnuncioController::class, 'create'])->name('annunci.create');
    Route::post('/annunci', [AnnuncioController::class, 'store'])->name('annunci.store');
    Route::get('/annunci/{annuncio}/modifica', [AnnuncioController::class, 'edit'])->name('annunci.edit');
    Route::put('/annunci/{annuncio}', [AnnuncioController::class, 'update'])->name('annunci.update');
    Route::delete('/annunci/{annuncio}', [AnnuncioController::class, 'destroy'])->name('annunci.destroy');

    // Addendum convocazioni — invio email ai soci attivi (notifiche in coda)
    Route::post('/annunci/{annuncio}/invia-convocazione', [AnnuncioController::class, 'inviaConvocazione'])
        ->name('annunci.invia-convocazione');

    // Canale Telegram (#288): anteprima e conferma
    Route::get('/annunci/{annuncio}/telegram', [CanaleTelegramController::class, 'annuncio'])->name('annunci.telegram.show');
    Route::post('/annunci/{annuncio}/telegram', [CanaleTelegramController::class, 'inviaAnnuncio'])->middleware('throttle:10,1')->name('annunci.telegram.invia');
    Route::get('/eventi/{evento}/telegram', [CanaleTelegramController::class, 'evento'])->name('eventi.telegram.show');
    Route::post('/eventi/{evento}/telegram', [CanaleTelegramController::class, 'inviaEvento'])->middleware('throttle:10,1')->name('eventi.telegram.invia');
    Route::get('/raccolte-fondi/{raccolta}/telegram', [CanaleTelegramController::class, 'raccolta'])->name('raccolte.telegram.show');
    Route::post('/raccolte-fondi/{raccolta}/telegram', [CanaleTelegramController::class, 'inviaRaccolta'])->middleware('throttle:10,1')->name('raccolte.telegram.invia');
    Route::get('/mansioni/{mansione}/telegram', [CanaleTelegramController::class, 'mansione'])->name('mansioni.telegram.show');
    Route::post('/mansioni/{mansione}/telegram', [CanaleTelegramController::class, 'inviaMansione'])->middleware('throttle:10,1')->name('mansioni.telegram.invia');

    // f.8 — newsletter composta da annunci pubblicati + storico invii
    Route::get('/newsletter', [NewsletterController::class, 'index'])->name('newsletter.index');
    Route::post('/newsletter/anteprima', [NewsletterController::class, 'anteprima'])->name('newsletter.anteprima');
    Route::post('/newsletter', [NewsletterController::class, 'store'])->name('newsletter.store');

    // Lettere su carta, etichette con gli indirizzi, consegna a mano
    Route::prefix('lettere')->name('lettere.')->group(function (): void {
        Route::get('/', [LetteraController::class, 'index'])->name('index');
        Route::post('/', [LetteraController::class, 'store'])->name('store');
        Route::get('/{lettera}', [LetteraController::class, 'show'])->name('show');
        Route::get('/{lettera}/download/lettere', [LetteraController::class, 'pdf'])->name('pdf');
        Route::get('/{lettera}/download/etichette', [LetteraController::class, 'etichette'])->name('etichette');
        Route::get('/{lettera}/download/consegna', [LetteraController::class, 'consegna'])->name('consegna');
        Route::delete('/{lettera}', [LetteraController::class, 'destroy'])->name('destroy');
    });

    // f.9 — toggle auguri di compleanno automatici (configurazioni)
    Route::post('/configurazioni/comunicazione', [ConfigurazioniComunicazioneController::class, 'update'])
        ->name('configurazioni.comunicazione');

    // Moduli online
    Route::get('/moduli-online', [ModuloOnlineController::class, 'index'])->name('moduli-online.index');
    Route::get('/moduli-online/nuovo', [ModuloOnlineController::class, 'create'])->name('moduli-online.create');
    Route::post('/moduli-online', [ModuloOnlineController::class, 'store'])->name('moduli-online.store');
    Route::delete('/moduli-online/risposte/{risposta}', [ModuloOnlineController::class, 'eliminaRisposta'])->name('moduli-online.risposte.destroy');
    Route::put('/moduli-online/risposte/{risposta}/istruttoria', [ModuloOnlineController::class, 'istruttoria'])->name('moduli-online.risposte.istruttoria');
    Route::get('/moduli-online/{modulo}', [ModuloOnlineController::class, 'show'])->name('moduli-online.show');
    Route::get('/moduli-online/{modulo}/modifica', [ModuloOnlineController::class, 'edit'])->name('moduli-online.edit');
    Route::put('/moduli-online/{modulo}', [ModuloOnlineController::class, 'update'])->name('moduli-online.update');
    Route::delete('/moduli-online/{modulo}', [ModuloOnlineController::class, 'destroy'])->name('moduli-online.destroy');
    Route::get('/moduli-online/{modulo}/export', [ModuloOnlineController::class, 'export'])->name('moduli-online.export');
    Route::get('/moduli-online/{modulo}/punti.geojson', [ModuloOnlineController::class, 'geojson'])->name('moduli-online.geojson');

    // f.11 — sondaggi (CRUD + risultati aggregati)
    Route::get('/sondaggi', [SondaggioController::class, 'index'])->name('sondaggi.index');
    Route::get('/sondaggi/nuovo', [SondaggioController::class, 'create'])->name('sondaggi.create');
    Route::post('/sondaggi', [SondaggioController::class, 'store'])->name('sondaggi.store');
    Route::get('/sondaggi/{sondaggio}', [SondaggioController::class, 'show'])->name('sondaggi.show');
    Route::get('/sondaggi/{sondaggio}/modifica', [SondaggioController::class, 'edit'])->name('sondaggi.edit');
    Route::put('/sondaggi/{sondaggio}', [SondaggioController::class, 'update'])->name('sondaggi.update');
    Route::delete('/sondaggi/{sondaggio}', [SondaggioController::class, 'destroy'])->name('sondaggi.destroy');

    // f.12 — email diretta al socio dalla scheda (modale oggetto+corpo)
    Route::post('/soci/{socio}/invia-email', [MessaggioSocioController::class, 'store'])
        ->name('soci.invia-email');
});

// ---- Mini-sito pubblico (/a/{slug}) ----
Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class)
    ->group(function (): void {
        // f.7 — elenco pubblico "Novità" (annunci pubblicati non solo-soci)
        Route::get('/novita', [NovitaPubblicheController::class, 'index'])->middleware(PaginaIncorporabile::class)->name('novita');

        // Issue #41: feed RSS 2.0 con i prossimi eventi pubblici e le novità
        Route::get('/feed.xml', FeedRssController::class)
            ->middleware('throttle:60,1')
            ->name('feed');

        // Compilazione dei moduli online
        Route::get('/moduli/{modulo}', [ModuloPubblicoController::class, 'show'])->whereUuid('modulo')->name('moduli.show');
        Route::post('/moduli/{modulo}', [ModuloPubblicoController::class, 'store'])->whereUuid('modulo')
            ->middleware([ProtectAgainstSpam::class, 'throttle:10,1'])->name('moduli.store');

        // f.11 — sondaggi votabili dall'area riservata account
        Route::prefix('account')
            ->name('account.')
            ->middleware([
                AutenticaAccount::class.':account',
                EnsureAccountValido::class,
                EnsureAccountVerificato::class,
            ])->group(function (): void {
                Route::get('/sondaggi', [SondaggiAccountController::class, 'index'])->name('sondaggi');
                Route::post('/sondaggi/{sondaggio}/vota', [SondaggiAccountController::class, 'vota'])
                    ->middleware('throttle:20,1')
                    ->name('sondaggi.vota');
            });
    });

// ---- Area soci (guard 'socio') ----
Route::prefix('area-soci')
    ->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function (): void {
        // f.7 — bacheca completa (inclusi gli annunci solo_soci)
        Route::get('/bacheca', [BachecaSocioController::class, 'index'])->name('bacheca');

        // Moduli online
        Route::get('/moduli', [ModuliController::class, 'index'])->name('moduli');
        Route::get('/moduli/{modulo}', [ModuliController::class, 'show'])->whereUuid('modulo')->name('moduli.show');
        Route::post('/moduli/{modulo}', [ModuliController::class, 'store'])->whereUuid('modulo')->middleware('throttle:10,1')->name('moduli.store');

        // f.11 — sondaggi aperti + voto
        Route::get('/sondaggi', [SondaggiSocioController::class, 'index'])->name('sondaggi');
        Route::post('/sondaggi/{sondaggio}/vota', [SondaggiSocioController::class, 'vota'])
            ->middleware('throttle:20,1')
            ->name('sondaggi.vota');
    });
