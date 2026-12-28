<?php

namespace App\Http\Middleware;

use App\Models\Associazione;
use App\Support\PaginaIncorporata;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sulle sole pagine che il sito dell'associazione può mostrare in un iframe: le altre restano chiuse. */
class PaginaIncorporabile
{
    public function handle(Request $request, Closure $next): Response
    {
        $associazione = $request->route('associazione');
        if ($associazione instanceof Associazione) {
            PaginaIncorporata::attiva($request, $associazione);
        }

        return $next($request);
    }
}
