<?php

use App\Http\Controllers\AreaSoci\RimborsiController;
use App\Http\Controllers\Banca\BonificiController;
use App\Http\Controllers\Banca\EstrattoBancaController;
use App\Http\Controllers\Economia\AccreditoController;
use App\Http\Controllers\Economia\CinquePerMilleController;
use App\Http\Controllers\Economia\ContoController;
use App\Http\Controllers\Economia\DonazioneAdminController;
use App\Http\Controllers\Economia\DonazionePubblicaController;
use App\Http\Controllers\Economia\EconomiaEventoController;
use App\Http\Controllers\Economia\EsercizioController;
use App\Http\Controllers\Economia\FascicoloController;
use App\Http\Controllers\Economia\ManifestazioneSorteController;
use App\Http\Controllers\Economia\MovimentoRicorrenteController;
use App\Http\Controllers\Economia\PreventivoController;
use App\Http\Controllers\Economia\PrevisioneCassaController;
use App\Http\Controllers\Economia\PrimaNotaController;
use App\Http\Controllers\Economia\RaccoltaFondiController;
use App\Http\Controllers\Economia\RendicontoCassaController;
use App\Http\Controllers\Economia\ReportEconomicoController;
use App\Http\Controllers\Economia\RimborsiSportiviController;
use App\Http\Controllers\Economia\RimborsoPrenotazioneController;
use App\Http\Controllers\Economia\RimborsoSpeseController;
use App\Http\Controllers\Economia\ScadenzarioController;
use App\Http\Controllers\Economia\SollecitoQuoteController;
use App\Http\Controllers\Fatture\FatturaEmessaController;
use App\Http\Controllers\Fatture\FatturaRicevutaController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use App\Http\Middleware\FrontendPubblico\RisolviTenantPubblico;
use App\Http\Middleware\PaginaIncorporabile;
use Illuminate\Support\Facades\Route;
use Spatie\Honeypot\ProtectAgainstSpam;

/*
|--------------------------------------------------------------------------
| Modulo: economia (piano "Gestione 2", sezione C — f.13–f.18)
|--------------------------------------------------------------------------
|
| 1. Area admin (auth + tenant): prima nota con saldo progressivo (f.13),
|    report economico con export Excel (f.14), elenco donazioni (f.15),
|    solleciti quote singolo/bulk (f.16), economia evento con budget e
|    spese (f.17), scadenzario unificato (f.18).
| 2. Mini-sito pubblico (/a/{slug}, RisolviTenantPubblico): pagina
|    donazioni con checkout Stripe/PayPal (f.15). La conferma arriva
|    SEMPRE dai webhook già esistenti (dispatch tipo 'donazione').
|
*/

// ---- Area amministrativa ----
Route::middleware(['auth', 'tenant'])->group(function (): void {
    // f.13 — prima nota
    Route::get('/prima-nota', [PrimaNotaController::class, 'index'])->name('prima-nota.index');
    Route::get('/prima-nota/giustificativi/download', [PrimaNotaController::class, 'giustificativi'])->name('prima-nota.giustificativi');
    Route::post('/prima-nota', [PrimaNotaController::class, 'store'])->name('prima-nota.store');
    Route::put('/prima-nota/{movimento}', [PrimaNotaController::class, 'update'])->name('prima-nota.update');
    Route::put('/prima-nota/{movimento}/conto', [PrimaNotaController::class, 'conto'])->name('prima-nota.conto');
    Route::delete('/prima-nota/{movimento}', [PrimaNotaController::class, 'destroy'])->name('prima-nota.destroy');

    // Movimenti che si ripetono, da registrare quando arriva la data
    Route::post('/prima-nota/proposte/{proposta}/registra', [PrimaNotaController::class, 'registraProposta'])->name('prima-nota.proposte.registra');
    Route::post('/prima-nota/proposte/{proposta}/salta', [PrimaNotaController::class, 'saltaProposta'])->name('prima-nota.proposte.salta');
    Route::prefix('movimenti-ricorrenti')->name('movimenti-ricorrenti.')->group(function (): void {
        Route::get('/', [MovimentoRicorrenteController::class, 'index'])->name('index');
        Route::post('/', [MovimentoRicorrenteController::class, 'store'])->name('store');
        Route::get('/{ricorrente}/modifica', [MovimentoRicorrenteController::class, 'edit'])->name('edit');
        Route::put('/{ricorrente}', [MovimentoRicorrenteController::class, 'update'])->name('update');
        Route::delete('/{ricorrente}', [MovimentoRicorrenteController::class, 'destroy'])->name('destroy');
    });

    // f.14 — report economico
    Route::get('/report-economico', [ReportEconomicoController::class, 'index'])->name('report-economico.index');
    Route::get('/report-economico/export', [ReportEconomicoController::class, 'export'])->name('report-economico.export');

    // Rendiconto per cassa degli ETS (Modelli D ed E)
    // Conti e casse: saldi, giroconti, conta di cassa
    Route::prefix('conti')->name('conti.')->group(function (): void {
        Route::get('/', [ContoController::class, 'index'])->name('index');
        Route::post('/', [ContoController::class, 'store'])->name('store');
        Route::post('/assegna', [ContoController::class, 'assegna'])->name('assegna');
        Route::delete('/giroconti/{giroconto}', [ContoController::class, 'eliminaGiroconto'])->name('giroconti.destroy');
        Route::get('/accrediti', [AccreditoController::class, 'index'])->name('accrediti.index');
        Route::post('/accrediti', [AccreditoController::class, 'store'])->name('accrediti.store');
        Route::put('/accrediti/regole', [AccreditoController::class, 'regole'])->name('accrediti.regole');
        Route::get('/{conto}', [ContoController::class, 'show'])->name('show');
        Route::put('/{conto}', [ContoController::class, 'update'])->name('update');
        Route::delete('/{conto}', [ContoController::class, 'destroy'])->name('destroy');
        Route::post('/{conto}/giroconti', [ContoController::class, 'giroconto'])->name('giroconti.store');
        Route::post('/{conto}/conte', [ContoController::class, 'conta'])->name('conte.store');
    });

    Route::get('/rendiconto-cassa', [RendicontoCassaController::class, 'index'])->name('rendiconto-cassa.index');
    Route::get('/rendiconto-cassa/pdf', [RendicontoCassaController::class, 'pdf'])->name('rendiconto-cassa.pdf');
    Route::post('/rendiconto-cassa/categorie', [RendicontoCassaController::class, 'creaCategoria'])->name('rendiconto-cassa.categorie');
    Route::put('/rendiconto-cassa/voci', [RendicontoCassaController::class, 'classifica'])->name('rendiconto-cassa.classifica');
    Route::post('/esercizi/chiudi', [EsercizioController::class, 'chiudi'])->name('esercizi.chiudi');
    Route::post('/esercizi/periodo', [EsercizioController::class, 'periodo'])->name('esercizi.periodo');
    Route::post('/esercizi/{esercizio}/riapri', [EsercizioController::class, 'riapri'])->name('esercizi.riapri');
    Route::put('/rendiconto-cassa/dati', [RendicontoCassaController::class, 'dati'])->name('rendiconto-cassa.dati');

    // Cinque per mille: contributi, spese imputate e prospetto del rendiconto
    Route::get('/cinque-per-mille', [CinquePerMilleController::class, 'index'])->name('cinque-per-mille.index');
    Route::post('/cinque-per-mille', [CinquePerMilleController::class, 'store'])->name('cinque-per-mille.store');
    Route::get('/cinque-per-mille/{contributo}', [CinquePerMilleController::class, 'show'])->name('cinque-per-mille.show');
    Route::put('/cinque-per-mille/{contributo}', [CinquePerMilleController::class, 'update'])->name('cinque-per-mille.update');
    Route::delete('/cinque-per-mille/{contributo}', [CinquePerMilleController::class, 'destroy'])->name('cinque-per-mille.destroy');
    Route::get('/cinque-per-mille/{contributo}/pdf', [CinquePerMilleController::class, 'pdf'])->name('cinque-per-mille.pdf');
    Route::post('/cinque-per-mille/{contributo}/spese', [CinquePerMilleController::class, 'imputa'])->name('cinque-per-mille.spese.imputa');
    Route::delete('/cinque-per-mille/{contributo}/spese/{spesa}', [CinquePerMilleController::class, 'togli'])->name('cinque-per-mille.spese.togli');

    // Fatture elettroniche: emesse (file XML) e ricevute
    Route::prefix('fatture')->name('fatture.')->group(function (): void {
        Route::get('/', [FatturaEmessaController::class, 'index'])->name('index');
        Route::post('/', [FatturaEmessaController::class, 'store'])->name('store');
        Route::get('/nuova', [FatturaEmessaController::class, 'create'])->name('create');
        Route::put('/impostazioni', [FatturaEmessaController::class, 'impostazioni'])->name('impostazioni');
        Route::get('/{fattura}', [FatturaEmessaController::class, 'show'])->name('show')->whereUuid('fattura');
        Route::put('/{fattura}', [FatturaEmessaController::class, 'update'])->name('update')->whereUuid('fattura');
        Route::delete('/{fattura}', [FatturaEmessaController::class, 'destroy'])->name('destroy')->whereUuid('fattura');
        Route::get('/{fattura}/modifica', [FatturaEmessaController::class, 'edit'])->name('edit')->whereUuid('fattura');
        Route::get('/{fattura}/pdf', [FatturaEmessaController::class, 'pdf'])->name('pdf');
        Route::get('/{fattura}/file', [FatturaEmessaController::class, 'xml'])->name('xml');
        Route::post('/{fattura}/emetti', [FatturaEmessaController::class, 'emetti'])->name('emetti');
        Route::post('/{fattura}/riapri', [FatturaEmessaController::class, 'riapri'])->name('riapri');
        Route::post('/{fattura}/incassa', [FatturaEmessaController::class, 'incassa'])->name('incassa');
        Route::post('/{fattura}/annulla-incasso', [FatturaEmessaController::class, 'annullaIncasso'])->name('annulla-incasso');
    });
    Route::prefix('fatture-ricevute')->name('fatture-ricevute.')->group(function (): void {
        Route::get('/', [FatturaRicevutaController::class, 'index'])->name('index');
        Route::post('/', [FatturaRicevutaController::class, 'store'])->name('store');
        Route::post('/importa', [FatturaRicevutaController::class, 'importa'])->name('importa');
        Route::put('/{fattura}', [FatturaRicevutaController::class, 'update'])->name('update');
        Route::delete('/{fattura}', [FatturaRicevutaController::class, 'destroy'])->name('destroy');
        Route::post('/{fattura}/paga', [FatturaRicevutaController::class, 'paga'])->name('paga');
        Route::post('/{fattura}/annulla', [FatturaRicevutaController::class, 'annullaPagamento'])->name('annulla');
    });

    // f.15 — elenco donazioni
    Route::get('/donazioni', [DonazioneAdminController::class, 'index'])->name('donazioni.index');
    Route::post('/donazioni', [DonazioneAdminController::class, 'store'])->name('donazioni.store');
    Route::get('/donazioni/riepilogo', [DonazioneAdminController::class, 'riepilogo'])->name('donazioni.riepilogo');
    Route::post('/donazioni/riepilogo/invia', [DonazioneAdminController::class, 'invia'])->middleware('throttle:20,1')->name('donazioni.invia');
    Route::get('/donazioni/riepilogo/file', [DonazioneAdminController::class, 'tracciato'])->name('donazioni.tracciato-file');
    Route::put('/donazioni/impostazioni', [DonazioneAdminController::class, 'impostazioni'])->name('donazioni.impostazioni');
    Route::post('/donazioni/ricorrenti/{ricorrenza}/ferma', [DonazioneAdminController::class, 'fermaRicorrente'])->name('donazioni.ricorrenti.ferma');
    Route::post('/donazioni/{donazione}/rimborsa', [DonazioneAdminController::class, 'rimborsa'])->name('donazioni.rimborsa');
    Route::put('/donazioni/{donazione}/donatore', [DonazioneAdminController::class, 'donatore'])->name('donazioni.donatore');
    Route::get('/donazioni/{donazione}/ricevuta', [DonazioneAdminController::class, 'ricevuta'])->name('donazioni.ricevuta');
    Route::get('/donazioni/{donazione}/attestazione/pdf', [DonazioneAdminController::class, 'attestazione'])->name('donazioni.attestazione');

    // Raccolte pubbliche di fondi, rimborsi ai volontari, preventivo, banca
    Route::get('/lotterie', [ManifestazioneSorteController::class, 'index'])->name('sorte.index');
    Route::post('/lotterie', [ManifestazioneSorteController::class, 'store'])->name('sorte.store');
    Route::get('/lotterie/{manifestazione}', [ManifestazioneSorteController::class, 'show'])->name('sorte.show');
    Route::put('/lotterie/{manifestazione}', [ManifestazioneSorteController::class, 'update'])->name('sorte.update');
    Route::delete('/lotterie/{manifestazione}', [ManifestazioneSorteController::class, 'destroy'])->name('sorte.destroy');
    Route::get('/lotterie/{manifestazione}/pdf/{documento}', [ManifestazioneSorteController::class, 'pdf'])->name('sorte.pdf');

    // Rimborsi degli eventi annullati o rinviati
    Route::get('/rimborsi-eventi', [RimborsoPrenotazioneController::class, 'index'])->name('rimborsi-eventi.index');
    Route::post('/rimborsi-eventi/{rimborso}/fatto', [RimborsoPrenotazioneController::class, 'fatto'])->name('rimborsi-eventi.fatto');
    Route::post('/rimborsi-eventi/{rimborso}/non-dovuto', [RimborsoPrenotazioneController::class, 'nonDovuto'])->name('rimborsi-eventi.non-dovuto');
    Route::post('/rimborsi-eventi/{rimborso}/online', [RimborsoPrenotazioneController::class, 'online'])->middleware('throttle:30,1')->name('rimborsi-eventi.online');
    Route::post('/rimborsi-eventi/{rimborso}/controlla', [RimborsoPrenotazioneController::class, 'controlla'])->middleware('throttle:30,1')->name('rimborsi-eventi.controlla');
    Route::post('/rimborsi-eventi/{rimborso}/non-partito', [RimborsoPrenotazioneController::class, 'nonPartito'])->name('rimborsi-eventi.non-partito');

    Route::get('/raccolte-fondi', [RaccoltaFondiController::class, 'index'])->name('raccolte.index');
    Route::post('/raccolte-fondi', [RaccoltaFondiController::class, 'store'])->name('raccolte.store');
    Route::get('/raccolte-fondi/{raccolta}', [RaccoltaFondiController::class, 'show'])->name('raccolte.show');
    Route::put('/raccolte-fondi/{raccolta}', [RaccoltaFondiController::class, 'update'])->name('raccolte.update');
    Route::put('/raccolte-fondi/{raccolta}/pagina', [RaccoltaFondiController::class, 'pagina'])->name('raccolte.pagina');
    Route::delete('/raccolte-fondi/{raccolta}', [RaccoltaFondiController::class, 'destroy'])->name('raccolte.destroy');
    Route::post('/raccolte-fondi/{raccolta}/movimenti', [RaccoltaFondiController::class, 'collega'])->name('raccolte.collega');
    Route::delete('/raccolte-fondi/{raccolta}/movimenti/{movimento}', [RaccoltaFondiController::class, 'scollega'])->name('raccolte.scollega');
    Route::get('/raccolte-fondi/{raccolta}/pdf', [RaccoltaFondiController::class, 'pdf'])->name('raccolte.pdf');

    Route::get('/rimborsi-spese', [RimborsoSpeseController::class, 'index'])->name('rimborsi.index');
    Route::put('/rimborsi-spese/chilometri', [RimborsoSpeseController::class, 'chilometri'])->name('rimborsi.chilometri');
    Route::get('/rimborsi-spese/nuovo', [RimborsoSpeseController::class, 'create'])->name('rimborsi.create');
    Route::post('/rimborsi-spese', [RimborsoSpeseController::class, 'store'])->name('rimborsi.store');
    Route::get('/rimborsi-spese/{rimborso}', [RimborsoSpeseController::class, 'show'])->name('rimborsi.show');
    Route::get('/rimborsi-spese/{rimborso}/nota-spese', [RimborsoSpeseController::class, 'distinta'])->name('rimborsi.distinta');
    Route::post('/rimborsi-spese/{rimborso}/decidi', [RimborsoSpeseController::class, 'decidi'])->name('rimborsi.decidi');
    Route::put('/rimborsi-spese/{rimborso}/iban', [RimborsoSpeseController::class, 'iban'])->name('rimborsi.iban');
    Route::post('/rimborsi-spese/{rimborso}/paga', [RimborsoSpeseController::class, 'paga'])->name('rimborsi.paga');
    Route::post('/rimborsi-spese/{rimborso}/annulla', [RimborsoSpeseController::class, 'annulla'])->name('rimborsi.annulla');

    // Bonifici in uscita con un file per la banca
    Route::prefix('bonifici')->name('bonifici.')->group(function (): void {
        Route::get('/', [BonificiController::class, 'index'])->name('index');
        Route::post('/', [BonificiController::class, 'store'])->name('store');
        Route::put('/impostazioni', [BonificiController::class, 'impostazioni'])->name('impostazioni');
        Route::get('/{distinta}', [BonificiController::class, 'show'])->name('show')->whereUuid('distinta');
        Route::get('/{distinta}/file', [BonificiController::class, 'file'])->name('file');
        Route::post('/{distinta}/eseguita', [BonificiController::class, 'esegui'])->name('esegui');
        Route::delete('/{distinta}', [BonificiController::class, 'destroy'])->name('destroy');
    });

    // Rimborsi forfettari dei volontari sportivi (modalità ASD/SSD)
    Route::prefix('rimborsi-sportivi')->name('rimborsi-sportivi.')->middleware('asd')->group(function (): void {
        Route::get('/', [RimborsiSportiviController::class, 'index'])->name('index');
        Route::post('/', [RimborsiSportiviController::class, 'store'])->name('store');
        Route::put('/delibera', [RimborsiSportiviController::class, 'impostazione'])->name('impostazione');
        Route::post('/comunicato', [RimborsiSportiviController::class, 'comunicato'])->name('comunicato');
        Route::get('/export', [RimborsiSportiviController::class, 'export'])->name('export');
    });

    Route::get('/previsione-cassa', [PrevisioneCassaController::class, 'index'])->name('previsione-cassa.index');
    Route::get('/previsione-cassa/export', [PrevisioneCassaController::class, 'export'])->name('previsione-cassa.export');
    Route::put('/previsione-cassa/soglia', [PrevisioneCassaController::class, 'soglia'])->name('previsione-cassa.soglia');

    // Fascicolo dell'esercizio: ZIP preparato in coda, come l'archivio completo
    Route::get('/fascicolo-esercizio', [FascicoloController::class, 'index'])->name('fascicolo.index');
    Route::post('/fascicolo-esercizio', [FascicoloController::class, 'store'])->name('fascicolo.store');
    Route::post('/fascicolo-esercizio/{esportazione}/scarica', [FascicoloController::class, 'scarica'])->name('fascicolo.scarica');

    Route::get('/preventivo', [PreventivoController::class, 'index'])->name('preventivo.index');
    Route::put('/preventivo', [PreventivoController::class, 'update'])->name('preventivo.update');
    Route::post('/preventivo/copia', [PreventivoController::class, 'copia'])->name('preventivo.copia');

    Route::prefix('banca')->name('banca.')->group(function (): void {
        Route::get('/', [EstrattoBancaController::class, 'index'])->name('index');
        Route::post('/importa', [EstrattoBancaController::class, 'importa'])->name('importa');
        Route::post('/abbina-sicure', [EstrattoBancaController::class, 'abbinaSicure'])->name('abbina-sicure');
        Route::post('/{riga}/abbina', [EstrattoBancaController::class, 'abbina'])->name('abbina');
        Route::post('/{riga}/movimento', [EstrattoBancaController::class, 'movimento'])->name('movimento');
        Route::post('/{riga}/donazione', [EstrattoBancaController::class, 'donazione'])->name('donazione');
        Route::post('/{riga}/ignora', [EstrattoBancaController::class, 'ignora'])->name('ignora');
        Route::post('/{riga}/riapri', [EstrattoBancaController::class, 'riapri'])->name('riapri');
    });

    // f.16 — solleciti quote non pagate
    Route::get('/solleciti-quote', [SollecitoQuoteController::class, 'index'])->name('solleciti-quote.index');
    Route::post('/solleciti-quote/bulk', [SollecitoQuoteController::class, 'inviaBulk'])->name('solleciti-quote.bulk');
    Route::post('/solleciti-quote/{quota}', [SollecitoQuoteController::class, 'invia'])->name('solleciti-quote.invia');

    // f.17 — economia evento (budget + spese vs incassi)
    Route::get('/eventi/{evento}/economia', [EconomiaEventoController::class, 'show'])->name('eventi.economia.show');
    Route::put('/eventi/{evento}/economia/budget', [EconomiaEventoController::class, 'aggiornaBudget'])->name('eventi.economia.budget');
    Route::post('/eventi/{evento}/economia/spese', [EconomiaEventoController::class, 'storeSpesa'])->name('eventi.economia.spese.store');
    Route::delete('/economia/spese-evento/{spesa}', [EconomiaEventoController::class, 'destroySpesa'])->name('eventi.economia.spese.destroy');

    // f.18 — scadenzario unificato
    Route::get('/scadenzario', [ScadenzarioController::class, 'index'])->name('scadenzario.index');
});

// ---- Rimborsi spese dall'area soci ----
Route::prefix('area-soci')
    ->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function (): void {
        Route::get('/rimborsi', [RimborsiController::class, 'index'])->name('rimborsi');
        Route::post('/rimborsi', [RimborsiController::class, 'store'])->middleware('throttle:10,1')->name('rimborsi.store');
        Route::put('/rimborsi/{rimborso}/iban', [RimborsiController::class, 'iban'])->middleware('throttle:10,1')->name('rimborsi.iban');
        Route::get('/rimborsi/{rimborso}/nota-spese', [RimborsiController::class, 'distinta'])->name('rimborsi.distinta');
    });

// ---- Donazioni dal mini-sito pubblico (/a/{slug}/dona) ----
Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class)
    ->group(function (): void {
        Route::get('/dona', [DonazionePubblicaController::class, 'show'])->name('dona.show');

        Route::post('/dona', [DonazionePubblicaController::class, 'store'])
            ->middleware([ProtectAgainstSpam::class, 'throttle:10,1'])
            ->name('dona.store');

        // Raccolte fondi con la loro pagina
        Route::get('/raccolte/{raccolta}', [DonazionePubblicaController::class, 'raccolta'])->middleware(PaginaIncorporabile::class)->name('raccolte.show');
        Route::get('/raccolte/{raccolta}/foto', [DonazionePubblicaController::class, 'fotoRaccolta'])->name('raccolte.foto');

        Route::get('/dona/{donazione}/esito', [DonazionePubblicaController::class, 'esito'])->name('dona.esito');
    });

// Chi dona ogni mese deve potersi fermare anche se il sito viene spento
Route::prefix('a/{associazione:slug}')
    ->name('pubblico.')
    ->middleware(RisolviTenantPubblico::class.':'.RisolviTenantPubblico::ANCHE_SPENTO)
    ->group(function (): void {
        Route::get('/dona/ricorrente/{ricorrenza}', [DonazionePubblicaController::class, 'gestisci'])->name('dona.ricorrente');
        Route::post('/dona/ricorrente/{ricorrenza}/ferma', [DonazionePubblicaController::class, 'ferma'])
            ->middleware('throttle:10,1')
            ->name('dona.ricorrente.ferma');
    });
