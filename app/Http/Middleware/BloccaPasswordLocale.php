<?php

namespace App\Http\Middleware;

use App\Models\Utente;
use App\Services\Accesso\SoloSso;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con «Solo SSO» le pagine che usano o cambiano la password del pannello non
 * rispondono (#306). Un controllo a ogni richiesta e non rotte tolte: con la
 * cache delle rotte resterebbero quelle di prima. L'ingresso con la password lo
 * rifiuta FortifyServiceProvider.
 */
class BloccaPasswordLocale
{
    private const ROTTE = [
        'password.request', 'password.email', 'password.reset', 'password.update',
        'user-password.update', 'password.confirm.store', 'invito.store',
    ];

    public function __construct(private readonly SoloSso $soloSso) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! SoloSso::attivo() || ! $request->routeIs(...self::ROTTE)) {
            return $next($request);
        }
        $messaggio = $this->soloSso->messaggio();

        return match (true) {
            $request->expectsJson() => response()->json(['message' => $messaggio], 403),
            $request->user('web') instanceof Utente => redirect()->route('profile.show')->with('error', $messaggio),
            default => redirect()->route('login')->withErrors(['email' => $messaggio]),
        };
    }
}
