<?php

namespace App\Http\Middleware;

use App\Services\Accesso\LogSicurezza;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header X-Secret-Token di /health/json. Senza HEALTH_SECRET_TOKEN la pagina
 * non esiste: si controlla qui e non quando si registrano le rotte, perché con
 * le rotte in cache un token tolto lascerebbe l'indirizzo aperto a tutti.
 */
class TokenSalute
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('health.secret_token');
        abort_if($token === '', 404);

        if (! hash_equals($token, (string) $request->headers->get('X-Secret-Token'))) {
            LogSicurezza::api('health_invalid');
            abort(403);
        }

        return $next($request);
    }
}
