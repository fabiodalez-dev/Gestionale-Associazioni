<?php

namespace App\Http\Middleware;

use App\Models\Utente;
use App\Services\Accesso\ObbligoDoppioFattore;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doppio fattore chiesto dall'associazione a parte del suo staff. Nei giorni di
 * tolleranza ogni pagina mostra la data; dopo, del gestionale si raggiunge solo
 * il profilo per attivarlo, la conferma della password e l'uscita. Le pagine
 * che si aprono senza accesso dello staff (sito, area soci, link ricevuti per
 * email) restano aperte: chi ha una carica di solito è anche socio.
 *
 * I token API e il calendario personale fanno lo stesso controllo per conto
 * loro (AuthenticateApiV1, CalendarioPersonaleController).
 */
class EnsureStaff2fa
{
    public const MESSAGGIO = 'La tua associazione chiede il doppio fattore e il tempo per attivarlo è finito: attivalo qui sotto per tornare a usare il gestionale.';

    /** Attributi della richiesta letti dalle viste. */
    public const ENTRO = 'doppio_fattore_entro';

    public const BLOCCATO = 'doppio_fattore_bloccato';

    private const ROTTE_CONSENTITE = ['profile.show', 'logout', 'two-factor.*', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'conferma.codice', 'google.conferma', 'google.completa', 'oidc.conferma', 'oidc.completa'];

    public function __construct(private readonly ObbligoDoppioFattore $obbligo, private readonly Router $rotte) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Qualche rotta è senza sessione: lì non c'è nessuno collegato
        $utente = $request->hasSession() ? $request->user('web') : null;
        $scadenza = $utente instanceof Utente ? $this->obbligo->scadenza($utente) : null;

        if ($scadenza === null) {
            return $next($request);
        }

        if ($scadenza->isFuture()) {
            $request->attributes->set(self::ENTRO, $scadenza->format('d/m/Y'));

            return $next($request);
        }

        $request->attributes->set(self::BLOCCATO, true);
        if ($request->routeIs(...self::ROTTE_CONSENTITE) || ! $this->delloStaff($request) || app()->isDownForMaintenance()) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['message' => self::MESSAGGIO], 403)
            : redirect()->route('profile.show');
    }

    /** Se la pagina chiede l'accesso al gestionale. */
    private function delloStaff(Request $request): bool
    {
        $rotta = $request->route();

        return $rotta === null || collect($this->rotte->gatherRouteMiddleware($rotta))
            ->contains(fn (mixed $m): bool => is_string($m) && in_array($m, [Authenticate::class, Authenticate::class.':web'], true));
    }
}
