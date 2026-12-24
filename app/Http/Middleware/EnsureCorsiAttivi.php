<?php

namespace App\Http\Middleware;

use App\Models\Associazione;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware 'corsi': corsi, piani, carnet, docenti e compensi esistono con la
 * modalità ASD/SSD o con «Corsi e laboratori» accesi; altrimenti 404. Va dopo 'tenant'.
 */
class EnsureCorsiAttivi
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = session('associazione_id');
        $associazione = filled($id) ? Associazione::query()->find($id) : null;

        abort_if($associazione?->corsi() === null, 404);

        return $next($request);
    }
}
