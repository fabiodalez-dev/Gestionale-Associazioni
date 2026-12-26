<?php

namespace App\Http\Middleware;

use App\Models\Utente;
use App\Services\Plugin\AmbitiPlugin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pagine di un plugin, ovunque le registri: 404 nelle associazioni in cui non vale, come se non ci fosse. */
class EnsurePluginAttivo
{
    public function __construct(private readonly AmbitiPlugin $ambiti) {}

    public function handle(Request $request, Closure $next, string $plugin): Response
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente ? $this->ambiti->valePer($plugin, $utente) : $this->ambiti->valeIn($plugin, (string) session('associazione_id')), 404);

        return $next($request);
    }
}
