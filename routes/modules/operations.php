<?php

use Illuminate\Support\Facades\Route;
use Spatie\Health\Http\Controllers\HealthCheckResultsController;

/*
|--------------------------------------------------------------------------
| Modulo: operations (salute applicativa) — miglioramento n. 20
|--------------------------------------------------------------------------
|
| /health        → pagina HTML con l'esito degli health check (DB, coda,
|                  scheduler, spazio disco, debug mode). Riservata al
|                  super_admin; ?fresh per rieseguire i check al volo.
| /health/json   → stesso contenuto in JSON, pensata per i sistemi di
|                  uptime monitoring esterni, senza sessione: è in
|                  routes/salute.php.
|
| Il liveness check "minimale" senza auth resta il nativo /up
| (bootstrap/app.php).
|
*/

Route::middleware(['auth', 'role:super_admin'])->group(function () {
    Route::get('/health', HealthCheckResultsController::class)->name('health');
});
