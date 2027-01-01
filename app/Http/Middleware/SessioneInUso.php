<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * A chi è collegato ogni risposta dice al browser quando la sessione è stata
 * rinnovata: le pagine aperte in altre schede tengono lo stesso conto del
 * server (sessione-inattiva.js, #475), anche se il contatto è un file scaricato
 * o una pagina senza l'avviso. Le pagine non restano nella memoria del browser,
 * o dopo la scadenza il tasto Indietro rimostrerebbe i dati.
 *
 * Gira fuori dal gruppo web: il cookie resta in chiaro, è solo un orario.
 */
class SessioneInUso
{
    public const COOKIE = 'sessione_contatto';

    public function handle(Request $request, Closure $next): Response
    {
        $risposta = $next($request);
        if (! self::collegato($request)) {
            return $risposta;
        }

        $risposta->headers->setCookie(Cookie::create(
            self::COOKIE,
            (string) now()->getTimestampMs(),
            0,
            (string) config('session.path', '/'),
            config('session.domain'),
            (bool) config('session.secure'),
            false,
            false,
            config('session.same_site'),
        ));
        if (str_starts_with((string) $risposta->headers->get('Content-Type'), 'text/html')) {
            $risposta->headers->set('Cache-Control', 'no-store, private');
        }

        return $risposta;
    }

    /** Dalla sola sessione, senza cercare la persona nel database. */
    private static function collegato(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        foreach (['web', 'socio', 'account'] as $nome) {
            $guardia = Auth::guard($nome);
            if ($guardia instanceof SessionGuard && $request->session()->has($guardia->getName())) {
                return true;
            }
        }

        return false;
    }
}
