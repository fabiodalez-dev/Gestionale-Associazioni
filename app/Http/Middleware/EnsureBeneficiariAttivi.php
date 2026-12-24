<?php

namespace App\Http\Middleware;

use App\Models\Associazione;
use App\Settings\BeneficiariSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Le pagine dei beneficiari esistono solo se il modulo è acceso. Va dopo 'tenant'. */
class EnsureBeneficiariAttivi
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = session('associazione_id');
        $associazione = filled($id) ? Associazione::query()->find($id) : null;

        abort_unless($associazione?->impostazioni(BeneficiariSettings::class)->attivo === true, 404);

        return $next($request);
    }
}
