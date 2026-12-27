<?php

namespace App\Http\Middleware;

use App\Support\PaginaIncorporata;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers HTTP (miglioramento 5).
 * La Content-Security-Policy è gestita da spatie/laravel-csp (AddCspHeaders).
 */
class SecurityHeaders
{
    /** Attributo della richiesta: lo mette partials/dettatura solo nelle pagine dove questa persona può dettare. */
    public const MICROFONO = 'microfono';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Le pagine incorporate nel sito dell'associazione le limita frame-ancestors (AppCspPreset)
        if (PaginaIncorporata::origine($request) === null) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone='.($request->attributes->get(self::MICROFONO) ? '(self)' : '()').', camera=()');

        return $response;
    }
}
