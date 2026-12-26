<?php

namespace App\Http\Middleware;

use App\Services\Plugin\AmbitiPlugin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pagine di un plugin: 404 nelle associazioni in cui non vale, come se non ci fosse. Va dopo «tenant». */
class EnsurePluginAttivo
{
    public function __construct(private readonly AmbitiPlugin $ambiti) {}

    public function handle(Request $request, Closure $next, string $plugin): Response
    {
        abort_unless($this->ambiti->valeIn($plugin, (string) session('associazione_id')), 404);

        return $next($request);
    }
}
