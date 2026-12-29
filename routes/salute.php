<?php

use App\Http\Middleware\ApiV1\EnsureApiInstallata;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TokenSalute;
use Illuminate\Support\Facades\Route;
use Spatie\Health\Http\Controllers\HealthCheckJsonResultsController;

/*
|--------------------------------------------------------------------------
| /health/json per i sistemi di monitoraggio
|--------------------------------------------------------------------------
|
| Caricato da bootstrap/app.php fuori dal gruppo web: chi controlla ogni
| pochi minuti non deve aprire una sessione. Il limite per IP viene prima del
| token, così conta anche i tentativi sbagliati. /health (pagina per il super
| admin) resta in routes/modules/operations.php.
|
*/

Route::get('/health/json', HealthCheckJsonResultsController::class)
    ->middleware([EnsureApiInstallata::class, SecurityHeaders::class, 'throttle:salute', TokenSalute::class])
    ->name('health.json');
