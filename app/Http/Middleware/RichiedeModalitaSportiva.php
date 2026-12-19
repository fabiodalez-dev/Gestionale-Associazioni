<?php

namespace App\Http\Middleware;

use App\Support\ModalitaSportiva;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware 'modalita.sportiva' (#116): le rotte dei moduli sportivi
 * (istruttori, carnet, tesseramento sportivo, corsi, centri estivi...)
 * rispondono 404 se la forma dell'ente non è ASD o SSD. Va dopo 'tenant',
 * che fissa l'associazione corrente:
 *
 *     Route::middleware(['auth', 'tenant', 'modalita.sportiva'])->group(...)
 */
class RichiedeModalitaSportiva
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ModalitaSportiva::attiva(), 404);

        return $next($request);
    }
}
