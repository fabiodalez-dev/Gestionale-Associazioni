<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con AUTH_REMEMBER_DAYS=0 «Ricordami» non esiste più, nemmeno per chi l'aveva
 * già scelto: SESSION_LIFETIME vale per tutti (#475). Non basta la durata a
 * zero, che per Laravel è un cookie valido fino alla chiusura del browser.
 *
 * Gira prima di tutto il gruppo web: l'accesso può essere letto già dal
 * middleware «auth», che Laravel sposta davanti a quelli in coda.
 */
class SpegniRicordami
{
    private const COOKIE = 'remember_';

    public static function spento(): bool
    {
        return (int) config('auth.guards.web.remember') <= 0;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::spento()) {
            return $next($request);
        }

        $vecchi = array_values(array_filter($request->cookies->keys(), fn (int|string $nome): bool => str_starts_with((string) $nome, self::COOKIE)));
        foreach ($vecchi as $nome) {
            $request->cookies->remove((string) $nome);
        }
        if ($request->has('remember')) {
            $request->merge(['remember' => false]);
        }

        $risposta = $next($request);
        foreach ($vecchi as $nome) {
            $risposta->headers->clearCookie((string) $nome, (string) config('session.path', '/'), config('session.domain'), (bool) config('session.secure'), true, config('session.same_site'));
        }

        return $risposta;
    }
}
