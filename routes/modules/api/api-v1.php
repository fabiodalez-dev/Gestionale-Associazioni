<?php

use App\Http\Controllers\Api\V1\AnnuncioApiController;
use App\Http\Controllers\Api\V1\AppuntamentoApiController;
use App\Http\Controllers\Api\V1\AssociazioneApiController;
use App\Http\Controllers\Api\V1\AttivitaApiController;
use App\Http\Controllers\Api\V1\AzioneEsternaApiController;
use App\Http\Controllers\Api\V1\BancaApiController;
use App\Http\Controllers\Api\V1\DonazioneApiController;
use App\Http\Controllers\Api\V1\HealthApiController;
use App\Http\Controllers\Api\V1\IscrizioneApiController;
use App\Http\Controllers\Api\V1\ModuloApiController;
use App\Http\Controllers\Api\V1\NotaSocioApiController;
use App\Http\Controllers\Api\V1\PrenotazioneApiController;
use App\Http\Controllers\Api\V1\ProtocolloApiController;
use App\Http\Controllers\Api\V1\QuotaApiController;
use App\Http\Controllers\Api\V1\RegistroArchiviatoApiController;
use App\Http\Controllers\Api\V1\SegreteriaApiController;
use App\Http\Controllers\Api\V1\SocioApiController;
use App\Http\Controllers\Api\V1\TesseraApiController;
use App\Http\Controllers\Api\V1\VerbaleApiController;
use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo api-v1: REST API /api/v1 (soci, tessere, quote, associazioni)
|--------------------------------------------------------------------------
|
| Caricato da routes/api.php DENTRO il gruppo `api` con prefisso /api/v1:
| niente sessione, cookie, CSRF né CSP (la guardia installer è
| EnsureApiInstallata, che risponde 503 JSON invece di reindirizzare).
| Le pagine amministrative (/api-keys, /api-tokens, /api-docs) restano nel
| gruppo web, in routes/modules/api-v1.php.
|
| UUID_PATTERN: i path /{id} accettano solo segmenti UUID-like; tutto il resto
| sotto i prefissi del modulo cade nel catch-all 405 method_not_allowed
| (parità legacy: "qualsiasi altra combinazione metodo/path → 405").
|
*/

$uuidPattern = '[a-fA-F0-9-]{36}';

// Verifica tessera da QR code: PUBBLICA, throttle per IP
Route::get('/tessere/verify', [TesseraApiController::class, 'verify'])
    ->middleware('throttle:api-v1-public')
    ->name('api.v1.tessere.verify');

// Stato del servizio e versioni (issue #75): autenticazione FACOLTATIVA.
// Senza credenziali risponde con stato e versioni; con una credenziale
// valida aggiunge associazione e moduli; una credenziale sbagliata dà 401.
// Il limiter api-v1 ripiega sulla quota per IP quando manca la credenziale.
Route::get('/health', HealthApiController::class)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':'.AuthenticateApiV1::OPZIONALE])
    ->name('api.v1.health');

// ---- Endpoint autenticati (chiave api_keys o token Sanctum) ----
// Ordine dei middleware: throttle PRIMA di AuthenticateApiV1, così
// anche le richieste respinte (401/403) consumano la quota per IP e
// per credenziale presentata.

// Tessere (sola lettura)
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':tessere:read'])->group(function () use ($uuidPattern) {
    Route::get('/tessere/search', [TesseraApiController::class, 'search'])->name('api.v1.tessere.search');
    Route::get('/tessere/{id}', [TesseraApiController::class, 'show'])
        ->where('id', $uuidPattern)
        ->name('api.v1.tessere.show');
    Route::get('/tessere', [TesseraApiController::class, 'index'])->name('api.v1.tessere.index');
});

// PDF di tessere e ricevute (#332)
Route::get('/tessere/{id}/pdf', [TesseraApiController::class, 'pdf'])->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':tessere.pdf:read'])
    ->name('api.v1.tessere.pdf');
Route::get('/quote/dettaglio/{id}/ricevuta.pdf', [QuotaApiController::class, 'ricevuta'])->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':quote.ricevute:read'])
    ->name('api.v1.quote.ricevuta');

// Soci. Chi può solo modificarli legge gli identificativi da scrivere, non le schede
Route::get('/soci/schema', [SocioApiController::class, 'schema'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci:read,soci:write'])
    ->name('api.v1.soci.schema');
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci:read'])->group(function () use ($uuidPattern) {
    Route::get('/soci/search', [SocioApiController::class, 'search'])->name('api.v1.soci.search');
    Route::get('/soci/{id}', [SocioApiController::class, 'show'])
        ->where('id', $uuidPattern)
        ->name('api.v1.soci.show');
    Route::get('/soci', [SocioApiController::class, 'index'])->name('api.v1.soci.index');
});

Route::put('/soci/{id}', [SocioApiController::class, 'update'])
    ->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci:write'])
    ->name('api.v1.soci.update');

// Note interne sulla scheda (#327)
Route::get('/soci/{id}/note', [NotaSocioApiController::class, 'index'])
    ->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci.note:read'])
    ->name('api.v1.soci.note.index');
Route::post('/soci/{id}/note', [NotaSocioApiController::class, 'store'])
    ->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci.note:write'])
    ->name('api.v1.soci.note.store');

// Domande di iscrizione (#325). Chi può solo inviarle legge lo schema, non le domande degli altri
Route::get('/iscrizioni/schema', [IscrizioneApiController::class, 'schema'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':iscrizioni:read,iscrizioni:write'])
    ->name('api.v1.iscrizioni.schema');
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':iscrizioni:read'])->group(function () use ($uuidPattern) {
    Route::get('/iscrizioni/{id}', [IscrizioneApiController::class, 'show'])
        ->where('id', $uuidPattern)
        ->name('api.v1.iscrizioni.show');
    Route::get('/iscrizioni', [IscrizioneApiController::class, 'index'])->name('api.v1.iscrizioni.index');
});

Route::post('/iscrizioni', [IscrizioneApiController::class, 'store'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':iscrizioni:write'])
    ->name('api.v1.iscrizioni.store');

// Quote: creare e incassare hanno permessi diversi (#374)
Route::post('/quote', [QuotaApiController::class, 'store'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':quote:write'])
    ->name('api.v1.quote.store');
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':quote.pagamenti:write'])->group(function () use ($uuidPattern) {
    Route::post('/quote/dettaglio/{id}/paga', [QuotaApiController::class, 'paga'])->where('id', $uuidPattern)->name('api.v1.quote.paga');
    Route::post('/quote/dettaglio/{id}/link-pagamento', [QuotaApiController::class, 'linkPagamento'])->where('id', $uuidPattern)->name('api.v1.quote.link');
});
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':quote:read'])->group(function () use ($uuidPattern) {
    Route::get('/quote/{socio_id}', [QuotaApiController::class, 'perSocio'])
        ->where('socio_id', $uuidPattern)
        ->name('api.v1.quote.perSocio');
    Route::get('/quote/dettaglio/{id}', [QuotaApiController::class, 'dettaglio'])
        ->where('id', $uuidPattern)
        ->name('api.v1.quote.dettaglio');
    Route::get('/quote', [QuotaApiController::class, 'index'])->name('api.v1.quote.index');
});

Route::get('/donazioni/{id}/ricevuta.pdf', [DonazioneApiController::class, 'ricevuta'])->where('id', $uuidPattern)
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':donazioni.ricevute:read'])
    ->name('api.v1.donazioni.ricevuta');

// Ciò che i webhook annunciano con il solo identificativo (#325)
Route::post('/donazioni', [DonazioneApiController::class, 'store'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':donazioni:write'])
    ->name('api.v1.donazioni.store');
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':donazioni:read'])->group(function () use ($uuidPattern) {
    Route::get('/donazioni', [DonazioneApiController::class, 'index'])->name('api.v1.donazioni.index');
    Route::get('/donazioni/{id}', [DonazioneApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.donazioni.show');
});

Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':prenotazioni:read'])->group(function () use ($uuidPattern) {
    Route::get('/prenotazioni', [PrenotazioneApiController::class, 'index'])->name('api.v1.prenotazioni.index');
    Route::get('/prenotazioni/{id}', [PrenotazioneApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.prenotazioni.show');
});

Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':moduli.risposte:read'])->group(function () use ($uuidPattern) {
    Route::get('/moduli', [ModuloApiController::class, 'index'])->name('api.v1.moduli.index');
    Route::get('/moduli/{id}', [ModuloApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.moduli.show');
    Route::get('/moduli/{id}/risposte', [ModuloApiController::class, 'risposte'])->where('id', $uuidPattern)->name('api.v1.moduli.risposte');
    Route::get('/moduli/{id}/risposte/{risposta}/allegati/{allegato}', [ModuloApiController::class, 'allegato'])->where(['id' => $uuidPattern, 'risposta' => $uuidPattern, 'allegato' => '[0-9]{1,18}'])->name('api.v1.moduli.risposta.allegato');
    Route::get('/moduli/{id}/risposte/{risposta}', [ModuloApiController::class, 'risposta'])->where(['id' => $uuidPattern, 'risposta' => $uuidPattern])->name('api.v1.moduli.risposta');
});

// Associazioni: solo client globali (il controllo è nel controller → 403 global_only)
Route::get('/associazioni', [AssociazioneApiController::class, 'index'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':associazioni:read'])
    ->name('api.v1.associazioni.index');

// Protocollo della corrispondenza (#331)
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':protocollo:read'])->group(function () use ($uuidPattern) {
    Route::get('/protocollo', [ProtocolloApiController::class, 'index'])->name('api.v1.protocollo.index');
    Route::get('/protocollo/{id}', [ProtocolloApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.protocollo.show');
});
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':protocollo:write'])->group(function () use ($uuidPattern) {
    Route::post('/protocollo', [ProtocolloApiController::class, 'store'])->name('api.v1.protocollo.store');
    Route::put('/protocollo/{id}', [ProtocolloApiController::class, 'update'])->where('id', $uuidPattern)->name('api.v1.protocollo.update');
    Route::post('/protocollo/{id}/allegati', [ProtocolloApiController::class, 'allega'])->where('id', $uuidPattern)->name('api.v1.protocollo.allegati.store');
});

Route::get('/protocollo/{id}/allegati/{allegato}', [ProtocolloApiController::class, 'allegato'])->where(['id' => $uuidPattern, 'allegato' => '[0-9]{1,18}'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':protocollo.allegati:read'])
    ->name('api.v1.protocollo.allegati.show');

// Estratto conto della banca (#408)
Route::get('/banca', [BancaApiController::class, 'index'])->middleware(['throttle:api-v1', AuthenticateApiV1::class.':banca:read'])->name('api.v1.banca.index');
Route::post('/banca/importa', [BancaApiController::class, 'importa'])->middleware(['throttle:api-v1', AuthenticateApiV1::class.':banca:write'])->name('api.v1.banca.importa');
Route::post('/banca/abbina', [BancaApiController::class, 'abbina'])->middleware(['throttle:api-v1', AuthenticateApiV1::class.':banca.abbinamenti:write'])->name('api.v1.banca.abbina');

// Documenti ufficiali da archiviare altrove (#413)
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':verbali:read'])->group(function () use ($uuidPattern) {
    Route::get('/verbali', [VerbaleApiController::class, 'index'])->name('api.v1.verbali.index');
    Route::get('/verbali/{id}', [VerbaleApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.verbali.show');
});
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':verbali.pdf:read'])->group(function () use ($uuidPattern) {
    Route::get('/verbali/{id}/pdf', [VerbaleApiController::class, 'pdf'])->where('id', $uuidPattern)->name('api.v1.verbali.pdf');
    Route::get('/verbali/{id}/allegati/{allegato}', [VerbaleApiController::class, 'allegato'])->where(['id' => $uuidPattern, 'allegato' => '[0-9]{1,18}'])->name('api.v1.verbali.allegati.show');
});
// Il nome della rotta dice al controller quali registri mostrare
foreach (['protocollo', 'soci'] as $registri) {
    Route::prefix('/registri/'.$registri)->name('api.v1.registri.'.$registri.'.')->middleware(['throttle:api-v1', AuthenticateApiV1::class.':registri.'.$registri.':read'])->group(function () use ($uuidPattern) {
        Route::get('/', [RegistroArchiviatoApiController::class, 'index'])->name('index');
        Route::get('/{id}', [RegistroArchiviatoApiController::class, 'show'])->where('id', $uuidPattern)->name('show');
        Route::get('/{id}/pdf', [RegistroArchiviatoApiController::class, 'pdf'])->where('id', $uuidPattern)->name('pdf');
    });
}

// Annunci della bacheca (#412)
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':annunci:read'])->group(function () use ($uuidPattern) {
    Route::get('/annunci', [AnnuncioApiController::class, 'index'])->name('api.v1.annunci.index');
    Route::get('/annunci/{id}', [AnnuncioApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.annunci.show');
});

// Attività della segreteria (#329)
Route::get('/attivita', [AttivitaApiController::class, 'index'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':attivita:read'])
    ->name('api.v1.attivita.index');
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':attivita:write'])->group(function () use ($uuidPattern) {
    Route::post('/attivita', [AttivitaApiController::class, 'store'])->name('api.v1.attivita.store');
    Route::put('/attivita/{id}', [AttivitaApiController::class, 'update'])->where('id', $uuidPattern)->name('api.v1.attivita.update');
});

// Richieste dei soci e appuntamenti con la segreteria (#373)
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':segreteria:read'])->group(function () use ($uuidPattern) {
    Route::get('/segreteria', [SegreteriaApiController::class, 'index'])->name('api.v1.segreteria.index');
    Route::get('/segreteria/{id}', [SegreteriaApiController::class, 'show'])->where('id', $uuidPattern)->name('api.v1.segreteria.show');
    Route::get('/segreteria/{id}/messaggi/{messaggio}/allegato', [SegreteriaApiController::class, 'allegato'])->where(['id' => $uuidPattern, 'messaggio' => $uuidPattern])->name('api.v1.segreteria.allegato');
});
Route::middleware(['throttle:api-v1', AuthenticateApiV1::class.':segreteria:write'])->group(function () use ($uuidPattern) {
    Route::post('/segreteria/{id}/risposte', [SegreteriaApiController::class, 'rispondi'])->where('id', $uuidPattern)->name('api.v1.segreteria.risposte.store');
    Route::put('/segreteria/{id}', [SegreteriaApiController::class, 'update'])->where('id', $uuidPattern)->name('api.v1.segreteria.update');
});
Route::get('/appuntamenti', [AppuntamentoApiController::class, 'index'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':appuntamenti:read'])
    ->name('api.v1.appuntamenti.index');

// Gettone delle azioni esterne
Route::post('/azioni-esterne/verifica', [AzioneEsternaApiController::class, 'verifica'])
    ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':azioni-esterne:write'])
    ->name('api.v1.azioni-esterne.verifica');

// Catch-all 405 per i soli prefissi di QUESTO modulo (gli eventi e la
// root sono del modulo eventi e non vanno intercettati).
Route::any('/{path}', function () {
    return response()->json([
        'success' => false,
        'error' => 'Metodo o endpoint non supportato.',
        'code' => 'method_not_allowed',
    ], 405);
})
    ->where('path', '(tessere|soci|iscrizioni|quote|donazioni|prenotazioni|annunci|moduli|attivita|protocollo|verbali|registri|banca|segreteria|appuntamenti|associazioni|azioni-esterne)(/.*)?')
    ->name('api.v1.method-not-allowed');
