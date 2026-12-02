<?php

namespace App\Http\Middleware;

use App\Services\Installer\AllineamentoSchemaService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Primo caricamento dopo un cambio di versione (pacchetto caricato via FTP,
 * aggiornamento interrotto prima di app:allinea-schema): se il marcatore
 * storage/app/schema-allineato.json è di un'altra versione, aggiunge le
 * tabelle e le colonne mancanti e aggiorna il marcatore. Se ci sono
 * migration non ancora eseguite non tocca nulla (le farebbe fallire al primo
 * migrate) e riprova alle richieste successive. Solo ad app
 * installata e fuori dalla manutenzione; un errore va nel log e non blocca
 * mai la richiesta. A regime costa la lettura di due file piccoli.
 *
 * Registrato nel gruppo web dopo EnsureInstalled.
 */
class AllineaSchemaDopoAggiornamento
{
    public function __construct(private readonly AllineamentoSchemaService $servizio) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Nei test solo dove l'installer è esplicitamente attivo (come EnsureInstalled)
        if (app()->environment('testing') && ! config('installer.enforce_in_tests')) {
            return $next($request);
        }

        try {
            if (is_file((string) config('installer.lock_file')) && ! app()->isDownForMaintenance()) {
                $this->servizio->allineaSeVersioneCambiata();
            }
        } catch (\Throwable $e) {
            Log::warning('Allineamento schema al primo caricamento non riuscito', ['error' => $e->getMessage()]);
        }

        return $next($request);
    }
}
