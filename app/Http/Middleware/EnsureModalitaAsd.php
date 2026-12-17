<?php

namespace App\Http\Middleware;

use App\Models\Associazione;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware 'asd': le pagine della modalità ASD/SSD (issue #83) esistono
 * solo per un'associazione che l'ha attivata; altrimenti 404, come una
 * rotta che non c'è. Va dopo 'tenant', che garantisce l'associazione in
 * sessione.
 */
class EnsureModalitaAsd
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = session('associazione_id');
        $associazione = filled($id) ? Associazione::query()->find($id) : null;

        abort_unless($associazione !== null && $associazione->asd()->attiva, 404);

        return $next($request);
    }
}
