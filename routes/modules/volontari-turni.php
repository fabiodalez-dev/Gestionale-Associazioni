<?php

use App\Http\Controllers\VolontariTurni\AbilitazioneController;
use App\Http\Controllers\VolontariTurni\AreaSociVolontariatoController;
use App\Http\Controllers\VolontariTurni\CandidaturaVolontarioController;
use App\Http\Controllers\VolontariTurni\MansioneController;
use App\Http\Controllers\VolontariTurni\RegistroOreController;
use App\Http\Controllers\VolontariTurni\RelazioneTurnoController;
use App\Http\Controllers\VolontariTurni\ScambioTurnoController;
use App\Http\Controllers\VolontariTurni\TipoAbilitazioneController;
use App\Http\Controllers\VolontariTurni\TurnoController;
use App\Http\Controllers\VolontariTurni\ValoreOreController;
use App\Http\Controllers\VolontariTurni\VolontarioController;
use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\AreaSoci\EnsureSocioValido;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: volontari-turni (sezione A del piano "Organizzazione 3", f.1–6)
|--------------------------------------------------------------------------
|
| f.1 Profilo volontario del socio (disponibilità + flag) — scheda admin e
|     area riservata del socio.
| f.2 Mansioni/competenze: tassonomia per tenant + pagina volontari con
|     filtro per mansione.
| f.3 Turni: pianificazione admin (lista + per evento) con assegnazione
|     volontari suggeriti per mansione e disponibilità.
| f.4 Auto-candidatura del socio (area soci/account) con conferma o
|     auto_conferma e rinuncia con motivo.
| f.5 Registro ore: presenze a fine turno, ore manuali, attestato PDF.
| f.6 Comando turni:promemoria (NON registrato qui: lo fa Rifiniture).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    // ---- f.2 Mansioni (configurazione tassonomia) ----
    Route::get('/mansioni', [MansioneController::class, 'index'])->name('mansioni.index');
    Route::post('/mansioni', [MansioneController::class, 'store'])->name('mansioni.store');
    Route::put('/mansioni/{mansione}', [MansioneController::class, 'update'])->name('mansioni.update');
    Route::delete('/mansioni/{mansione}', [MansioneController::class, 'destroy'])->name('mansioni.destroy');

    // Posizione aperta sul sito e candidature arrivate
    Route::put('/mansioni/{mansione}/sito', [MansioneController::class, 'sito'])->name('mansioni.sito');
    Route::get('/volontari/candidature', [CandidaturaVolontarioController::class, 'index'])->name('volontari.candidature.index');
    Route::get('/volontari/candidature/{candidatura}', [CandidaturaVolontarioController::class, 'show'])->name('volontari.candidature.show');
    Route::put('/volontari/candidature/{candidatura}', [CandidaturaVolontarioController::class, 'update'])->name('volontari.candidature.update');
    Route::post('/volontari/candidature/{candidatura}/accogli', [CandidaturaVolontarioController::class, 'accogli'])->name('volontari.candidature.accogli');
    Route::delete('/volontari/candidature/{candidatura}', [CandidaturaVolontarioController::class, 'destroy'])->name('volontari.candidature.destroy');

    // ---- f.1/f.2 Volontari (elenco con filtro mansione + profilo da scheda socio) ----
    Route::get('/volontari', [VolontarioController::class, 'index'])->name('volontari.index');
    Route::put('/volontari/{socio}/profilo', [VolontarioController::class, 'update'])->name('volontari.profilo.update');

    // ---- f.3 Turni: pianificazione admin ----
    Route::get('/turni', [TurnoController::class, 'index'])->name('turni.index');
    Route::get('/turni/crea', [TurnoController::class, 'create'])->name('turni.create');
    Route::post('/turni', [TurnoController::class, 'store'])->name('turni.store');
    Route::get('/turni/{turno}', [TurnoController::class, 'show'])->name('turni.show');
    Route::get('/turni/{turno}/modifica', [TurnoController::class, 'edit'])->name('turni.edit');
    Route::put('/turni/{turno}', [TurnoController::class, 'update'])->name('turni.update');
    Route::delete('/turni/{turno}', [TurnoController::class, 'destroy'])->name('turni.destroy');

    // f.3 Assegnazione volontari + gestione candidature
    Route::post('/turni/{turno}/assegna', [TurnoController::class, 'assegna'])->name('turni.assegna');
    Route::post('/turni/{turno}/assegnazioni/{assegnazione}/conferma', [TurnoController::class, 'conferma'])->name('turni.conferma');
    Route::delete('/turni/{turno}/assegnazioni/{assegnazione}', [TurnoController::class, 'rimuovi'])->name('turni.rimuovi');

    // Passaggio di un turno a un altro volontario
    Route::post('/turni/{turno}/scambi/{scambio}', [TurnoController::class, 'scambio'])->name('turni.scambio');

    // f.5 Presenze a fine turno
    Route::post('/turni/{turno}/presenze', [TurnoController::class, 'registraPresenze'])->name('turni.presenze');

    // Com'è andata: relazione e file (#422)
    Route::put('/turni/{turno}/relazione', [RelazioneTurnoController::class, 'update'])->name('turni.relazione');
    Route::get('/turni/{turno}/relazione/{media}', [RelazioneTurnoController::class, 'scarica'])->whereNumber('media')->name('turni.relazione.scarica');
    Route::delete('/turni/{turno}/relazione/{media}', [RelazioneTurnoController::class, 'elimina'])->whereNumber('media')->name('turni.relazione.elimina');
    Route::delete('/turni/{turno}/contributi/{contributo}', [RelazioneTurnoController::class, 'eliminaContributo'])->name('turni.contributi.elimina');

    // ---- Formazione e abilitazioni ----
    Route::get('/abilitazioni', [AbilitazioneController::class, 'index'])->name('abilitazioni.index');
    Route::get('/abilitazioni/tipi', [TipoAbilitazioneController::class, 'index'])->name('abilitazioni.tipi');
    Route::post('/abilitazioni/tipi', [TipoAbilitazioneController::class, 'store'])->name('abilitazioni.tipi.store');
    Route::post('/abilitazioni/tipi/tipiche', [TipoAbilitazioneController::class, 'tipiche'])->name('abilitazioni.tipi.tipiche');
    Route::put('/abilitazioni/tipi/{tipo}', [TipoAbilitazioneController::class, 'update'])->name('abilitazioni.tipi.update');
    Route::delete('/abilitazioni/tipi/{tipo}', [TipoAbilitazioneController::class, 'destroy'])->name('abilitazioni.tipi.destroy');
    Route::get('/abilitazioni/soci/{socio}', [AbilitazioneController::class, 'socio'])->name('abilitazioni.socio');
    Route::post('/abilitazioni/soci/{socio}', [AbilitazioneController::class, 'storeSocio'])->name('abilitazioni.socio.store');
    Route::get('/abilitazioni/istruttori/{istruttore}', [AbilitazioneController::class, 'istruttore'])->name('abilitazioni.istruttore');
    Route::post('/abilitazioni/istruttori/{istruttore}', [AbilitazioneController::class, 'storeIstruttore'])->name('abilitazioni.istruttore.store');
    Route::delete('/abilitazioni/{abilitazione}', [AbilitazioneController::class, 'destroy'])->name('abilitazioni.destroy');

    // ---- f.5 Registro ore volontariato ----
    Route::get('/registro-ore', [RegistroOreController::class, 'index'])->name('registro-ore.index');
    Route::post('/registro-ore/manuali', [RegistroOreController::class, 'storeManuali'])->name('registro-ore.manuali');
    Route::delete('/registro-ore/{assegnazione}', [RegistroOreController::class, 'destroy'])->name('registro-ore.destroy');
    Route::get('/soci/{socio}/attestato-volontariato', [RegistroOreController::class, 'attestato'])->name('registro-ore.attestato');

    // ---- Valore delle ore (costi figurativi) ----
    Route::get('/valore-ore', [ValoreOreController::class, 'index'])->name('valore-ore.index');
    Route::get('/valore-ore/export', [ValoreOreController::class, 'export'])->name('valore-ore.export');
    Route::put('/valore-ore/tariffe', [ValoreOreController::class, 'tariffe'])->name('valore-ore.tariffe');
    Route::post('/valore-ore/completa', [ValoreOreController::class, 'completa'])->name('valore-ore.completa');
});

/*
|--------------------------------------------------------------------------
| Area soci (guard 'socio' + tenant): profilo volontario e auto-candidatura
|--------------------------------------------------------------------------
| f.1 disponibilità self-service, f.4 candidatura/rinuncia, f.5 ore consultabili.
*/
Route::prefix('area-soci')->name('area-soci.')
    ->middleware([AutenticaSocio::class.':socio', EnsureSocioValido::class, 'tenant'])
    ->group(function () {
        Route::get('/volontariato', [AreaSociVolontariatoController::class, 'index'])->name('volontariato');
        Route::patch('/volontariato/disponibilita', [AreaSociVolontariatoController::class, 'aggiornaDisponibilita'])->name('volontariato.disponibilita');
        Route::post('/volontariato/turni/{turno}/candidati', [AreaSociVolontariatoController::class, 'candidati'])->name('volontariato.candidati');
        Route::post('/volontariato/assegnazioni/{assegnazione}/rinuncia', [AreaSociVolontariatoController::class, 'rinuncia'])->name('volontariato.rinuncia');
        Route::post('/volontariato/assegnazioni/{assegnazione}/relazione', [RelazioneTurnoController::class, 'aggiungi'])->middleware('throttle:20,1')->name('volontariato.relazione');

        // Sostituzioni e scambi di turno (spenti finché l'associazione non li accende)
        Route::post('/volontariato/assegnazioni/{assegnazione}/sostituto', [ScambioTurnoController::class, 'cerca'])->name('volontariato.sostituto');
        Route::prefix('volontariato/scambi/{scambio}')->name('volontariato.scambi.')->group(function (): void {
            Route::post('/annulla', [ScambioTurnoController::class, 'annulla'])->name('annulla');
            Route::post('/accetta', [ScambioTurnoController::class, 'accetta'])->name('accetta');
            Route::post('/proponi', [ScambioTurnoController::class, 'proponi'])->name('proponi');
            Route::post('/accetta-scambio', [ScambioTurnoController::class, 'accettaScambio'])->name('accetta-scambio');
            Route::post('/lascia', [ScambioTurnoController::class, 'lascia'])->name('lascia');
        });
    });
