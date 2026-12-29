<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Utente;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** File scaricati con una chiave o un token (#332): sempre come allegato, e resta traccia di chi li ha presi. */
trait FileApi
{
    /** @return array<string, string> */
    private function intestazioniFile(string $tipo): array
    {
        return ['Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private'];
    }

    private function registraScarico(Request $request, Model $di, string $cosa): void
    {
        $utente = $request->attributes->get('api_utente');
        $credenziale = $this->apiClient($request)->credenziale;

        activity('accessi')->causedBy($utente instanceof Utente ? $utente : null)->performedOn($di)->event('scaricato')
            ->log($cosa.' via API'.($credenziale === null ? '' : ' ('.$credenziale->etichetta().')'));
    }
}
