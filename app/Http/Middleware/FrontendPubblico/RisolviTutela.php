<?php

namespace App\Http\Middleware\FrontendPubblico;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Tutela;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RisolviTutela
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user('account');
        $associazione = $request->route('associazione');
        abort_unless($account instanceof Account && $associazione instanceof Associazione
            && $account->associazione_id === $associazione->id, 404);

        $tutela = Tutela::attivePer($account)->with('socio')->findOrFail($request->route('tutela'));
        $request->attributes->set(Tutela::class, $tutela);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
