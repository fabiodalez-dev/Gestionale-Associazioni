<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tiene fuori dai motori di ricerca tutto ciò che non è il mini-sito
 * pubblico: lavora per esclusione, quindi ogni risposta web riceve
 * `X-Robots-Tag: noindex, nofollow` tranne quelle delle rotte indicizzabili.
 * L'header copre anche le risposte non HTML (PDF, .ics, download firmati);
 * per le pagine HTML le viste ricevono anche `$robotsNoIndex`, che il
 * partial partials.robots-meta trasforma nel meta robots.
 *
 * È un middleware del gruppo web, quindi gira solo per le richieste che
 * corrispondono a una rotta: il 404 di un URL inesistente (dal router)
 * non riceve l'header, e non serve, perché i motori non indicizzano un 404.
 */
class RobotsNoIndex
{
    public const VALORE = 'noindex, nofollow';

    /** Nomi delle rotte che i motori di ricerca possono indicizzare. */
    public const ROTTE_INDICIZZABILI = [
        'pubblico.home.show',
        'pubblico.eventi.index',
        'pubblico.eventi.show',
        'pubblico.eventi.immagine-social',
        'pubblico.novita',
        'pubblico.calendario',
        'pubblico.trasparenza',
        'pubblico.trasparenza.download',
        'privacy-policy.show',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $noIndex = ! self::indicizzabile($request);

        View::share('robotsNoIndex', $noIndex);

        $response = $next($request);

        if ($noIndex) {
            $response->headers->set('X-Robots-Tag', self::VALORE);
        }

        return $response;
    }

    public static function indicizzabile(Request $request): bool
    {
        $nome = $request->route()?->getName();

        return $nome !== null && in_array($nome, self::ROTTE_INDICIZZABILI, true);
    }
}
