<?php

use App\Http\Controllers\Adempimenti\BandoController;
use App\Http\Controllers\Adempimenti\ConservazioneController;
use App\Http\Controllers\Adempimenti\ElencoTrasparenzaController;
use App\Http\Controllers\Adempimenti\PraticaRegistroController;
use App\Http\Controllers\Adempimenti\ProtocolloController;
use App\Http\Controllers\Adempimenti\RegistriPrivacyController;
use App\Http\Controllers\Adempimenti\RegistroVolontariController;
use App\Http\Controllers\Adempimenti\RichiestaInteressatoController;
use App\Http\Controllers\Adempimenti\SafeguardingController;
use App\Http\Controllers\Adempimenti\SinistroController;
use App\Http\Controllers\Adempimenti\SoglieController;
use App\Http\Controllers\Adempimenti\TestiController;
use App\Http\Controllers\Beneficiari\BeneficiarioController;
use App\Http\Controllers\Beneficiari\InterventoController;
use App\Http\Middleware\EnsureBeneficiariAttivi;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: adempimenti (registro volontari, protocollo, pratiche dei registri,
| safeguarding, registri privacy, bandi)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::prefix('registro-volontari')->name('registro-volontari.')->group(function (): void {
        Route::get('/', [RegistroVolontariController::class, 'index'])->name('index');
        Route::post('/', [RegistroVolontariController::class, 'store'])->name('store');
        Route::get('/pdf', [RegistroVolontariController::class, 'pdf'])->name('pdf');
        Route::get('/export', [RegistroVolontariController::class, 'export'])->name('export');
        Route::post('/polizze', [RegistroVolontariController::class, 'polizza'])->name('polizze.store');
        Route::put('/polizze/{polizza}', [RegistroVolontariController::class, 'aggiornaPolizza'])->name('polizze.update');
        Route::delete('/polizze/{polizza}', [RegistroVolontariController::class, 'eliminaPolizza'])->name('polizze.destroy');
        Route::get('/{volontario}/modifica', [RegistroVolontariController::class, 'edit'])->name('edit');
        Route::put('/{volontario}', [RegistroVolontariController::class, 'update'])->name('update');
    });

    Route::prefix('infortuni')->name('infortuni.')->group(function (): void {
        Route::get('/', [SinistroController::class, 'index'])->name('index');
        Route::post('/', [SinistroController::class, 'store'])->name('store');
        Route::get('/nuovo', [SinistroController::class, 'create'])->name('create');
        Route::get('/pdf', [SinistroController::class, 'registroPdf'])->name('registro');
        Route::get('/{sinistro}', [SinistroController::class, 'edit'])->name('edit');
        Route::put('/{sinistro}', [SinistroController::class, 'update'])->name('update');
        Route::delete('/{sinistro}', [SinistroController::class, 'destroy'])->name('destroy');
        Route::post('/{sinistro}/protocollo', [SinistroController::class, 'protocollo'])->name('protocollo');
        Route::get('/{sinistro}/pdf', [SinistroController::class, 'denunciaPdf'])->name('denuncia');
    });

    Route::prefix('beneficiari')->name('beneficiari.')->middleware(EnsureBeneficiariAttivi::class)->group(function (): void {
        Route::get('/', [BeneficiarioController::class, 'index'])->name('index');
        Route::post('/', [BeneficiarioController::class, 'store'])->name('store');
        Route::get('/nuovo', [BeneficiarioController::class, 'create'])->name('create');
        Route::get('/servizio', [InterventoController::class, 'consegna'])->name('consegna');
        Route::get('/numeri', [InterventoController::class, 'numeri'])->name('numeri');
        Route::get('/numeri/export', [InterventoController::class, 'export'])->name('export');
        Route::post('/tipi', [InterventoController::class, 'salvaTipo'])->name('tipi.store');
        Route::put('/tipi/{tipo}', [InterventoController::class, 'salvaTipo'])->name('tipi.update');
        Route::delete('/interventi/{intervento}', [InterventoController::class, 'destroy'])->name('interventi.destroy');
        Route::get('/ritiro/{token}', [InterventoController::class, 'ritiro'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:60,1')->name('ritiro');
        Route::get('/{beneficiario}', [BeneficiarioController::class, 'edit'])->name('edit');
        Route::put('/{beneficiario}', [BeneficiarioController::class, 'update'])->name('update');
        Route::delete('/{beneficiario}', [BeneficiarioController::class, 'destroy'])->name('destroy');
        Route::post('/{beneficiario}/tessera', [BeneficiarioController::class, 'tessera'])->name('tessera');
        Route::post('/{beneficiario}/interventi', [InterventoController::class, 'store'])->name('interventi.store');
    });

    Route::prefix('protocollo')->name('protocollo.')->group(function (): void {
        Route::get('/', [ProtocolloController::class, 'index'])->name('index');
        Route::post('/', [ProtocolloController::class, 'store'])->name('store');
        Route::get('/pdf', [ProtocolloController::class, 'pdf'])->name('pdf');
        Route::post('/leggi-email', [ProtocolloController::class, 'leggiEmail'])->name('leggi-email');
        Route::put('/impostazioni', [ProtocolloController::class, 'impostazioni'])->name('impostazioni');
        Route::put('/{registrazione}/collegamenti', [ProtocolloController::class, 'collega'])->name('collega');
        Route::post('/{registrazione}/annulla', [ProtocolloController::class, 'annulla'])->name('annulla');
    });

    Route::prefix('pratiche-registri')->name('pratiche.')->group(function (): void {
        Route::get('/', [PraticaRegistroController::class, 'index'])->name('index');
        Route::post('/', [PraticaRegistroController::class, 'store'])->name('store');
        Route::get('/{pratica}', [PraticaRegistroController::class, 'show'])->name('show');
        Route::put('/{pratica}', [PraticaRegistroController::class, 'update'])->name('update');
        Route::delete('/{pratica}', [PraticaRegistroController::class, 'destroy'])->name('destroy');
        Route::get('/{pratica}/export', [PraticaRegistroController::class, 'export'])->name('export');
        Route::get('/{pratica}/fascicolo', [PraticaRegistroController::class, 'fascicolo'])->name('fascicolo');
    });

    Route::prefix('safeguarding')->name('safeguarding.')->middleware('asd')->group(function (): void {
        Route::get('/', [SafeguardingController::class, 'index'])->name('index');
        Route::post('/responsabile', [SafeguardingController::class, 'nomina'])->name('responsabile.store');
        Route::put('/responsabile/{responsabile}', [SafeguardingController::class, 'aggiorna'])->name('responsabile.update');
        Route::post('/documenti', [SafeguardingController::class, 'documento'])->name('documenti.store');
        Route::post('/documenti/{documento}/pubblica', [SafeguardingController::class, 'pubblica'])->name('documenti.pubblica');
        Route::delete('/documenti/{documento}', [SafeguardingController::class, 'eliminaDocumento'])->name('documenti.destroy');
        Route::get('/segnalazioni', [SafeguardingController::class, 'segnalazioni'])->name('segnalazioni');
        Route::put('/segnalazioni/{segnalazione}', [SafeguardingController::class, 'rispondi'])->name('segnalazioni.update');
        Route::post('/segnalazioni/{segnalazione}/passa', [SafeguardingController::class, 'passa'])->name('segnalazioni.passa');
    });

    Route::prefix('registri-privacy')->name('privacy-registri.')->group(function (): void {
        Route::get('/', [RegistriPrivacyController::class, 'index'])->name('index');
        Route::post('/', [RegistriPrivacyController::class, 'store'])->name('store');
        Route::post('/tipici', [RegistriPrivacyController::class, 'tipici'])->name('tipici');
        Route::get('/pdf', [RegistriPrivacyController::class, 'pdf'])->name('pdf');
        Route::get('/conservazione', [ConservazioneController::class, 'index'])->name('conservazione');
        Route::post('/conservazione', [ConservazioneController::class, 'regole'])->name('conservazione.regole');
        Route::post('/conservazione/applica', [ConservazioneController::class, 'applica'])->name('conservazione.applica');
        Route::get('/richieste', [RichiestaInteressatoController::class, 'index'])->name('richieste');
        Route::post('/richieste', [RichiestaInteressatoController::class, 'store'])->name('richieste.store');
        Route::get('/richieste/{richiesta}', [RichiestaInteressatoController::class, 'edit'])->name('richieste.edit');
        Route::put('/richieste/{richiesta}', [RichiestaInteressatoController::class, 'update'])->name('richieste.update');
        Route::delete('/richieste/{richiesta}', [RichiestaInteressatoController::class, 'destroy'])->name('richieste.destroy');
        Route::get('/testi', [TestiController::class, 'index'])->name('testi');
        Route::post('/testi', [TestiController::class, 'store'])->name('testi.store');
        Route::put('/testi/impostazioni', [TestiController::class, 'impostazioni'])->name('testi.impostazioni');
        Route::get('/testi/{versione}', [TestiController::class, 'show'])->name('testi.show');
        Route::put('/testi/{versione}', [TestiController::class, 'update'])->name('testi.update');
        Route::delete('/testi/{versione}', [TestiController::class, 'destroy'])->name('testi.destroy');
        Route::post('/testi/{versione}/pubblica', [TestiController::class, 'pubblica'])->name('testi.pubblica');
        Route::post('/testi/{versione}/avvisa', [TestiController::class, 'avvisa'])->name('testi.avvisa');
        Route::post('/testi/{versione}/lettera', [TestiController::class, 'lettera'])->name('testi.lettera');
        Route::post('/testi/{versione}/carta', [TestiController::class, 'carta'])->name('testi.carta');
        Route::get('/testi/{versione}/export', [TestiController::class, 'esporta'])->name('testi.esporta');
        Route::post('/violazioni', [RegistriPrivacyController::class, 'violazione'])->name('violazioni.store');
        Route::get('/violazioni/{violazione}', [RegistriPrivacyController::class, 'modificaViolazione'])->name('violazioni.edit');
        Route::put('/violazioni/{violazione}', [RegistriPrivacyController::class, 'aggiornaViolazione'])->name('violazioni.update');
        Route::get('/{trattamento}/modifica', [RegistriPrivacyController::class, 'edit'])->name('edit');
        Route::put('/{trattamento}', [RegistriPrivacyController::class, 'update'])->name('update');
        Route::delete('/{trattamento}', [RegistriPrivacyController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('soglie')->name('soglie.')->group(function (): void {
        Route::get('/', [SoglieController::class, 'index'])->name('index');
        Route::post('/ente', [SoglieController::class, 'ente'])->name('ente');
        Route::put('/nature', [SoglieController::class, 'nature'])->name('nature');
        Route::put('/dati', [SoglieController::class, 'dati'])->name('dati');
    });

    Route::prefix('contributi-compensi')->name('elenchi-trasparenza.')->group(function (): void {
        Route::get('/', [ElencoTrasparenzaController::class, 'index'])->name('index');
        Route::post('/voci', [ElencoTrasparenzaController::class, 'store'])->name('voci.store');
        Route::delete('/voci/{voce}', [ElencoTrasparenzaController::class, 'destroy'])->name('voci.destroy');
        Route::post('/{elenco}/pubblica', [ElencoTrasparenzaController::class, 'pubblica'])->name('pubblica');
        Route::post('/{elenco}/ritira', [ElencoTrasparenzaController::class, 'ritira'])->name('ritira');
    });

    Route::prefix('bandi')->name('bandi.')->group(function (): void {
        Route::get('/', [BandoController::class, 'index'])->name('index');
        Route::post('/', [BandoController::class, 'store'])->name('store');
        Route::get('/{bando}', [BandoController::class, 'show'])->name('show');
        Route::put('/{bando}', [BandoController::class, 'update'])->name('update');
        Route::delete('/{bando}', [BandoController::class, 'destroy'])->name('destroy');
        Route::post('/{bando}/spese', [BandoController::class, 'imputa'])->name('spese.store');
        Route::delete('/{bando}/spese/{spesa}', [BandoController::class, 'togli'])->name('spese.destroy');
        Route::get('/{bando}/pdf', [BandoController::class, 'pdf'])->name('pdf');
        Route::get('/{bando}/fascicolo', [BandoController::class, 'fascicolo'])->name('fascicolo');
    });
});
