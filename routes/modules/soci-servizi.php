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
    Route::prefix('convenzioni')->name('convenzioni.')->group(function (): void {
        Route::get('/', [ConvenzioneController::class, 'index'])->name('index');
        Route::post('/', [ConvenzioneController::class, 'store'])->name('store');
        Route::get('/{convenzione}/modifica', [ConvenzioneController::class, 'edit'])->name('edit');
        Route::put('/{convenzione}', [ConvenzioneController::class, 'update'])->name('update');
        Route::delete('/{convenzione}', [ConvenzioneController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('materiale')->name('materiale.')->group(function (): void {
        Route::get('/', [MaterialeController::class, 'index'])->name('index');
        Route::post('/', [MaterialeController::class, 'store'])->name('store');
        Route::get('/{articolo}', [MaterialeController::class, 'show'])->name('show');
        Route::put('/{articolo}', [MaterialeController::class, 'update'])->name('update');
        Route::delete('/{articolo}', [MaterialeController::class, 'destroy'])->name('destroy');
        Route::post('/{articolo}/assegna', [MaterialeController::class, 'assegna'])->name('assegna');
        Route::put('/{articolo}/consegne/{consegna}', [MaterialeController::class, 'consegna'])->name('consegne.update');
        Route::delete('/{articolo}/consegne/{consegna}', [MaterialeController::class, 'togli'])->name('consegne.destroy');
    });

    Route::prefix('documenti-da-firmare')->name('firme.')->group(function (): void {
        Route::get('/', [RichiestaFirmaController::class, 'index'])->name('index');
        Route::post('/', [RichiestaFirmaController::class, 'store'])->name('store');
        Route::get('/{richiesta}', [RichiestaFirmaController::class, 'show'])->name('show');
        Route::post('/{richiesta}/destinatari', [RichiestaFirmaController::class, 'invita'])->name('invita');
        Route::delete('/{richiesta}', [RichiestaFirmaController::class, 'destroy'])->name('destroy');
        Route::get('/{richiesta}/download', [RichiestaFirmaController::class, 'download'])->name('download');
        Route::get('/{richiesta}/pdf', [RichiestaFirmaController::class, 'pdf'])->name('pdf');
    });
});

// Link personale ricevuto via email: la firma dell'URL sostituisce il login
// Limiti con nome proprio: senza, i contatori si sommano e aprire la pagina
// consuma i codici
Route::prefix('firma/{firma}')->name('firma.')->middleware(['signed', 'throttle:30,1'])->whereUuid('firma')->group(function (): void {
    Route::get('/', [FirmaPubblicaController::class, 'show'])->name('show');
    Route::get('/pdf', [FirmaPubblicaController::class, 'documento'])->name('documento');
    Route::post('/codice', [FirmaPubblicaController::class, 'codice'])->middleware('throttle:5,1,firma-codice')->name('codice');
    Route::post('/conferma', [FirmaPubblicaController::class, 'firma'])->middleware('throttle:10,1,firma-conferma')->name('firma');
    Route::post('/rifiuta', [FirmaPubblicaController::class, 'rifiuta'])->name('rifiuta');
});
